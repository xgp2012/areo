<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Web installer: everything that has to happen before the panel can be used.
 *
 * Deliberately free of sessions, cookies, encrypted payloads and Blade cache:
 * before installation there is no APP_KEY and no database, so the installer
 * must run on a stack that needs neither. Environment values are written to
 * .env only after the database has been proved reachable.
 */
final class Installer
{
    public const MIN_PHP = '8.3.0';

    /** Oldest database server the schema is built and tested against. */
    public const MIN_MYSQL = '5.7.0';

    /** Extensions a fresh panel cannot boot without. */
    public const REQUIRED_EXTENSIONS = [
        'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'hash',
        'mbstring', 'openssl', 'pcre', 'session', 'tokenizer', 'xml', 'pdo_mysql',
    ];

    /* --------------------------------------------------------------------- */
    /* Paths and state */
    /* --------------------------------------------------------------------- */

    public function lockPath(): string
    {
        return (string) Config::get('panel.install_lock', storage_path('app/install.lock'));
    }

    public function envPath(): string
    {
        return (string) Config::get('panel.env_path', base_path('.env'));
    }

    public function tokenPath(): string
    {
        return (string) Config::get('panel.install_token', storage_path('app/installer.token'));
    }

    public function isInstalled(): bool
    {
        $path = $this->lockPath();

        if (! is_file($path)) {
            return false;
        }

        $info = $this->lockInfo();

        if ($info === null) {
            // Unreadable but non-empty: someone deliberately created this. Trust
            // it rather than silently reopening /install on a live panel.
            return (int) @filesize($path) > 0;
        }

        $recorded = $info['server'] ?? null;

        if (! is_string($recorded) || $recorded === '') {
            // Written by an older build that recorded no machine identity. It
            // cannot prove this copy was installed here, and a lock left in a
            // zipped-up development tree is exactly how a fresh upload ends up
            // 404-ing on /install. Treat it as stale so the wizard opens.
            return false;
        }

        return hash_equals($recorded, self::serverFingerprint());
    }

    /**
     * A stable, non-reversible identity for the machine this copy runs on.
     *
     * The install lock records it so that a copy of the panel — including
     * storage/app/install.lock — moved to a different server is recognised as
     * "not installed here yet" instead of 404-ing the installer. The directory
     * is deliberately not part of it: moving a site to another path on the same
     * machine must not reopen the installer.
     */
    public static function serverFingerprint(): string
    {
        static $cached = null;

        if ($cached !== null) {
            return $cached;
        }

        $parts = [];

        /*
         * /etc/machine-id is the most stable per-machine value on Linux, but it
         * lives outside the site directory and 宝塔 runs PHP with open_basedir.
         * Probing it there raises "is_readable(): open_basedir restriction in
         * effect"; Laravel turns that warning into an exception, and because
         * this runs inside the installer the whole install aborts.
         *
         * So every probe is error-suppressed and a miss is an expected outcome,
         * not a failure: the hostname below is an adequate substitute.
         */
        foreach (['/etc/machine-id', '/var/lib/dbus/machine-id'] as $candidate) {
            $value = @file_get_contents($candidate);

            if (is_string($value) && trim($value) !== '') {
                $parts[] = trim($value);

                break;
            }
        }

        $parts[] = self::hostName();
        $parts[] = PHP_OS_FAMILY;

        return $cached = substr(hash('sha256', implode('|', $parts)), 0, 32);
    }

    /**
     * Hostname, without assuming php_uname() is callable.
     *
     * Hosting panels routinely disable functions through `disable_functions`,
     * and calling one raises a fatal Error rather than returning false.
     */
    private static function hostName(): string
    {
        if (function_exists('php_uname')) {
            try {
                $name = @php_uname('n');

                if (is_string($name) && $name !== '') {
                    return $name;
                }
            } catch (Throwable) {
                // Disabled by disable_functions; fall through.
            }
        }

        // gethostname() takes no arguments, so it cannot share the call above.
        if (function_exists('gethostname')) {
            try {
                $name = @gethostname();

                if (is_string($name) && $name !== '') {
                    return $name;
                }
            } catch (Throwable) {
                // Same.
            }
        }

        return 'unknown-host';
    }

