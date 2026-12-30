<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

use ClientFence\Mod\Oppricing\Decimal as D;

/** Separates a TLD's catalogue fields from the full amount charged for each supported term. */
final class Planner
{
    /** Request only standard-name evidence for enrolled actions. An unverified list price is never actionable. */
    public static function needs(array $tld, array $item, array $settings): array
    {
        $needs = [];
        $periods = Policy::periods($tld);
        foreach (Catalogue::OPS as $op) {
            if (Policy::lock($tld, $settings, $op) !== '' || $item['reason'][$op] !== '') {
                continue;
            }
            if ($op === 'transfer') {
                $needs['transfer:1'] = ['transfer', 1];
                continue;
            }
            if ($periods === [] || min($periods) < $item['min'] || max($periods) > $item['max']) {
                continue;
            }
            if ($op === 'register' || ((int) $tld['allow_register'] === 1 && max($periods) > 1)) {
                foreach (array_unique([$item['min'], ...$periods]) as $years) {
                    $needs["register:$years"] = ['register', $years];
                }
            }
            if ($op === 'renew' || max($periods) > 1) {
                $renewals = $op === 'renew' ? Policy::renewalPeriods($tld) : [];
                if ($op === 'register' || (int) $tld['allow_register'] === 1) {
                    $renewals = [...$renewals, ...$periods];
                }
                foreach (array_unique([1, $item['min'], ...$renewals]) as $years) {
                    $needs["renew:$years"] = ['renew', $years];
                }
            }
        }

        return $needs;
    }

    public static function propose(
        string $op,
        array $tld,
        array $settings,
        array $context,
        ?array $item,
        array $quotes,
        int $observed,
        int $now,
    ): array {
        $rule = Policy::rule($settings, $tld['tld'], $op);
        $cost = $item['cost'][$op] ?? null;
        $old = $tld[Catalogue::FIELDS[$op]];
        $proposal = [
            'tld' => $tld, 'operation' => $op, 'old' => $old, 'new' => null, 'currency' => $context['currency'],
            'cost' => $cost, 'observed' => $observed, 'rule' => $rule, 'tax' => $context['tax'],
            'item' => $item, 'quotes' => $quotes, 'status' => 'review', 'reason' => '', 'approvable' => false,
        ];
        $lock = Policy::lock($tld, $settings, $op);
        $issue = $item['reason'][$op] ?? 'Missing active extension';
        if ($lock !== '') {
            $proposal['status'] = 'locked';
            $proposal['reason'] = $lock;
        } elseif ($issue !== '' || $context['reason'] !== '' || !Policy::fresh($observed, $now)) {
            $proposal['reason'] = $issue ?: ($context['reason'] ?: 'Stale cost');
            if (!$cost || $issue === 'Missing or invalid reseller price' || !Policy::fresh($observed, $now)) {
                $proposal['status'] = 'failed';
            }
        }
        if ($issue !== '' || !$cost || $context['reason'] !== '' || !Policy::fresh($observed, $now)) {
            return $proposal;
        }
        try {
            $fx = Host::exchange($context, $cost['currency'], $now);
            $proposal['exchange'] = $fx;
            if ($old === null) {
                throw new \InvalidArgumentException('Current price unavailable.');
            }
            $old = D::read($old, 2);
            // Unenrolled rows can show indicative single-year prices without making any extra requests.
            if ($lock !== '') {
                if ($item['min'] === 1) {
                    $proposal['calculation'] = Engine::quote($cost['amount'], $rule, $fx['rate'], $context['tax']);
                    $proposal['new'] = $proposal['calculation']['price'];
                    $proposal['change'] = Engine::change($old, $proposal['new'], $rule['threshold']);
                }

                return $proposal;
            }
            $proposal['terms'] = self::terms($proposal);
            if ($op === 'renew' && (int) $tld['allow_register'] === 1 && max(Policy::periods($tld)) > 1) {
                $proposal['registration_rule'] = Policy::rule($settings, $tld['tld'], 'register');
            }
            $new = '0.00';
            foreach ($proposal['terms'] as $term) {
                $required = Engine::quote($term['cost'], ['step' => '0.01'] + $rule, $fx['rate'], $context['tax']);
                // ClientFence bills registration year one plus the current annual renew field for later years.
                $remainder = D::sub($required['price'], $term['other']);
                if (D::cmp($remainder, '0') > 0) {
                    $unit = D::up($remainder, (string) $term['units'], $rule['step']);
                    if (D::cmp($unit, $new) > 0) {
                        $new = $unit;
                    }
                }
            }
            if (D::cmp($new, '0') <= 0) {
                throw new \DomainException('Other years cover the full price. Verify the first year.');
            }
            $proposal['new'] = $new;
            $proposal['change'] = Engine::change($old, $new, $rule['threshold']);
            $calculation = self::assess($proposal, $new);
            $proposal['calculation'] = $calculation;
            $proposal['reason'] = $calculation['reason'];
            if ($proposal['reason'] === '') {
                if (D::cmp($old, $new) === 0) {
                    $proposal['status'] = 'unchanged';
                } else {
                    $proposal['approvable'] = true;
                    if ($proposal['change']['review']) {
                        $proposal['reason'] = 'Change threshold or zero baseline requires approval';
                    } else {
                        $proposal['status'] = 'pending';
                    }
                }
            }
        } catch (\DomainException $e) {
            $proposal['reason'] = $e->getMessage();
        } catch (\InvalidArgumentException $e) {
            if ($lock === '') {
                $proposal['status'] = 'failed';
                $proposal['reason'] = $e->getMessage();
            }
        }

        return $proposal;
    }

