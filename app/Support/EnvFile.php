<?php

namespace App\Support;

/**
 * Minimal, dependency-free .env writer.
 *
 * Kept separate from the installer so the escaping rules — which are easy to
 * get subtly wrong and catastrophic to get wrong (a mangled APP_KEY or DB
 * password locks the operator out) — can be unit tested without a database.
 */
final class EnvFile
{
    /**
     * Overwrite the keys we own, keep every other line from the template.
     *
     * @param  array<string, string>  $values
     */
    public static function render(string $template, array $values): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $template) ?: [];
        $written = [];

        foreach ($lines as $index => $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=/', $line, $matches) !== 1) {
                continue;
            }

            $key = $matches[1];

            if (! array_key_exists($key, $values)) {
                continue;
            }

            $lines[$index] = self::line($key, $values[$key]);
            $written[$key] = true;
        }

        foreach ($values as $key => $value) {
            if (! isset($written[$key])) {
                $lines[] = self::line($key, $value);
            }
        }

        $body = array_filter($lines, static fn (string $line): bool => trim($line) !== '');

        return rtrim(implode("\n", $body), "\n")."\n";
    }

    /**
     * Quote a value so phpdotenv reads back exactly the bytes we were given.
     *
     * Double quotes are used because they are the only form that can carry
     * spaces, `#`, quotes and shell-looking characters without truncation.
     */
    public static function line(string $key, string $value): string
    {
        $escaped = str_replace(
            ['\\', '"', '$'],
            ['\\\\', '\\"', '\\$'],
            str_replace(["\r", "\n", "\0"], '', $value),
        );

        return $key.'="'.$escaped.'"';
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function write(string $path, array $values, string $template = ''): void
    {
        $directory = dirname($path);

        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new \RuntimeException('无法创建目录 '.$directory);
        }

        if (@file_put_contents($path, self::render($template, $values), LOCK_EX) === false) {
            throw new \RuntimeException('无法写入 '.$path.'，请确认该路径对运行 PHP 的用户可写。');
        }

        @chmod($path, 0600);
    }
}
