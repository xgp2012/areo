<?php

declare(strict_types=1);

/**
 * 更新站发布工具（命令行）。
 *
 * 这个站点的全部内容都是**静态文件**：把包放进 releases/，再由这个脚本生成
 * api/latest.json 和 index.html。于是它可以托管在任何地方——宝塔、Nginx、
 * GitHub Pages、对象存储、CDN 都行，运行时不需要 PHP，也就没有可被攻击的
 * 动态接口。
 *
 * 用法：
 *   php publish.php --file=../sspanel/release/aero-panel-1.1.0.zip \
 *                   --version=1.1.0 \
 *                   --notes="修复：……" \
 *                   --base-url=https://updates.example.com
 *
 * --base-url 只需要给一次，之后会记在 site.json 里。
 */
const SITE_DIR = __DIR__;

exit(main($argv));

function main(array $argv): int
{
    $options = parseOptions(array_slice($argv, 1));

    if (isset($options['help'])) {
        usage();

        return 0;
    }

    $file = trim((string) ($options['file'] ?? ''));
    $version = trim((string) ($options['version'] ?? ''));
    $notes = (string) ($options['notes'] ?? '');
    $notesFile = trim((string) ($options['notes-file'] ?? ''));
    $minPhp = trim((string) ($options['min-php'] ?? '8.3'));
    $baseUrl = rtrim(trim((string) ($options['base-url'] ?? '')), '/');

    if ($file === '' || $version === '') {
        fwrite(STDERR, "缺少 --file 或 --version。用 --help 看用法。\n");

        return 1;
    }

    /*
     * Windows 控制台默认是 GBK，把中文直接写在 --notes 里传进来会变成乱码，
     * 而 json_encode 会把坏字节原样写进清单。优先从 UTF-8 文件读，并且
     * 无论从哪来都校验一次编码。
     */
    if ($notesFile !== '') {
        if (! is_file($notesFile)) {
            fwrite(STDERR, "找不到更新说明文件：{$notesFile}\n");

            return 1;
        }

        $notes = (string) file_get_contents($notesFile);
    }

    $notes = trim($notes);

    if ($notes !== '' && ! mb_check_encoding($notes, 'UTF-8')) {
        fwrite(STDERR, "更新说明不是合法的 UTF-8。Windows 下请把说明写进一个 UTF-8 文件，用 --notes-file=说明.txt 传进来。\n");

        return 1;
    }

    if (! preg_match('/^\d+(\.\d+){1,3}(-[0-9A-Za-z.]+)?$/', $version)) {
        fwrite(STDERR, "版本号格式不对：{$version}（示例：1.0.0 / 1.2.3-beta）\n");

        return 1;
    }

    $source = realpath($file);

    if ($source === false || ! is_file($source)) {
        fwrite(STDERR, "找不到发布包：{$file}\n");

        return 1;
    }

    if (! assertLooksLikePanelPackage($source)) {
        fwrite(STDERR, "这个 zip 里没有 artisan 或 app/，不像是一个面板发布包：{$file}\n");

        return 1;
    }

    $site = readSiteConfig();

    if ($baseUrl === '') {
        $baseUrl = (string) ($site['base_url'] ?? '');
    }

    if ($baseUrl === '') {
        fwrite(STDERR, "第一次发布需要 --base-url=https://你的域名（之后会记住）。\n");

        return 1;
    }

    if (str_contains($baseUrl, 'example.com')) {
        fwrite(STDERR, "注意：--base-url 还是占位域名（{$baseUrl}）。\n");
        fwrite(STDERR, "      面板会照这个地址去下载，正式发布时请换成真实域名重新跑一次。\n");
    }

    $site['base_url'] = $baseUrl;
    $site['panel'] = (string) ($options['panel'] ?? $site['panel'] ?? 'Aero Panel');
    $site['min_php'] = $minPhp;
    writeJson(SITE_DIR.'/site.json', $site);

    $releasesDir = SITE_DIR.'/releases';

    if (! is_dir($releasesDir) && ! mkdir($releasesDir, 0775, true) && ! is_dir($releasesDir)) {
        fwrite(STDERR, "无法创建 releases/ 目录。\n");

        return 1;
    }

    $name = 'aero-panel-'.$version.'.zip';
    $target = $releasesDir.'/'.$name;

    if (! copy($source, $target)) {
        fwrite(STDERR, "复制发布包失败：{$target}\n");

        return 1;
    }

    $sha256 = hash_file('sha256', $target);

    if (! is_string($sha256)) {
        fwrite(STDERR, "无法计算校验和：{$target}\n");

        return 1;
    }

    $entry = [
        'version' => $version,
        'released_at' => (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
        'notes' => $notes === '' ? null : $notes,
        'file' => 'releases/'.$name,
        'size' => filesize($target) ?: 0,
        'sha256' => $sha256,
    ];

    $releases = readReleases();

    // 同一版本重发时替换：历史里出现两条 1.1.0 只会让人怀疑哪条是真的。
    $releases = array_values(array_filter(
        $releases,
        static fn (array $item): bool => ($item['version'] ?? '') !== $version,
    ));

    $releases[] = $entry;

    usort($releases, static fn (array $a, array $b): int => version_compare((string) $b['version'], (string) $a['version']));

    writeJson(SITE_DIR.'/releases.json', $releases);

    $latest = $releases[0];

    writeJson(SITE_DIR.'/api/latest.json', [
        'version' => $latest['version'],
        'released_at' => $latest['released_at'],
        'notes' => $latest['notes'],
        'download_url' => $baseUrl.'/'.$latest['file'],
        'sha256' => $latest['sha256'],
        'min_php' => (string) $site['min_php'],
        'panel' => (string) $site['panel'],
    ]);

    file_put_contents(SITE_DIR.'/index.html', renderIndex($releases, $site, $baseUrl), LOCK_EX);

    $manifest = $baseUrl.'/api/latest.json';

    echo "已发布 {$version}\n";
    echo '  包大小：'.number_format(((int) $entry['size']) / 1048576, 2)." MB\n";
    echo "  SHA-256：{$sha256}\n";
    echo "  下载地址：{$baseUrl}/{$entry['file']}\n";
    echo "  清单地址：{$manifest}\n";
    echo "\n把面板后台「系统更新」里的更新站地址填成：\n  {$manifest}\n";

    return 0;
}

function usage(): void
{
    echo <<<'TXT'
更新站发布工具

  php publish.php --file=<zip> --version=<x.y.z> [--notes="更新说明"] [--notes-file=说明.txt] [--base-url=https://...]
                  [--min-php=8.3] [--panel="Aero Panel"]

  --file       打好的发布包（php artisan panel:package --with-vendor 的产物）
  --version    这一版的版本号，必须和面板 config/panel.php 的 version 一致
  --notes      更新说明，会显示在更新站页面和面板的更新页上
  --notes-file 从 UTF-8 文件读更新说明（Windows 控制台传中文会乱码，推荐用这个）
  --base-url   这个更新站的公开地址，只在第一次需要
  --min-php    最低 PHP 版本，面板会在下载前先比一次

TXT;
}

/**
 * @param  list<string>  $args
 * @return array<string, string>
 */
function parseOptions(array $args): array
{
    $options = [];

    foreach ($args as $arg) {
        if (! str_starts_with($arg, '--')) {
            continue;
        }

        $arg = substr($arg, 2);

        if ($arg === 'help') {
            $options['help'] = '1';

            continue;
        }

        $parts = explode('=', $arg, 2);
        $options[$parts[0]] = $parts[1] ?? '1';
    }

    return $options;
}

function assertLooksLikePanelPackage(string $path): bool
{
    $zip = new ZipArchive;

    if ($zip->open($path) !== true) {
        return false;
    }

    $hasArtisan = $zip->locateName('artisan') !== false;
    $hasApp = false;

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string) $zip->getNameIndex($index);

        if ($name === 'app' || str_starts_with($name, 'app/')) {
            $hasApp = true;

            break;
        }
    }

    $zip->close();

    return $hasArtisan && $hasApp;
}

