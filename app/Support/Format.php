<?php

namespace App\Support;

final class Format
{
    private const UNITS = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

    /** Human readable byte size, e.g. 1.4 GB */
    public static function bytes(int|float|null $bytes, int $precision = 2): string
    {
        $bytes = (float) ($bytes ?? 0);

        if ($bytes <= 0) {
            return '0 B';
        }

        /*
         * Clamped at both ends: log(0.5, 1024) is negative, so the old
         * `min()`-only clamp left the power at -1 and self::UNITS[-1] raised
         * "Undefined array key -1" — an ErrorException under Laravel.
         */
        $power = max(0, min((int) floor(log($bytes, 1024)), count(self::UNITS) - 1));
        $value = $bytes / (1024 ** $power);

        /*
         * A fraction of a byte keeps its decimals instead of being rounded up
         * to "1 B": the clamp above means such a value now lands in the byte
         * bucket, where the integer-only rule would misreport it.
         */
        $decimals = $power === 0
            ? ($value < 1 ? $precision : 0)
            : ($value >= 100 ? 0 : ($value >= 10 ? 1 : $precision));

        $text = number_format($value, $decimals);

        /*
         * Only trim when there are decimals to trim. Trimming unconditionally
         * eats significant zeros in the integer part: 100 GB became "1 GB" and
         * 1000 bytes became "1, B", because rtrim() cannot tell "100" the
         * quantity from "1.00" the padded decimal.
         */
        if ($decimals > 0) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text.' '.self::UNITS[$power];
    }

    public static function gb(int|float|null $gb, int $precision = 2): string
    {
        return self::bytes(((float) ($gb ?? 0)) * 1024 ** 3, $precision);
    }

    public static function money(float|string|null $amount, string $currency = '¥'): string
    {
        return $currency.number_format((float) ($amount ?? 0), 2);
    }

    public static function percent(float|int|null $value, int $precision = 1): string
    {
        return number_format((float) ($value ?? 0), $precision).'%';
    }

    public static function dateTime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof \DateTimeInterface
            ? $value->format('Y-m-d H:i')
            : (string) $value;
    }

    public static function date(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : (string) $value;
    }
}
