<?php

namespace App\Core;

class Decimal
{
    private static function normalize(mixed $value): string
    {
        if ($value === null || $value === false || $value === '') {
            return '0';
        }
        if (is_float($value)) {
            return number_format($value, 10, '.', '');
        }
        return (string) $value;
    }

    public static function add(mixed $a, mixed $b, int $scale = 2): string
    {
        return bcadd(self::normalize($a), self::normalize($b), $scale);
    }

    public static function sub(mixed $a, mixed $b, int $scale = 2): string
    {
        return bcsub(self::normalize($a), self::normalize($b), $scale);
    }

    public static function mul(mixed $a, mixed $b, int $scale = 2): string
    {
        return bcmul(self::normalize($a), self::normalize($b), $scale);
    }

    public static function div(mixed $a, mixed $b, int $scale = 4): string
    {
        $b = self::normalize($b);
        if (bccomp($b, '0', $scale) === 0) {
            throw new \InvalidArgumentException('Division by zero');
        }
        return bcdiv(self::normalize($a), $b, $scale);
    }

    public static function round(mixed $value, int $precision = 2): string
    {
        $value = self::normalize($value);
        if ($precision < 0) {
            $factor = bcpow('10', (string) (-$precision));
            return bcmul(self::round(bcdiv($value, $factor, 0), 0), $factor, 0);
        }
        $half = '0.' . str_repeat('0', $precision) . '5';
        if (bccomp($value, '0', $precision + 2) >= 0) {
            return bcadd($value, $half, $precision);
        }
        return bcsub($value, $half, $precision);
    }

    public static function sum(array $values, int $scale = 2): string
    {
        $result = '0';
        foreach ($values as $v) {
            $result = bcadd($result, self::normalize($v), $scale);
        }
        return $result;
    }

    public static function compare(mixed $a, mixed $b, int $scale = 2): int
    {
        return bccomp(self::normalize($a), self::normalize($b), $scale);
    }

    public static function eq(mixed $a, mixed $b, int $scale = 2): bool
    {
        return self::compare($a, $b, $scale) === 0;
    }

    public static function gt(mixed $a, mixed $b, int $scale = 2): bool
    {
        return self::compare($a, $b, $scale) > 0;
    }

    public static function gte(mixed $a, mixed $b, int $scale = 2): bool
    {
        return self::compare($a, $b, $scale) >= 0;
    }

    public static function lt(mixed $a, mixed $b, int $scale = 2): bool
    {
        return self::compare($a, $b, $scale) < 0;
    }

    public static function lte(mixed $a, mixed $b, int $scale = 2): bool
    {
        return self::compare($a, $b, $scale) <= 0;
    }

    public static function max(mixed $a, mixed $b, int $scale = 2): string
    {
        return self::gt($a, $b, $scale) ? self::normalize($a) : self::normalize($b);
    }

    public static function min(mixed $a, mixed $b, int $scale = 2): string
    {
        return self::lt($a, $b, $scale) ? self::normalize($a) : self::normalize($b);
    }

    public static function isZero(mixed $value, int $scale = 2): bool
    {
        return self::eq($value, 0, $scale);
    }

    public static function format(mixed $value, int $decimals = 2): string
    {
        $rounded = self::round($value, $decimals);
        if (str_contains($rounded, '.')) {
            $parts = explode('.', $rounded);
            $parts[1] = str_pad($parts[1], $decimals, '0');
            $parts[1] = substr($parts[1], 0, $decimals);
            return $parts[0] . '.' . $parts[1];
        }
        return $rounded . '.' . str_repeat('0', $decimals);
    }

    public static function toFloat(mixed $value): float
    {
        return (float) self::normalize($value);
    }
}
