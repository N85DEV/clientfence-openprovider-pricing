<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

use ClientFence\Mod\Oppricing\Decimal as D;

final class Engine
{
    public const DEFAULTS = [
        'method' => 'margin', 'target' => '10', 'fee' => '0', 'payment' => '0.00',
        'processing' => '0.00', 'basis' => 'operation', 'min_profit' => '', 'max_profit' => '',
        'min_margin' => '', 'max_margin' => '', 'step' => '0.01', 'buffer' => '0',
        'threshold' => '20', 'fee_base' => 'gross', 'fee_round' => 'half_up',
    ];

    public static function rules(array $input): array
    {
        if (array_diff_key($input, self::DEFAULTS)) {
            throw new \InvalidArgumentException('Unknown pricing option.');
        }
        $rules = $input + self::DEFAULTS;
        $choices = [
            'method' => ['margin', 'markup'], 'basis' => ['domain', 'operation', 'transaction'],
            'fee_base' => ['gross', 'net'], 'fee_round' => ['half_up', 'up'],
        ];
        foreach ($rules as $key => $value) {
            if (isset($choices[$key])) {
                if (!in_array($value, $choices[$key], true)) {
                    throw new \InvalidArgumentException('Unknown pricing method or fee option.');
                }
                continue;
            }
            if ($value === '' && in_array($key, ['min_profit', 'max_profit', 'min_margin', 'max_margin'], true)) {
                continue;
            }
            $amount = in_array($key, ['payment', 'processing', 'min_profit', 'max_profit', 'step'], true);
            $rules[$key] = D::read($value, $amount ? 2 : 4);
            if (!$amount && D::cmp($rules[$key], '100') >= 0
                && !in_array($key, ['threshold'], true) && !($key === 'target' && $rules['method'] === 'markup')) {
                throw new \InvalidArgumentException('Rates and margins must be below 100%.');
            }
        }
        if (D::cmp($rules['step'], '0') <= 0) {
            throw new \InvalidArgumentException('Rounding increment must be positive.');
        }
        foreach (['profit', 'margin'] as $unit) {
            if ($rules['max_' . $unit] !== '' && D::cmp($rules['min_' . $unit] ?: '0', $rules['max_' . $unit]) > 0) {
                throw new \InvalidArgumentException('The minimum exceeds its maximum.');
            }
        }
        self::rates($rules, '0');

        return $rules;
    }

    private static function rates(array $r, string $tax): array
    {
        $fee = bcdiv($r['fee'], '100', 6);
        $effective = $r['fee_base'] === 'gross' ? D::mul($fee, D::add('1', $tax)) : $fee;
        $margin = $r['min_margin'] ?: '0';
        if ($r['method'] === 'margin' && D::cmp($r['target'], $margin) > 0) {
            $margin = $r['target'];
        }
        $margin = bcdiv($margin, '100', 6);
        $available = D::sub('1', $effective);
        if (D::cmp($available, $margin) <= 0) {
            throw new \InvalidArgumentException('Payment fees and required margin must total less than 100%.');
        }

        return [$fee, $available, $margin];
    }

