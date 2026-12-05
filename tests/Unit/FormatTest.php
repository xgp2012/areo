<?php

namespace Tests\Unit;

use App\Support\Format;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FormatTest extends TestCase
{
    /**
     * Every case here is a whole quantity that ends in zero. The formatter used
     * to trim trailing zeros unconditionally, which ate the integer part:
     * 100 GB rendered as "1 GB" and 1000 bytes as "1, B".
     *
     * @return array<string, array{int, string}>
     */
    public static function byteCounts(): array
    {
        return [
            'zero' => [0, '0 B'],
            'bytes ending in zero' => [500, '500 B'],
            'exact thousand bytes' => [1000, '1,000 B'],
            'just under a kilobyte' => [1023, '1,023 B'],
            'one kilobyte' => [1024, '1 KB'],
            'one and a half kilobytes' => [1536, '1.5 KB'],
            'ten gigabytes' => [10 * 1024 ** 3, '10 GB'],
            'exactly one hundred gigabytes' => [100 * 1024 ** 3, '100 GB'],
            'one hundred and fifty gigabytes' => [150 * 1024 ** 3, '150 GB'],
            'two hundred gigabytes' => [200 * 1024 ** 3, '200 GB'],
            'four hundred gigabytes' => [400 * 1024 ** 3, '400 GB'],
            'one thousand gigabytes' => [1000 * 1024 ** 3, '1,000 GB'],
            'one terabyte' => [1024 ** 4, '1 TB'],
        ];
    }

    #[DataProvider('byteCounts')]
    public function test_bytes_renders_the_whole_quantity(int $bytes, string $expected): void
    {
        $this->assertSame($expected, Format::bytes($bytes));
    }

    public function test_gb_keeps_a_round_hundred(): void
    {
        $this->assertSame('100 GB', Format::gb(100));
        $this->assertSame('500 GB', Format::gb(500));
    }

    public function test_decimals_are_still_trimmed_when_they_are_insignificant(): void
    {
        $this->assertSame('10 GB', Format::bytes(10 * 1024 ** 3));
        $this->assertSame('1.5 KB', Format::bytes(1536));
    }
}
