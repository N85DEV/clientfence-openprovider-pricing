<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

/** Unsigned external decimals. All arithmetic is independent of the process bcscale. */
final class Decimal
{
    public static function read(mixed $value, int $places = 8): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]{0,11})(?:\.([0-9]{1,12}))?$/D', $value, $m)
            || strlen(rtrim($m[2] ?? '', '0')) > $places) {
            throw new \InvalidArgumentException('Use unsigned decimal numbers with the supported precision.');
        }

        return bcadd($value, '0', $places);
    }

    public static function add(string $a, string $b): string
    {
        return bcadd($a, $b, 24);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, 24);
    }

    public static function mul(string $a, string $b): string
    {
        return bcmul($a, $b, 24);
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp($a, $b, 24);
    }

    /** Nearest minor unit, half away from zero. */
    public static function round(string $value, int $scale = 2): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';

        return bcadd($value, self::cmp($value, '0') < 0 ? '-' . $half : $half, $scale);
    }

    /** Ceiling of a nonnegative ratio to a positive multiple, without a truncated intermediate quotient. */
    public static function up(string $numerator, string $denominator, string $step): string
    {
        $divisor = self::mul($denominator, $step);
        $n = bcdiv($numerator, $divisor, 0);
        if (self::cmp(self::mul($n, $divisor), $numerator) < 0) {
            $n = bcadd($n, '1', 0);
        }

        return bcmul($step, $n, 2);
    }

    public static function percent(string $part, string $whole): ?string
    {
        return self::cmp($whole, '0') === 0 ? null : self::round(bcdiv(self::mul($part, '100'), $whole, 12));
    }
}
