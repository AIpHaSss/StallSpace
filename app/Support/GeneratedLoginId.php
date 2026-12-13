<?php

namespace App\Support;

class GeneratedLoginId
{
    public static function format(string $prefix, int|string|null $primaryKey): ?string
    {
        if ($primaryKey === null) {
            return null;
        }

        $value = (string) $primaryKey;

        if (! ctype_digit($value) || (int) $value < 1) {
            return null;
        }

        $normalized = ltrim($value, '0');

        return $prefix.'-'.str_pad($normalized, 4, '0', STR_PAD_LEFT);
    }

    public static function parse(string $value, string $prefix): ?int
    {
        if (! preg_match('/^'.preg_quote($prefix, '/').'-([0-9]{4,})$/D', $value, $matches)) {
            return null;
        }

        $digits = ltrim($matches[1], '0');
        $maximum = (string) PHP_INT_MAX;

        if (
            $digits === ''
            || strlen($digits) > strlen($maximum)
            || (strlen($digits) === strlen($maximum) && strcmp($digits, $maximum) > 0)
        ) {
            return null;
        }

        $primaryKey = (int) $digits;

        if (self::format($prefix, $primaryKey) !== $value) {
            return null;
        }

        return $primaryKey;
    }
}
