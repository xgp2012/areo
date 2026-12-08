<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Branding;
use App\Support\MailSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * 逐步检查 SMTP：配置 → TCP → TLS → EHLO → AUTH →（可选）真发一封。
 *
 * 为什么要有：面板只能把 Symfony 的异常原文丢出来，而「535 认证失败」背后的
 * 原因（授权码尾部有空格、用了登录密码、服务器要求 465+SSL 却配了 587+TLS）
 * 在原文里看不出来。这里把每一步单独打出来，哪一步红就是哪一环的问题。
 */
final class TestMailSettings extends Command
{
    protected $signature = 'panel:mail-test
        {--to= : 收件人；默认发给最早的管理员}
        {--check-only : 只检查到 AUTH，不真发信}';

    protected $description = '逐步检查 SMTP（配置/TCP/TLS/EHLO/AUTH），可选发一封测试邮件';

    public function handle(): int
    {
        // 刚在后台保存的值要立刻生效，不能等下一个请求。
        MailSettings::apply();

        $host = (string) config('mail.mailers.smtp.host');
        $port = (int) config('mail.mailers.smtp.port');
        $username = config('mail.mailers.smtp.username');
        $password = config('mail.mailers.smtp.password');
        $scheme = config('mail.mailers.smtp.scheme');
        $from = (string) config('mail.from.address');
        $encryption = MailSettings::encryption();

        $this->line('<options=bold>当前配置</>');
        $this->line('  host        '.($host !== '' ? $host : '（空）').':'.$port);
        $this->line('  encryption  '.$encryption.($scheme !== null ? ' (scheme: '.$scheme.')' : ''));
        $this->line('  username    '.($username !== null && $username !== '' ? $username : '（空 —— 不会做认证）'));
        $this->line('  password    '.($password === null ? '（空）' : '已设置（'.strlen($password).' 字符）'));
        $this->line('  from        '.($from !== '' ? $from : '（空）'));
        $this->newLine();

        if (! MailSettings::isConfigured()) {
            $this->error('还没配好：主机与发件地址都必须填。');

            return self::FAILURE;
        }

        $status = $this->probe($host, $port, $encryption === 'ssl', $username, $password);

        if ($status !== self::SUCCESS) {
            return $status;
        }

        if ($this->option('check-only')) {
            $this->newLine();
            $this->info('只检查到这里（--check-only）。');

            return self::SUCCESS;
        }

        return $this->send($from);
    }

    /**
     * 建立连接并走完 EHLO / STARTTLS / AUTH。只读，不发信。
     */
    private function probe(string $host, int $port, bool $implicitTls, ?string $username, ?string $password): int
    {
        $target = ($implicitTls ? 'ssl://' : 'tcp://').$host.':'.$port;

        $this->line('<options=bold>[连接]</> '.$host.':'.$port.($implicitTls ? '（隐式 TLS）' : ''));

        $started = microtime(true);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($target, $errno, $errstr, 10);

        if ($socket === false) {
            $this->error('   失败：'.($errstr !== '' ? $errstr : '无法连接').'（errno '.$errno.'）');
            $this->line('   → 端口写错、服务器出站被 IDC 封（25/465/587 很常见），或防火墙拦截。');

            return self::FAILURE;
        }

        $this->info(sprintf('   成功（%.0f ms）', (microtime(true) - $started) * 1000));

        stream_set_timeout($socket, 10);

        $greeting = $this->read($socket);
        $this->line('   问候：'.trim($greeting));

        $this->line('<options=bold>[EHLO]</>');
        fwrite($socket, "EHLO aero-panel\r\n");
        $ehlo = $this->read($socket);

        foreach (array_filter(array_map('trim', explode("\n", trim($ehlo)))) as $line) {
            $this->line('   '.$line);
        }

        if (! $implicitTls && MailSettings::encryption() === 'tls' && stripos($ehlo, 'STARTTLS') !== false) {
            $this->line('<options=bold>[STARTTLS]</>');
            fwrite($socket, "STARTTLS\r\n");
            $reply = trim($this->read($socket));

            if (! str_starts_with($reply, '220')) {
                $this->error('   失败：'.$reply);

                return self::FAILURE;
            }

            if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                $this->error('   失败：TLS 握手没成（证书不被信任，或服务器不支持）');

                return self::FAILURE;
            }

            $this->info('   成功');
            fwrite($socket, "EHLO aero-panel\r\n");
            $this->read($socket);
        }

        if ($username === null || $username === '' || $password === null) {
            $this->warn('[AUTH] 跳过：没有用户名或密码。服务器要求认证时，这里就会得到 535。');
            fclose($socket);

            return self::SUCCESS;
        }

        $this->line('<options=bold>[AUTH LOGIN]</>');
        fwrite($socket, "AUTH LOGIN\r\n");
        $reply = trim($this->read($socket));

        if (! str_starts_with($reply, '334')) {
            $this->error('   服务器没有进入用户名交换：'.$reply);

            return self::FAILURE;
        }

        fwrite($socket, base64_encode($username)."\r\n");
        $this->read($socket);
        fwrite($socket, base64_encode($password)."\r\n");
        $reply = trim($this->read($socket));

        if (! str_starts_with($reply, '235')) {
            $this->error('   认证被拒，服务器原文：');
            $this->line('   '.$reply);
            $this->newLine();
            $this->line('   按顺序核对：');
            $this->line('   ① 密码是「授权码」而不是邮箱登录密码（QQ/163/企业邮都要求授权码）；');
            $this->line('   ② 邮箱设置里 SMTP 服务已开启（QQ/163 默认关闭）；');
            $this->line('   ③ 用户名是完整邮箱，且与发件地址一致；');
            $this->line('   ④ 端口与加密方式配套：465→ssl，587→tls，25→none。');

            return self::FAILURE;
        }

        $this->info('   认证成功');

        fwrite($socket, "QUIT\r\n");
        fclose($socket);

        return self::SUCCESS;
    }

    private function send(string $from): int
    {
        $to = (string) ($this->option('to') ?? '');

        if ($to === '') {
            $to = (string) User::query()->where('is_admin', true)->orderBy('id')->value('email');
        }

        if ($to === '') {
            $this->warn('没有收件人：用 --to= 指定一个。');

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('<options=bold>[发信]</> → '.$to);

        try {
            Mail::raw(
                '这是一封来自 '.Branding::name()." 的测试邮件。\n\n能看到它，说明 SMTP 配置可用。",
                static function ($message) use ($to): void {
                    $message->to($to)->subject('SMTP 测试 · '.Branding::name());
                },
            );
        } catch (Throwable $exception) {
            $this->error('   发送失败：'.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('   已交给 SMTP 服务器（发件人 '.$from.'）。没收到就看垃圾箱与退信。');

        return self::SUCCESS;
    }

    /** 读一条（可能是多行的）SMTP 回复。 */
    private function read($socket): string
    {
        $buffer = '';

        while (($line = fgets($socket, 1024)) !== false) {
            $buffer .= $line;

            // 多行回复形如 `250-...`，最后一行是 `250 ...`
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }

        return $buffer;
    }
}
