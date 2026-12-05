<?php

namespace Tests\Unit;

use App\Support\EnvFile;
use Dotenv\Dotenv;
use PHPUnit\Framework\TestCase;

class EnvFileTest extends TestCase
{
    public function test_it_overwrites_owned_keys_and_keeps_the_rest(): void
    {
        $template = implode("\n", [
            '# comment stays',
            'APP_NAME=Laravel',
            'APP_ENV=local',
            'CUSTOM_KEY=keep-me',
            '',
        ]);

        $rendered = EnvFile::render($template, [
            'APP_ENV' => 'production',
            'DB_PASSWORD' => 'secret',
        ]);

        $this->assertStringContainsString('# comment stays', $rendered);
        $this->assertStringContainsString('APP_NAME=Laravel', $rendered);
        $this->assertStringContainsString('CUSTOM_KEY=keep-me', $rendered);
        $this->assertStringContainsString('APP_ENV="production"', $rendered);
        $this->assertStringContainsString('DB_PASSWORD="secret"', $rendered);
    }

    /**
     * A mangled APP_KEY or DB password locks the operator out of a panel they
     * just installed, so the round trip through phpdotenv is asserted here.
     */
    public function test_phpdotenv_reads_back_the_exact_original_bytes(): void
    {
        $tricky = [
            'App "Quoted" Name',
            'pa$$word with $dollar',
            'back\\slash\\and\\more',
            'hash # inside',
            'spaces   and\ttabs',
            'unicode 中文密码',
        ];

        $values = [];

        foreach ($tricky as $index => $value) {
            $values['KEY_'.$index] = $value;
        }

        $rendered = EnvFile::render('', $values);

        $directory = sys_get_temp_dir().'/envfile-'.bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        file_put_contents($directory.'/.env', $rendered);

        try {
            $parsed = Dotenv::createImmutable($directory)->load();

            foreach ($values as $key => $expected) {
                $this->assertSame($expected, $parsed[$key], "key {$key} did not round trip");
            }
        } finally {
            @unlink($directory.'/.env');
            @rmdir($directory);
        }
    }

    public function test_it_strips_newlines_that_would_break_the_file(): void
    {
        $this->assertSame('KEY="ab"', EnvFile::line('KEY', "a\nb"));
        $this->assertSame('KEY="ab"', EnvFile::line('KEY', "a\r\nb"));
    }

    public function test_empty_template_still_writes_every_value(): void
    {
        $rendered = EnvFile::render('', ['A' => '1', 'B' => '2']);

        $this->assertSame("A=\"1\"\nB=\"2\"\n", $rendered);
    }
}