    /** @return array<string, mixed>|null */
    public function lockInfo(): ?array
    {
        $raw = @file_get_contents($this->lockPath());

        if ($raw === false || trim($raw) === '') {
            return null;
        }

        // Strip a UTF-8 BOM: an operator who edits the lock in a Windows editor
        // can add one, and json_decode() would then fail and the lock would be
        // mistaken for corrupt.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /* --------------------------------------------------------------------- */
    /* Pre-flight checks */
    /* --------------------------------------------------------------------- */

    /**
     * Everything the installer can verify without touching a database.
     *
     * @return list<array{label: string, ok: bool, detail: string, required: bool}>
     */
    public function checks(): array
    {
        $writable = [];

        foreach (['storage/app', 'storage/framework/cache', 'storage/framework/sessions', 'storage/framework/views', 'bootstrap/cache'] as $path) {
            $writable[$path] = is_dir(base_path($path)) && is_writable(base_path($path));
        }

        $badPaths = array_keys(array_filter($writable, fn (bool $ok): bool => ! $ok));

        $missingExtensions = array_values(array_diff(
            self::REQUIRED_EXTENSIONS,
            array_map('strtolower', get_loaded_extensions()),
        ));

        return [
            $this->check(
                'PHP 版本',
                version_compare(PHP_VERSION, self::MIN_PHP, '>='),
                '当前 '.PHP_VERSION.'，需要 '.self::MIN_PHP.' 或更高',
            ),
            $this->check(
                'PHP 扩展',
                $missingExtensions === [],
                $missingExtensions === [] ? '必需扩展已全部加载' : '缺少：'.implode(', ', $missingExtensions),
            ),
            $this->check(
                'Composer 依赖',
                is_file(base_path('vendor/autoload.php')),
                is_file(base_path('vendor/autoload.php'))
                    ? 'vendor 目录已就绪'
                    : 'vendor 缺失，请在本地执行 composer install 后重新上传，或改用发布包',
            ),
            $this->check(
                '前端资源',
                is_file(public_path('build/manifest.json')),
                is_file(public_path('build/manifest.json'))
                    ? 'public/build 已包含构建产物，服务器无需安装 Node.js'
                    : 'public/build 缺失，请在本地 npm run build 后重新上传，或改用发布包',
            ),
            $this->check(
                '目录可写',
                $badPaths === [],
                $badPaths === [] ? 'storage 与 bootstrap/cache 可写' : '不可写：'.implode(', ', $badPaths),
            ),
            $this->check(
                '.env 可写',
                $this->envWritable(),
                $this->envWritable()
                    ? (is_file($this->envPath()) ? '.env 存在且可写' : '站点根目录可写，将新建 .env')
                    : '无法写入 '.$this->envPath(),
            ),
            $this->check(
                '未重复安装',
                ! $this->isInstalled(),
                $this->isInstalled()
                    ? '检测到安装锁 '.$this->lockPath().'，请先删除后重装'
                    : '尚未安装，可以继续',
            ),
        ];
    }

    /** @param list<array{label: string, ok: bool, detail: string, required: bool}> $checks */
    public function isReady(array $checks): bool
    {
        return array_reduce(
            $checks,
            static fn (bool $carry, array $check): bool => $carry && $check['ok'],
            true,
        );
    }

    /** @return array{label: string, ok: bool, detail: string, required: bool} */
    private function check(string $label, bool $ok, string $detail): array
    {
        return ['label' => $label, 'ok' => $ok, 'detail' => $detail, 'required' => true];
    }

    private function envWritable(): bool
    {
        $path = $this->envPath();

        return is_file($path) ? is_writable($path) : is_writable(dirname($path));
    }

    /* --------------------------------------------------------------------- */
    /* CSRF: file based, because there is no session before installation */
    /* --------------------------------------------------------------------- */

    /**
     * The current form token, minting one only when there is none.
     *
     * /install is public until the panel is installed, so anyone can open it.
     * Rotating the token on every page view meant one stranger's GET threw away
     * the form the operator was filling in, which then failed with "表单已过期".
     * A token therefore survives page views and is only spent by a successful
     * verifyCsrf() (or by install(), which revokes it) — one form, one use, but
     * not one view.
     */
    public function csrfToken(): string
    {
        $path = $this->tokenPath();
        $existing = @file_get_contents($path);

        if (is_string($existing) && trim($existing) !== '') {
            return trim($existing);
        }

        $token = bin2hex(random_bytes(32));

        if (@file_put_contents($path, $token, LOCK_EX) === false) {
            return '';
        }

        @chmod($path, 0600);

        /*
         * Two simultaneous first views can both reach this point. Whichever
         * write lands last owns the file, so return what is actually stored:
         * both forms then carry the same token and both stay valid.
         */
        $stored = @file_get_contents($path);

        return is_string($stored) && trim($stored) !== '' ? trim($stored) : $token;
    }

    public function verifyCsrf(?string $candidate): bool
    {
        $path = $this->tokenPath();
        $stored = @file_get_contents($path);

        if ($stored === false || trim($stored) === '') {
            return false;
        }

        if (! is_string($candidate) || ! hash_equals(trim($stored), trim($candidate))) {
            return false;
        }

        /*
         * One token, one use. The token is only consumed when it matches, so a
         * stray or hostile submit cannot invalidate the form an operator is in
         * the middle of filling in.
         */
        @unlink($path);

        return true;
    }

    /* --------------------------------------------------------------------- */
    /* Validation */
    /* --------------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $input
     * @return array{data: array<string, mixed>, errors: list<string>}
     */
    public function validate(array $input): array
    {
        $errors = [];

        $siteName = trim((string) ($input['site_name'] ?? ''));
        $siteUrl = trim((string) ($input['site_url'] ?? ''));
        $dbHost = trim((string) ($input['db_host'] ?? ''));
        $dbPort = trim((string) ($input['db_port'] ?? ''));
        $dbName = trim((string) ($input['db_database'] ?? ''));
        $dbUser = trim((string) ($input['db_username'] ?? ''));
        $dbPass = (string) ($input['db_password'] ?? '');
        $adminName = trim((string) ($input['admin_name'] ?? ''));
        $adminEmail = trim((string) ($input['admin_email'] ?? ''));
        $adminPass = (string) ($input['admin_password'] ?? '');
        $adminPassConfirm = (string) ($input['admin_password_confirmation'] ?? '');
        $createDatabase = ! empty($input['create_database']);

        if ($siteName === '' || mb_strlen($siteName) > 64) {
            $errors[] = '站点名称不能为空，且不超过 64 个字符。';
        }

        if ($siteUrl === '' || mb_strlen($siteUrl) > 255 || filter_var($siteUrl, FILTER_VALIDATE_URL) === false) {
            $errors[] = '站点地址必须是完整的 URL，例如 https://panel.example.com。';
        } elseif (! in_array(strtolower((string) parse_url($siteUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $errors[] = '站点地址必须使用 http 或 https 协议。';
        }

        if ($dbHost === '' || preg_match('/^[A-Za-z0-9._\-]+$/', $dbHost) !== 1) {
            $errors[] = '数据库主机只能包含字母、数字、点、下划线或连字符。';
        }

        if ($dbPort === '' || filter_var($dbPort, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false) {
            $errors[] = '数据库端口必须是 1 到 65535 之间的整数。';
        }

        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName) !== 1) {
            $errors[] = '数据库名只能包含字母、数字和下划线，最长 64 个字符。';
        }

        if ($dbUser === '' || mb_strlen($dbUser) > 64) {
            $errors[] = '数据库用户名不能为空，且不超过 64 个字符。';
        }

        if (mb_strlen($dbPass) > 255 || preg_match('/[\r\n\0]/', $dbPass) === 1) {
            $errors[] = '数据库密码包含不可用字符。';
        }

        if ($adminName === '' || mb_strlen($adminName) > 32) {
            $errors[] = '管理员姓名不能为空，且不超过 32 个字符。';
        }

        if ($adminEmail === '' || mb_strlen($adminEmail) > 120 || filter_var($adminEmail, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = '管理员邮箱格式不正确。';
        }

        if (mb_strlen($adminPass) < 12) {
            $errors[] = '管理员密码至少需要 12 个字符。';
        }

        if ($adminPass !== $adminPassConfirm) {
            $errors[] = '两次输入的管理员密码不一致。';
        }

        return [
            'errors' => $errors,
            'data' => [
                'site_name' => $siteName,
                'site_url' => rtrim($siteUrl, '/'),
                'db_host' => $dbHost,
                'db_port' => (int) $dbPort,
                'db_database' => $dbName,
                'db_username' => $dbUser,
                'db_password' => $dbPass,
                'admin_name' => $adminName,
                'admin_email' => $adminEmail,
                'admin_password' => $adminPass,
                'create_database' => $createDatabase,
            ],
        ];
    }

    /* --------------------------------------------------------------------- */
    /* Installation */
    /* --------------------------------------------------------------------- */

    /**
     * @param  array<string, mixed>  $data
     * @return array{ok: bool, logs: list<string>, errors: list<string>}
     */
    public function install(array $data): array
    {
        $logs = [];
        $errors = [];

        try {
            $pdo = $this->connect($data, $data['create_database'], $logs);
            $this->assertDatabaseIsEmpty($pdo, (string) $data['db_database'], (string) $data['admin_email']);

            $logs[] = '写入 .env 配置文件';
            $this->writeEnv($data, $logs);

            $this->configureDatabase($data);

            $logs[] = '执行数据库迁移';
            $this->runMigrations($logs);

            $logs[] = '创建管理员账户';
            $this->createAdministrator($data);

            $logs[] = '写入站点基础配置';
            $this->writeSettings($data);

            $this->clearStaleCaches($logs);

            $this->writeLock($data, $logs);

            $this->revokeInstallerToken();
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        }

        return ['ok' => $errors === [], 'logs' => $logs, 'errors' => $errors];
    }

    /**
     * Open a PDO connection, optionally creating the database first.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $logs
     */
    private function connect(array $data, bool $createDatabase, array &$logs): PDO
    {
        $host = (string) $data['db_host'];
        $port = (int) $data['db_port'];
        $name = (string) $data['db_database'];
        $user = (string) $data['db_username'];
        $password = (string) $data['db_password'];

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ];

        try {
            $server = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $password, $options);
        } catch (PDOException $exception) {
            throw new RuntimeException('无法连接数据库服务器：'.$this->describePdoError($exception));
        }

        // Probed on the server connection, before anything is created, so a
        // rejected server leaves no half-built database behind.
        $this->assertServerCanHostSchema($server);

        $exists = $this->databaseExists($server, $name);

        if (! $exists && ! $createDatabase) {
            throw new RuntimeException("数据库 `{$name}` 不存在，而且当前数据库账号没有建库权限。请在宝塔面板 → 数据库里先建一个同名数据库（字符集选 utf8mb4），然后重新提交。");
        }

        if (! $exists) {
            $logs[] = "创建数据库 `{$name}`";

            try {
                $server->exec(sprintf(
                    'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    str_replace('`', '', $name),
                ));
            } catch (PDOException $exception) {
                throw new RuntimeException('创建数据库失败，请检查该账号是否具备建库权限：'.$this->describePdoError($exception));
            }
        }

        $logs[] = '数据库连接成功';

        try {
            return new PDO("mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4", $user, $password, $options);
        } catch (PDOException $exception) {
            throw new RuntimeException('无法打开目标数据库：'.$this->describePdoError($exception));
        }
    }

    /**
     * Prove the server can actually build this schema before writing .env.
     *
     * The panel indexes several varchar(255) columns (users.email is unique).
     * On MySQL 5.7 that only fits when the server runs Barracuda/DYNAMIC with
     * innodb_large_prefix on, giving the 3072-byte limit; otherwise InnoDB
     * enforces 767 bytes and the very first migration fails with
     * "Specified key was too long; max key length is 767 bytes".
     *
     * Left unchecked that failure lands halfway through migrate, so the
     * operator is left with a partial schema AND a .env pointing at it. This
     * check refuses up front with an actionable message instead.
     */
    private function assertServerCanHostSchema(PDO $connection): void
    {
        $version = (string) $connection->getAttribute(PDO::ATTR_SERVER_VERSION);

        if (! self::supportsServerVersion($version)) {
            throw new RuntimeException(sprintf(
                '数据库版本 %s 过低，最低支持 MySQL %s（建议 8.0）。请升级数据库后再安装。',
                $version,
                self::MIN_MYSQL,
            ));
        }

        if (! $this->supportsLongIndexes($connection)) {
            throw new RuntimeException(
                '当前数据库无法为该面板建表：utf8mb4 下 varchar(255) 索引需要 3072 字节上限，'
                .'但本服务器限制为 767 字节。请在 my.cnf/my.ini 的 [mysqld] 中加入 '
                .'innodb_large_prefix=ON（MySQL 5.7）、innodb_file_format=Barracuda、'
                .'innodb_default_row_format=dynamic 后重启数据库；MySQL 8.0 默认已满足。',
            );
        }
    }

    /**
     * MariaDB reports its own version line (10.x, 11.x) and enables large
     * prefixes by default, so only plain MySQL is held to the version floor.
     */
    public static function supportsServerVersion(string $version): bool
    {
        if (stripos($version, 'mariadb') !== false) {
            return true;
        }

        return version_compare($version, self::MIN_MYSQL, '>=');
    }

    /**
     * Ask the server directly instead of guessing from its version, because a
     * 5.7 build may still ship with large prefixes disabled.
     *
     * A throwaway table in a temporary database is the only reliable probe: it
     * exercises the exact unique-index-on-varchar(255) shape the panel uses.
     */
    private function supportsLongIndexes(PDO $connection): bool
    {
        $probe = 'aero_probe_'.bin2hex(random_bytes(4));

        try {
            $connection->exec(sprintf(
                'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                $probe,
            ));
        } catch (PDOException) {
            // No CREATE privilege (common on shared hosting): fall back to
            // reading the server's own limits rather than blocking the install.
            return $this->readsLongIndexSupport($connection);
        }

        try {
            $connection->exec(sprintf(
                'CREATE TABLE `%s`.`t` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, email VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL, PRIMARY KEY (id), UNIQUE KEY u_email (email)) ENGINE=InnoDB',
                $probe,
            ));

            return true;
        } catch (PDOException) {
            return false;
        } finally {
            try {
                $connection->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $probe));
            } catch (PDOException) {
                // Cleanup is best effort; the probe name is random and harmless.
            }
        }
    }

    /** Fallback probe for accounts without CREATE DATABASE. */
    private function readsLongIndexSupport(PDO $connection): bool
    {
        try {
            $largePrefix = $connection->query("SHOW VARIABLES LIKE 'innodb_large_prefix'")->fetch(PDO::FETCH_ASSOC);
            $rowFormat = $connection->query("SHOW VARIABLES LIKE 'innodb_default_row_format'")->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return true;
        }

        // MySQL 8.0 removed both variables: their absence means "always on".
        if ($largePrefix === false) {
            return true;
        }

        $enabled = strtolower((string) ($largePrefix['Value'] ?? 'off')) === 'on';
        $dynamic = strtolower((string) ($rowFormat['Value'] ?? 'dynamic')) === 'dynamic';

        return $enabled && $dynamic;
    }

    private function databaseExists(PDO $connection, string $name): bool
    {
        $statement = $connection->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $statement->execute([$name]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Refuse to run against a database that already holds accounts, so a public
     * /install cannot be used to overwrite a live panel.
     *
     * One narrow exception: a previous attempt created the administrator and
     * then failed before writing the lock (disk full, timeout). Without it the
     * operator is permanently locked out — the DB is no longer "empty", and the
     * installer refuses to touch it. So a single account whose email matches the
     * submitted admin email is allowed through this gate; createAdministrator()
     * then additionally requires the submitted password to match, which is what
     * keeps this from becoming a password-reset endpoint.
     */
    private function assertDatabaseIsEmpty(PDO $connection, string $name, string $adminEmail): void
    {
        $statement = $connection->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
        $statement->execute([$name, 'users']);

        if ((int) $statement->fetchColumn() === 0) {
            return;
        }

        $rows = (int) $connection->query('SELECT COUNT(*) FROM `users`')->fetchColumn();

        if ($rows === 0) {
            return;
        }

        if ($rows === 1) {
            $lookup = $connection->prepare('SELECT email FROM `users` LIMIT 1');
            $lookup->execute();
            $existing = $lookup->fetchColumn();

            if (is_string($existing) && strcasecmp($existing, $adminEmail) === 0) {
                return;
            }
        }

        throw new RuntimeException("数据库 `{$name}` 中已有 {$rows} 个账户。为避免覆盖线上数据，安装已停止。请换一个空数据库，或先清空 users 表。");
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $logs
     */
    private function writeEnv(array $data, array &$logs): void
    {
        $path = $this->envPath();
        $template = is_file(base_path('.env.example'))
            ? (string) file_get_contents(base_path('.env.example'))
            : '';

        if (is_file($path)) {
            $backup = $path.'.backup';

            /*
             * Keep the first backup. A retried install would otherwise copy the
             * .env this installer just wrote over the operator's original one,
             * which is the only copy they had.
             */
            if (! is_file($backup)) {
                @copy($path, $backup);
                $logs[] = '已备份原有 .env 到 .env.backup';
            }
        }

        $values = [
            'APP_NAME' => (string) $data['site_name'],
            'APP_ENV' => 'production',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_DEBUG' => 'false',
            'APP_URL' => (string) $data['site_url'],
            'APP_LOCALE' => 'zh_CN',
            'LOG_LEVEL' => 'warning',
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $data['db_host'],
            'DB_PORT' => (string) $data['db_port'],
            'DB_DATABASE' => (string) $data['db_database'],
            'DB_USERNAME' => (string) $data['db_username'],
            'DB_PASSWORD' => (string) $data['db_password'],
            'SESSION_DRIVER' => 'database',
            'CACHE_STORE' => 'database',
            'QUEUE_CONNECTION' => 'database',
        ];

        $content = EnvFile::render($template, $values);

        if (@file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException('无法写入 '.$path.'，请确认站点目录对运行 PHP 的用户可写。');
        }

        @chmod($path, 0600);
    }

    /** @param array<string, mixed> $data */
    private function configureDatabase(array $data): void
    {
        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.host', $data['db_host']);
        Config::set('database.connections.mysql.port', $data['db_port']);
        Config::set('database.connections.mysql.database', $data['db_database']);
        Config::set('database.connections.mysql.username', $data['db_username']);
        Config::set('database.connections.mysql.password', $data['db_password']);
        Config::set('database.connections.mysql.charset', 'utf8mb4');
        Config::set('database.connections.mysql.collation', 'utf8mb4_unicode_ci');

        DB::purge('mysql');

        /*
         * Rebuild anything that captured the old default connection.
         *
         * `AppServiceProvider::boot()` registers rate limiters, and resolving
         * `RateLimiter` constructs the configured cache store right there — at
         * boot time, when there is no .env yet and the default connection is
         * still the `sqlite` fallback. That store keeps a connection object for
         * the rest of the request, so `Setting::put()` later cleared its cache
         * key on the *SQLite* connection and failed with
         *
         *   Database file at path [.../database/database.sqlite] does not exist
         *
         * on a packaged install (the release correctly ships no SQLite file).
         * The source tree hides it: there the file exists and the stray delete
         * silently succeeds against the wrong database.
         */
        Config::set('cache.stores.database.connection', 'mysql');
        Cache::forgetDriver('database');
    }

    /** @param list<string> $logs */
    private function runMigrations(array &$logs): void
    {
        /*
         * A previous attempt can die mid-migrate (request timeout, PHP
         * max_execution_time, a dropped connection). Some tables then exist
         * while the `migrations` table does not record them, so a plain retry
         * fails with "Table 'plans' already exists" and the operator is stuck
         * with a half-built database they cannot finish or redo through the UI.
         *
         * Recovery: if create_panel_tables is not recorded but its tables are
         * present, this database is a partial install from a failed attempt —
         * drop the panel's own tables and rebuild from scratch. That is safe
         * here because assertDatabaseIsEmpty() already refused to run against a
         * database holding real accounts.
         */
        if ($this->hasPartialSchema()) {
            $logs[] = '检测到上次安装中断留下的半成品表，先清理后再重建';
            $this->dropApplicationTables();
        }

        Artisan::call('migrate', ['--force' => true]);

        foreach (preg_split("/\r\n|\n|\r/", trim(Artisan::output())) ?: [] as $line) {
            if (trim($line) !== '') {
                $logs[] = '  '.trim($line);
            }
        }

        if (! DB::connection()->getSchemaBuilder()->hasTable('users')) {
            throw new RuntimeException('迁移已执行，但 users 表不存在。请检查数据库权限与迁移文件是否完整。');
        }
    }

    /**
     * Tables owned by this panel, ordered so that every table is dropped
     * before the table it references. Dropping in dependency order means no
     * FOREIGN_KEY_CHECKS / PRAGMA switch is needed, so this behaves the same
     * on MySQL, MariaDB and SQLite.
     */
    private const APPLICATION_TABLES = [
        // Children first.
        'node_plan', 'node_provision_tokens', 'traffic_report_receipts',
        'ticket_messages', 'tickets',
        'traffic_logs', 'subscriptions',
        'announcements', 'plans', 'nodes', 'settings',
        'sessions', 'password_reset_tokens',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        // users references itself via referred_by; it goes last.
        'users',
    ];

    /**
     * Which migration owns which tables.
     *
     * The row in `migrations` is what separates "finished" from "died halfway":
     * MySQL commits each CREATE TABLE as it runs, so an interrupted run leaves
     * tables behind without ever recording the migration. Every panel table
     * must appear here, keyed by the migration that creates it, or recovery
     * will think a half-built database is a finished one.
     *
     * @var array<string, list<string>>
     */
    private const PANEL_MIGRATION_TABLES = [
        '2026_01_01_000000_create_panel_tables' => [
            'ticket_messages', 'tickets',
            'traffic_logs', 'subscriptions',
            'announcements', 'plans', 'nodes', 'settings',
            'sessions', 'password_reset_tokens',
            'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
            'users',
        ],
        '2026_02_01_000000_add_node_provisioning_tables' => [
            'node_plan', 'node_provision_tokens',
        ],
    ];

    /**
     * True when a panel table exists but the migration that creates it is not
     * recorded.
     *
     * That is the state a timed-out install actually leaves: earlier
     * migrations are recorded, then the running one dies part way through, so
     * `plans` exists while `migrations` never mentions it. A retry then hits
     * "Table 'plans' already exists" and the operator is stuck.
     *
     * The earlier rule — "partial only when `migrations` is completely empty" —
     * missed exactly that case, and a later migration reintroduced it once the
     * schema was split in two.
     */
    private function hasPartialSchema(): bool
    {
        $schema = DB::connection()->getSchemaBuilder();

        $present = [];

        foreach (self::APPLICATION_TABLES as $table) {
            if ($schema->hasTable($table)) {
                $present[] = $table;
            }
        }

        if ($present === []) {
            return false;
        }

        if (! $schema->hasTable('migrations')) {
            // No migrations table at all, yet an application table exists.
            return true;
        }

        $recorded = DB::connection()->table('migrations')->pluck('migration')->all();

        foreach (self::PANEL_MIGRATION_TABLES as $migration => $tables) {
            if (in_array($migration, $recorded, true)) {
                continue;
            }

            // Its tables exist but the migration was never recorded.
            if (array_intersect($tables, $present) !== []) {
                return true;
            }
        }

        return false;
    }

    private function dropApplicationTables(): void
    {
        $schema = DB::connection()->getSchemaBuilder();

        // Dropped in reverse dependency order (see APPLICATION_TABLES), so the
        // database's own FK rules are satisfied without disabling them.
        foreach (self::APPLICATION_TABLES as $table) {
            if ($schema->hasTable($table)) {
                $schema->drop($table);
            }
        }

        if ($schema->hasTable('migrations')) {
            $schema->drop('migrations');
        }
    }

    /**
     * Create the first administrator, or accept an administrator left behind by
     * an interrupted earlier attempt.
     *
     * Public so the resume semantics can be tested against a real database
     * without driving the whole MySQL-only install pipeline.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAdministrator(array $data): void
    {
        $email = (string) $data['admin_email'];

        /*
         * A previous attempt may have created the administrator and then died
         * before writing the lock (disk full, request timeout). Retrying must
         * not dead-end — but it must not become a password-reset endpoint for
         * whoever reaches /install either. So an existing administrator is only
         * accepted when the submitted password matches; otherwise the account
         * is left untouched and the resume is refused.
         */
        $existing = User::query()->where('email', $email)->first();

        if ($existing instanceof User) {
            if (! $existing->is_admin) {
                throw new RuntimeException("邮箱 {$email} 已被一个非管理员账户占用，请换一个管理员邮箱。");
            }

            if (! Hash::check((string) $data['admin_password'], (string) $existing->password)) {
                throw new RuntimeException("账户 {$email} 已存在，但密码不匹配。上次安装可能已经创建了管理员：请填写与该账户一致的密码以继续，或换一个邮箱。");
            }

            return;
        }

        $admin = new User;
        $admin->forceFill([
            'name' => (string) $data['admin_name'],
            'email' => $email,
            'password' => (string) $data['admin_password'],
            'is_admin' => true,
            'is_active' => true,
            'email_verified_at' => now(),
            'traffic_limit' => 0,
            'traffic_used' => 0,
        ])->save();

        if (! $admin->exists || ! $admin->is_admin) {
            throw new RuntimeException('管理员账户创建失败。');
        }
    }

    /** @param array<string, mixed> $data */
    private function writeSettings(array $data): void
    {
        Setting::put('site_name', (string) $data['site_name']);
        Setting::put('support_email', (string) $data['admin_email']);
    }

    /** @param list<string> $logs */
    private function clearStaleCaches(array &$logs): void
    {
        $cached = base_path('bootstrap/cache/config.php');

        if (is_file($cached)) {
            if (@unlink($cached)) {
                $logs[] = '已清除旧的配置缓存';
            } else {
                $logs[] = '注意：bootstrap/cache/config.php 无法删除，请手动删除，否则新的 .env 不会生效';
            }
        }

        foreach (glob(storage_path('framework/views/*.php')) ?: [] as $compiled) {
            @unlink($compiled);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $logs
     */
    private function writeLock(array $data, array &$logs): void
    {
        $payload = [
            'installed_at' => now()->toIso8601String(),
            'admin_email' => (string) $data['admin_email'],
            'app_url' => (string) $data['site_url'],
            'php_version' => PHP_VERSION,
            'server' => self::serverFingerprint(),
        ];

        $path = $this->lockPath();

        if (! is_dir(dirname($path)) && ! @mkdir(dirname($path), 0775, true) && ! is_dir(dirname($path))) {
            throw new RuntimeException('无法创建目录 '.dirname($path));
        }

        if (@file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException('安装已完成，但无法写入安装锁 '.$path.'。请手动创建该文件，避免安装页被重复访问。');
        }

        @chmod($path, 0600);
        $logs[] = '已写入安装锁，安装入口关闭';
    }

    private function revokeInstallerToken(): void
    {
        @unlink($this->tokenPath());
    }

    private function describePdoError(PDOException $exception): string
    {
        $code = (int) ($exception->errorInfo[1] ?? 0);

        return match ($code) {
            1045 => '用户名或密码不正确（1045）',
            1049 => '数据库不存在（1049）',
            2002 => '数据库主机或端口无法访问（2002）',
            1130 => '该主机不允许连接（1130）',
            default => $exception->getMessage(),
        };
    }
}
