<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

final class Catalogue
{
    public const OPS = ['register', 'renew', 'transfer'];
    public const FIELDS = ['register' => 'price_registration', 'renew' => 'price_renew', 'transfer' => 'price_transfer'];

    public static function name(mixed $name): string
    {
        if (!is_string($name) || strlen($name) > 253
            || !preg_match('/^\.?[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/iD', $name)) {
            throw new \InvalidArgumentException('Use a valid ASCII or punycode extension.');
        }

        return '.' . strtolower(ltrim($name, '.'));
    }

    public static function money(mixed $price): ?array
    {
        if (!is_array($price) || !is_string($price['currency'] ?? null) || !preg_match('/^[A-Z]{3}$/D', $price['currency'])) {
            return null;
        }
        try {
            return ['amount' => Decimal::read($price['price'] ?? null), 'currency' => $price['currency']];
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** Keep only fields needed for decisions. The actual operation quote is checked before eligibility. */
    public static function item(array $row): array
    {
        $name = self::name($row['name'] ?? null);
        $p = is_array($row['prices'] ?? null) ? $row['prices'] : [];
        $min = $row['min_period'] ?? null;
        $max = $row['max_period'] ?? null;
        $valid = is_int($min) && is_int($max) && $min > 0 && $max >= $min && $max <= 100
            && $min === ($p['min_period'] ?? null) && $max === ($p['max_period'] ?? null);
        $setup = self::money($p['setup_price']['reseller'] ?? null);
        $risk = match (true) {
            ($row['status'] ?? null) !== 'ACT' => 'Inactive extension',
            !$valid => 'Conflicting or unknown term limits',
            !empty($p['reseller_price']['promotion_details']) || !empty($row['is_promotion']) => 'Promotional catalogue',
            !empty($row['is_premium']) => 'Premium extension',
            default => '',
        };
        $cost = [];
        $reason = [];
        foreach (self::OPS as $op) {
            $field = ($op === 'register' ? 'create' : $op) . '_price';
            $cost[$op] = self::money($p[$field]['reseller'] ?? null);
            $reason[$op] = $risk ?: match (true) {
                !empty($p[$field]['promotion_details']) => 'Promotional operation',
                $op === 'register' && ($setup === null || Decimal::cmp($setup['amount'], '0') !== 0) => 'Unknown or additional setup charge',
                $op !== 'register' && ($row[$op . '_available'] ?? null) !== true => 'Unavailable operation',
                $cost[$op] === null => 'Missing or invalid reseller price',
                Decimal::cmp($cost[$op]['amount'], '0') === 0 => $op === 'transfer' ? 'Free transfer' : 'Zero wholesale price',
                default => '',
            };
        }

        return ['tld' => $name, 'min' => $valid ? $min : null, 'max' => $valid ? $max : null, 'cost' => $cost, 'reason' => $reason];
    }

    /** A minimum-term create total includes the later years. A TLD retail field holds only year one. */
    public static function firstYear(string $total, string $renewal, int $years): string
    {
        if ($years < 1 || $years > 100) {
            throw new \InvalidArgumentException('Unknown term.');
        }
        $first = bcsub(Decimal::read($total), Decimal::mul(Decimal::read($renewal), (string) ($years - 1)), 8);
        if (Decimal::cmp($first, '0') <= 0) {
            throw new \InvalidArgumentException('Minimum term cannot be decomposed.');
        }

        return $first;
    }
}
