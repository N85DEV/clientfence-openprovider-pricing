<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

final class Policy
{
    public const DAY = 86400;
    public const IMPACT = 'Existing domains can renew at the new rate unless an override or free renewal applies. '
        . 'Renewal rates also affect later registration years. A cart or an unsaved estimate can reprice. Stored quote lines and issued invoices retain their amounts. '
        . 'Discounts, external storefronts and custom agreements can change actual receipts. '
        . 'Automatic runs affect the default-currency TLD catalogue only. Review these effects before enabling.';

    public static function initial(): array
    {
        return ['mode' => 'review', 'account' => 0, 'sandbox' => true, 'base' => '', 'binding' => '', 'scope' => '', 'enabled_by' => 0,
            'rules' => Engine::DEFAULTS, 'tlds' => []];
    }

    public static function flag(mixed $value): bool
    {
        return match ($value) {
            '1', 1, true => true,
            '0', 0, false => false,
            default => throw new \InvalidArgumentException('Expected an explicit on or off value.'),
        };
    }

    public static function id(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || is_bool($value) || is_float($value)) {
            throw new \InvalidArgumentException('Select a valid record.');
        }

        return $id;
    }

    /** Empty override inputs inherit. The administrator may override an inherited cap with "none". */
    public static function override(array $rules): array
    {
        $overrides = [];
        foreach ($rules as $key => $value) {
            if (!array_key_exists($key, Engine::DEFAULTS) || !is_string($value)) {
                throw new \InvalidArgumentException('Unknown override.');
            }
            if ($value === '') {
                continue;
            }
            $overrides[$key] = $value === 'none' && in_array($key, ['min_profit', 'max_profit', 'min_margin', 'max_margin'], true)
                ? '' : $value;
        }

        return $overrides;
    }

    public static function rule(array $settings, string $tld, string $op): array
    {
        $local = $settings['tlds'][$tld] ?? [];

        return Engine::rules(($local[$op] ?? []) + ($local['all'] ?? []) + $settings['rules']);
    }

    public static function lock(array $tld, array $settings, string $operation): string
    {
        $local = $settings['tlds'][$tld['tld']] ?? [];

        return match (true) {
            (int) $tld['tld_registrar_id'] !== $settings['account'] => 'Other registrar',
            $local && ($local['id'] ?? null) !== (int) $tld['id'] => 'TLD was replaced. Enrol it again.',
            (int) $tld['price_locked'] !== 0 => 'Keep my price',
            (int) $tld['active'] !== 1 => 'Inactive TLD',
            $local['excluded'] ?? false => 'Excluded',
            $local['paused'] ?? false => 'Paused',
            $local['locked'] ?? false => 'Module price lock',
            !in_array($operation, $local['opt'] ?? [], true) => 'Not opted in',
            $operation === 'register' && (int) $tld['allow_register'] !== 1 => 'Registration disabled',
            $operation === 'transfer' && (int) $tld['allow_transfer'] !== 1 => 'Transfer disabled',
            default => '',
        };
    }

    public static function periods(array $tld): array
    {
        $min = (int) $tld['min_years'];
        if ($min < 1 || $min > 10) {
            return [];
        }
        $raw = trim((string) $tld['periods']);
        if ($raw === '') {
            return range($min, min(10, $min + 4));
        }
        if (!preg_match('/^[1-9][0-9]?(?:,[1-9][0-9]?)*$/D', $raw)) {
            return [];
        }
        $values = array_map('intval', explode(',', $raw));
        sort($values);

        return $values[0] < $min || max($values) > 10 ? [] : array_unique($values);
    }

    /** ClientFence caps an order over nine years at renewal. The registration term stays unchanged. */
    public static function renewalPeriods(array $tld): array
    {
        return array_values(array_unique(array_map(static fn ($years) => min(9, $years), self::periods($tld))));
    }

    public static function fresh(int $observed, int $now): bool
    {
        return $observed > 0 && $observed <= $now && $now - $observed < self::DAY;
    }
}