    /**
     * Cost is the total for one operation, or the entire batch for a calculator simulation.
     * FX is units of wholesale currency per one retail unit. Pass null only for same currency.
     * Keep the conversion denominator in every comparison, including the cap and rollback checks.
     */
    public static function quote(
        mixed $cost,
        array $rules = [],
        mixed $fx = null,
        mixed $taxRate = '0',
        mixed $atPrice = null,
        int $domains = 1,
        int $operations = 1,
    ): array {
        $r = self::rules($rules);
        $cost = D::read($cost);
        $den = $fx === null ? '1' : D::read($fx);
        $taxRate = D::read($taxRate, 4);
        if (D::cmp($cost, '0') <= 0 || D::cmp($den, '0') <= 0 || D::cmp($taxRate, '100') > 0
            || $domains < 1 || $domains > $operations || $operations > 10000) {
            throw new \InvalidArgumentException('Check the wholesale price, rate, tax and batch counts.');
        }
        $tax = bcdiv($taxRate, '100', 6);
        [$fee, $available, $margin] = self::rates($r, $tax);
        $units = match ($r['basis']) {
            'domain' => $domains, 'operation' => $operations, 'transaction' => 1,
        };
        $processing = bcmul($r['processing'], (string) $units, 2);
        $fixed = D::add($processing, $r['payment']);
        $wholesale = $fx === null ? $cost : D::mul($cost, D::add('1', bcdiv($r['buffer'], '100', 6)));
        $base = D::add($wholesale, D::mul($fixed, $den));
        $floor = D::mul($r['min_profit'] ?: '0', $den);
        if ($r['method'] === 'markup') {
            $uplift = D::mul($wholesale, bcdiv($r['target'], '100', 6));
            if (D::cmp($uplift, $floor) > 0) {
                $floor = $uplift;
            }
        }
        $divisor = D::mul($den, D::sub($available, $margin));
        $numerator = $base;
        if (D::cmp(D::mul($base, $available), D::mul(D::add($base, $floor), D::sub($available, $margin))) < 0) {
            $numerator = D::add($base, $floor);
            $divisor = D::mul($den, $available);
        }
        $sale = $atPrice === null ? D::up($numerator, $divisor, $r['step']) : D::read($atPrice, 2);
        // A rounded fee can move the result below the exact floor. Never accept a shortfall.
        for ($attempt = 0; ; ++$attempt) {
            if ($attempt > 1000 || D::cmp($sale, '999999999999.99') > 0) {
                throw new \InvalidArgumentException('Price or rounding search exceeds supported limits. Review the rule.');
            }
            $vat = D::round(D::mul($sale, $tax));
            $feeBase = $r['fee_base'] === 'gross' ? D::add($sale, $vat) : $sale;
            $proportional = D::mul($feeBase, $fee);
            $charged = $r['fee_round'] === 'up' ? D::up($proportional, '1', '0.01') : D::round($proportional);
            $profit = D::sub(D::mul(D::sub($sale, $charged), $den), $base);
            $revenue = D::mul($sale, $den);
            $short = D::cmp($profit, $floor) < 0 || D::cmp($profit, D::mul($margin, $revenue)) < 0
                || D::cmp(D::mul($sale, $divisor), $numerator) < 0;
            if (!$short || $atPrice !== null) {
                break;
            }
            $sale = bcadd($sale, $r['step'], 2);
        }
        $reason = $short ? 'Below profit floor' : '';
        if (D::cmp($profit, '0') < 0) {
            $reason = 'Below cost';
        } elseif ($r['max_profit'] !== '' && D::cmp($profit, D::mul($r['max_profit'], $den)) > 0) {
            $reason = 'Profit cap exceeded';
        } elseif ($r['max_margin'] !== '' && D::cmp($profit, D::mul(bcdiv($r['max_margin'], '100', 6), $revenue)) > 0) {
            $reason = 'Margin cap exceeded';
        } elseif ($atPrice !== null && $reason === '' && D::cmp(bcmod($sale, $r['step'], 2), '0') !== 0) {
            $reason = 'Outside rounding increment';
        }

        return [
            'price' => $sale, 'raw' => bcdiv($numerator, $divisor, 12),
            'converted' => bcdiv($wholesale, $den, 12), 'tax' => $vat, 'processing' => $processing,
            'percent_fee' => $charged, 'payment' => bcadd($charged, $r['payment'], 2),
            'profit' => D::round(bcdiv($profit, $den, 14)), 'margin' => D::percent($profit, $revenue),
            'reason' => $reason, 'below_cost' => D::cmp($profit, '0') < 0,
        ];
    }

    public static function change(string $old, string $new, string $threshold): array
    {
        $old = D::read($old, 2);
        $delta = bcsub(D::read($new, 2), $old, 2);

        return [
            'delta' => $delta, 'percent' => D::percent($delta, $old),
            'review' => D::cmp($old, '0') === 0 || D::cmp(D::mul(ltrim($delta, '-'), '100'), D::mul($old, D::read($threshold, 4))) > 0,
        ];
    }
}