    private static function terms(array $p): array
    {
        $op = $p['operation'];
        $item = $p['item'];
        $currency = $p['cost']['currency'];
        if ($op === 'renew') {
            $check = $p['quotes']['portfolio'] ?? [];
            if (empty($check['done']) || $check['reason'] !== '') {
                throw new \DomainException(($check['reason'] ?? '') ?: 'Outstanding existing-domain verification');
            }
        }
        $check = static function (string $action, int $years) use ($p, $currency): string {
            $q = $p['quotes']["$action:$years"] ?? null;
            if (!$q || $q['years'] !== $years || $q['reason'] !== '' || ($q['cost']['currency'] ?? null) !== $currency
                || D::cmp($q['cost']['amount'], '0') <= 0) {
                throw new \DomainException(($q['reason'] ?? '') ?: 'Missing, zero or inconsistent operation quote');
            }

            return $q['cost']['amount'];
        };
        if ($op === 'transfer') {
            if ($item['min'] !== 1 || D::cmp($check('transfer', 1), $p['cost']['amount']) !== 0) {
                throw new \DomainException('Unverified transfer term or cost');
            }

            return [1 => ['cost' => $p['cost']['amount'], 'units' => 1, 'other' => '0']];
        }
        $years = $op === 'renew' ? Policy::renewalPeriods($p['tld']) : Policy::periods($p['tld']);
        $min = $item['min'];
        if ($years === [] || min($years) < $min || max($years) > $item['max']) {
            throw new \DomainException('Registry and local periods disagree');
        }
        $renew = '0';
        if ($op === 'renew' || max($years) > 1) {
            $renew = $check('renew', 1);
            if ($item['reason']['renew'] !== '' || $item['cost']['renew']['currency'] !== $currency
                || D::cmp($item['cost']['renew']['amount'], D::mul($renew, (string) $min)) !== 0
                || D::cmp($check('renew', $min), $item['cost']['renew']['amount']) !== 0) {
                throw new \DomainException('Unusual annual or minimum-term renewal quote');
            }
        }
        if ($op === 'register') {
            $initial = $check('register', $min);
            if (D::cmp($initial, $p['cost']['amount']) !== 0) {
                throw new \DomainException('Registration quote differs from catalogue');
            }
            $first = Catalogue::firstYear($initial, $renew, $min);
        }
        $terms = [];
        foreach ($years as $year) {
            if (($op === 'renew' || $year > 1) && D::cmp($check('renew', $year), D::mul($renew, (string) $year)) !== 0) {
                throw new \DomainException('Nonlinear renewal quote');
            }
            $cost = $check($op, $year);
            if ($op === 'register' && D::cmp($cost, D::add($first, D::mul($renew, (string) ($year - 1)))) !== 0) {
                throw new \DomainException('Nonlinear or promotional registration term');
            }
            $terms[$year] = [
                'cost' => $cost, 'units' => $op === 'renew' ? $year : 1,
                'other' => $op === 'register' && $year > 1 ? D::mul(D::read($p['tld']['price_renew'], 2), (string) ($year - 1)) : '0',
            ];
        }

        return $terms;
    }

    public static function assess(array $p, string $field): array
    {
        $result = [];
        $problem = '';
        $below = false;
        foreach ($p['terms'] as $years => $term) {
            $sale = D::add(D::mul($field, (string) $term['units']), $term['other']);
            // The increment applies to the saved field. The sum of distinct fields need not be its multiple.
            $rule = ['step' => '0.01'] + $p['rule'];
            $q = Engine::quote($term['cost'], $rule, $p['exchange']['rate'], $p['tax'], bcadd($sale, '0', 2));
            if ($q['reason'] !== '') {
                $problem = $q['reason'] . ' (' . $years . 'y)';
            }
            if (D::cmp($p['tax'], '0') > 0 && $p['rule']['fee_base'] === 'gross') {
                // Tax-exempt customers can produce a higher profit. Both ends must obey the caps.
                $q['exempt'] = Engine::quote($term['cost'], $rule, $p['exchange']['rate'], '0', bcadd($sale, '0', 2));
                if ($q['exempt']['reason'] !== '') {
                    $problem = 'Exempt sale, ' . $q['exempt']['reason'] . ' (' . $years . 'y)';
                }
            }
            $below = $below || $q['below_cost'];
            $result[$years] = $q;
        }
        if (D::cmp(bcmod($field, $p['rule']['step'], 2), '0') !== 0) {
            $problem = 'Outside rounding increment';
        }

        $impact = [];
        if (isset($p['registration_rule'])) {
            $registration = $p;
            unset($registration['registration_rule']);
            $registration['operation'] = 'register';
            $registration['rule'] = $p['registration_rule'];
            $registration['tld']['price_renew'] = $field;
            $registration['cost'] = $p['item']['cost']['register'];
            if ($p['item']['reason']['register'] !== '' || ($registration['cost']['currency'] ?? null) !== $p['cost']['currency']) {
                throw new \DomainException('Cannot verify effect on multi-year registration');
            }
            $registration['terms'] = self::terms($registration);
            unset($registration['terms'][1]);
            // Only the total is changing. A previous registration increment is not a renewal constraint.
            $registration['rule']['step'] = '0.01';
            $impact = self::assess($registration, D::read($p['tld']['price_registration'], 2));
            if ($impact['reason'] !== '') {
                $problem = 'Multi-year registration would breach its limits';
                $below = $below || $impact['below_cost'];
            }
        }

        return ['reason' => $below ? 'Below cost' : $problem, 'below_cost' => $below, 'by_year' => $result, 'registration_impact' => $impact] + reset($result);
    }
}