/**
 * @return list<array<string, mixed>>
 */
function readReleases(): array
{
    $path = SITE_DIR.'/releases.json';

    if (! is_file($path)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    if (! is_array($decoded)) {
        return [];
    }

    return array_values(array_filter($decoded, static fn (mixed $item): bool => is_array($item) && isset($item['version'])));
}

/**
 * @return array<string, mixed>
 */
function readSiteConfig(): array
{
    $path = SITE_DIR.'/site.json';

    if (! is_file($path)) {
        return [];
    }

    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? $decoded : [];
}

function writeJson(string $path, array $payload): void
{
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if ($json === false) {
        throw new RuntimeException('无法编码 JSON：'.$path);
    }

    $directory = dirname($path);

    if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
        throw new RuntimeException('无法创建目录：'.$directory);
    }

    if (file_put_contents($path, $json."\n", LOCK_EX) === false) {
        throw new RuntimeException('无法写入：'.$path);
    }
}

/**
 * @param  list<array<string, mixed>>  $releases
 * @param  array<string, mixed>  $site
 */
function renderIndex(array $releases, array $site, string $baseUrl): string
{
    $panel = htmlspecialchars((string) ($site['panel'] ?? 'Aero Panel'), ENT_QUOTES);
    $manifestUrl = htmlspecialchars($baseUrl.'/api/latest.json', ENT_QUOTES);
    $latest = $releases[0] ?? null;

    $cards = '';

    foreach ($releases as $index => $release) {
        $version = htmlspecialchars((string) $release['version'], ENT_QUOTES);
        $notes = htmlspecialchars((string) ($release['notes'] ?? '无更新说明'), ENT_QUOTES);
        $size = number_format(((int) ($release['size'] ?? 0)) / 1048576, 2);
        $sha = htmlspecialchars(substr((string) $release['sha256'], 0, 16), ENT_QUOTES).'…';
        $href = htmlspecialchars($baseUrl.'/'.$release['file'], ENT_QUOTES);
        $date = htmlspecialchars((string) ($release['released_at'] ?? ''), ENT_QUOTES);
        $badge = $index === 0 ? '<span class="badge">最新</span>' : '';

        $cards .= <<<HTML
        <article class="release">
            <header class="release-head">
                <div class="release-title"><span class="version">v{$version}</span>{$badge}</div>
                <a class="download" href="{$href}">下载</a>
            </header>
            <p class="release-meta"><time>{$date}</time><span>{$size} MB</span><code>{$sha}</code></p>
            <p class="release-notes">{$notes}</p>
        </article>
        HTML;
    }

    if ($cards === '') {
        $cards = '<p class="empty">还没有发布任何版本。用 <code>php publish.php</code> 发布第一个包。</p>';
    }

    $latestVersion = $latest === null ? '—' : htmlspecialchars((string) $latest['version'], ENT_QUOTES);

    return <<<HTML
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$panel} · 更新站</title>
<style>
:root{color-scheme:dark;--ink:#071215;--panel:#0e2126;--line:#17343c;--paper:#e8f1f2;--muted:#8fa9b0;--faint:#64838b;--flare:#ff8a4c}
*{box-sizing:border-box}
body{margin:0;background:radial-gradient(ellipse at 20% -10%,#123038 0,transparent 55%),var(--ink);color:var(--paper);font:15px/1.65 "Inter","Segoe UI","Microsoft YaHei",sans-serif}
.shell{max-width:880px;margin:0 auto;padding:56px 24px 72px}
.eyebrow{font-size:12px;letter-spacing:.18em;text-transform:uppercase;color:var(--flare);margin:0 0 10px}
h1{margin:0 0 12px;font-size:clamp(28px,5vw,42px);letter-spacing:-.03em}
.lede{margin:0 0 8px;color:var(--muted);max-width:62ch}
.panel{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:18px 20px;margin:28px 0}
.panel h2{margin:0 0 10px;font-size:14px;color:var(--muted);font-weight:600}
code{font-family:"IBM Plex Mono",ui-monospace,Consolas,monospace;font-size:.82em;color:var(--paper);overflow-wrap:anywhere}
.manifest{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.manifest code{flex:1;min-width:240px;padding:9px 12px;background:#071215;border:1px solid var(--line);border-radius:8px}
.release{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:16px 18px;margin:0 0 14px}
.release-head{display:flex;align-items:center;justify-content:space-between;gap:12px}
.release-title{display:flex;align-items:center;gap:10px}
.version{font-family:"IBM Plex Mono",ui-monospace,monospace;font-size:17px;font-weight:600}
.badge{font-size:11px;padding:2px 9px;border-radius:999px;color:var(--flare);border:1px solid rgba(255,138,76,.35);background:rgba(255,138,76,.08)}
.download{padding:7px 16px;border-radius:8px;background:var(--flare);color:#0b1a1e;font-weight:700;text-decoration:none;font-size:13px}
.download:hover{background:#e2703a}
.release-meta{display:flex;gap:14px;flex-wrap:wrap;margin:8px 0 10px;font-size:12px;color:var(--faint)}
.release-notes{margin:0;color:var(--muted);white-space:pre-wrap;font-size:14px}
.empty{color:var(--muted)}
footer{margin-top:36px;padding-top:18px;border-top:1px solid var(--line);color:var(--faint);font-size:12px}
</style>
</head>
<body>
<div class="shell">
    <p class="eyebrow">Update Source</p>
    <h1>{$panel} 更新站</h1>
    <p class="lede">面板后台「系统更新」把这个地址填成更新源即可。最新版本：<code>v{$latestVersion}</code>。</p>

    <section class="panel">
        <h2>更新清单地址（填到面板的「更新站地址」里）</h2>
        <div class="manifest"><code>{$manifestUrl}</code></div>
    </section>

    {$cards}

    <footer>静态站点：没有动态接口，可以直接放在任何 web 服务器或对象存储上。</footer>
</div>
</body>
</html>
HTML;
}
