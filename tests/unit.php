<?php

declare(strict_types=1);

use ClientFence\Mod\Oppricing\{Catalogue, Decimal, Engine, Host, Planner, Policy, Provider, RetryLater};

require __DIR__ . '/fixtures.php';
foreach (['Decimal', 'Engine', 'Policy', 'Catalogue', 'RetryLater', 'Provider', 'Renewals', 'Host', 'Planner'] as $class) {
    require __DIR__ . '/../modules/Oppricing/' . $class . '.php';
}
set_error_handler(static function ($severity, $message) {
    throw new ErrorException($message, 0, $severity);
});
$t = new Checks();
$rules = ['fee' => '4', 'processing' => '1.50', 'target' => '10', 'step' => '0.50'];
$q = Engine::quote('10.00', $rules);
foreach (['price' => '13.50', 'raw' => '13.372093023255', 'payment' => '0.54', 'profit' => '1.46', 'margin' => '10.81'] as $key => $value) {
    $t->same($value, $q[$key], $key);
}
bcscale(3);
$t->same($q, Engine::quote('10.00', $rules), 'independent of host scale');
$t->same('0.65', Engine::quote('10', $rules, null, '20')['payment'], 'gross payment fee');
$t->same('1.35', Engine::quote('10', $rules, null, '20')['profit'], 'VAT excluded');
$t->same($q['profit'], Engine::quote('10', $rules + ['fee_base' => 'net'], null, '20')['profit'], 'net fee base');
$t->same('10.200000000000', Engine::quote('12.50', ['buffer' => '2'], '1.25')['converted'], 'FX division and buffer');
$t->same('10.000000000000', Engine::quote('10', ['buffer' => '5'])['converted'], 'no same currency buffer');
$t->same('15.00', Engine::quote('10', $rules + ['min_profit' => '2.50'])['price'], 'absolute floor');
$t->same('15.50', Engine::quote('10', $rules + ['min_margin' => '20'])['price'], 'margin floor');
$t->same('Margin cap exceeded', Engine::quote('10', $rules + ['max_margin' => '10.81'])['reason'], 'cap before display rounding');
$t->same('Profit cap exceeded', Engine::quote('10', $rules + ['max_profit' => '1.45'])['reason'], 'cap after rounding');
$t->same('', Engine::quote('10', $rules + ['max_profit' => '1.46'])['reason'], 'exact cap');
$t->same('11.00', Engine::quote('10', ['method' => 'markup', 'target' => '10'])['price'], 'markup');
$t->same('1.00', Engine::quote('0.99', ['fee' => '0.5', 'target' => '0'])['price'], 'half-cent round');
$t->same('0.01', Engine::quote('0.99', ['fee' => '0.5', 'target' => '0'])['payment'], 'half up fee');
$t->same('0.02', Engine::quote('0.01', ['fee' => '1', 'target' => '0', 'fee_round' => 'up'])['price'], 'ceiling fee');
$t->same('Below profit floor', Engine::quote('10', $rules, null, '0', '12')['reason'], 'positive but below target');
$t->same('Below cost', Engine::quote('10', $rules, null, '0', '10')['reason'], 'below-cost reversal');
foreach (['domain' => '3.00', 'operation' => '4.50', 'transaction' => '1.50'] as $basis => $fixed) {
    $batch = Engine::quote('20', ['basis' => $basis, 'processing' => '1.50', 'payment' => '0.30'], null, '0', null, 2, 3);
    $t->same($fixed, $batch['processing'], $basis);
    $t->same('0.30', $batch['payment'], 'one payment fee');
}
foreach ([null, [], false, '', -1, 0, '0', '-0.1', '1e2', '1,20', '1.000000009', 1.2, 'NaN', '0x20', "9\n"] as $bad) {
    $t->rejects(fn () => Engine::quote($bad), 'invalid amount', InvalidArgumentException::class);
}
foreach ([['fee' => '90'], ['target' => '100'], ['target' => '-1'], ['step' => '0'], ['payment' => '-2'],
    ['min_profit' => '4', 'max_profit' => '3'], ['min_margin' => '10', 'max_margin' => '5'],
    ['buffer' => '-1'], ['processing' => '0.001'], ['basis' => 'twice'], ['fee' => '60', 'min_margin' => '40']] as $bad) {
    $t->rejects(fn () => Engine::quote('10', $bad), 'bad rule', InvalidArgumentException::class);
}
$t->rejects(fn () => Engine::quote('10', ['fee' => '80'], null, '20'), 'gross rate over 100%');
$t->rejects(fn () => Engine::quote('10', [], '0'), 'invalid FX');
$t->same(false, Engine::change('10', '11', '10')['review'], 'threshold equal');
$t->same(true, Engine::change('10', '8.99', '10')['review'], 'decrease threshold');
$t->same(true, Engine::change('0', '11', '99')['review'], 'zero baseline');

// Independent cents oracle checks every rounded fee and exact minimum margin, including penny values.
foreach ([1, 2, 9, 25, 39, 49, 87, 99, 100, 101, 342, 999, 1000, 10001] as $cost) {
    foreach ([1, 4, 7, 11, 19] as $fee) {
        foreach ([0, 7, 10, 25] as $target) {
            $sale = intdiv($cost * 100 + 99 - $fee - $target, 100 - $fee - $target);
            while (($sale - $cost - intdiv($sale * $fee + 50, 100)) * 100 < $target * $sale) {
                ++$sale;
            }
            $q = Engine::quote(bcdiv((string) $cost, '100', 2), ['fee' => (string) $fee, 'target' => (string) $target]);
            $t->same(bcdiv((string) $sale, '100', 2), $q['price'], "fee oracle $cost/$fee/$target");
        }
    }
}

$t->same(90, RetryLater::delay('90'), 'short numeric retry preserved');
$shortDate = RetryLater::delay(gmdate('D, d M Y H:i:s \G\M\T', time() + 90));
$t->same(true, $shortDate >= 89 && $shortDate <= 90, 'short date retry preserved');
$t->same(RetryLater::MAX_SECONDS, RetryLater::delay((string) PHP_INT_MAX), 'numeric retry capped');
$t->same(RetryLater::MAX_SECONDS,
    RetryLater::delay(gmdate('D, d M Y H:i:s \G\M\T', time() + RetryLater::MAX_SECONDS + 86400)), 'date retry capped');
$t->same(60, RetryLater::delay('not an HTTP date'), 'malformed retry fallback preserved');
$started = time();
$bounded = new RetryLater(PHP_INT_MAX);
$t->same(true, $bounded->until >= $started + RetryLater::MAX_SECONDS
    && $bounded->until <= time() + RetryLater::MAX_SECONDS, 'persistent retry capped');

$wire = fakeProvider(fixtureTransport([fixtureRow()]));
$item = $wire->page(0)['items']['.example'];
$t->same(['10.00000000', '12.00000000', '7.00000000'], array_column($item['cost'], 'amount'), 'reseller operations');
$t->same('10.00000000', $wire->quote('.example', 'register', 1)['cost']['amount'], 'create mapping');
$t->rejects(fn () => $wire->quote('.example', 'delete', 1), 'transaction rejected');
$t->rejects(fn () => $wire->quote("x&operation=delete", 'renew', 1), 'extension rejected');
$t->rejects(fn () => $wire->page(0, 12), 'catalogue changed');
$t->rejects(fn () => fakeProvider(fixtureTransport([fixtureRow(), fixtureRow()]))->page(0), 'duplicate names');
$rows = [];
foreach (range(1, 201) as $n) {
    $rows[] = fixtureRow('t' . $n);
}
$many = fakeProvider(fixtureTransport($rows));
$t->same(200, count($many->page(0)['items']), 'first page');
$t->same(1, count($many->page(200, 201)['items']), 'last page');
foreach ([401, 403, 429, 503, 0, 196] as $failure) {
    $calls = $logins = 0;
    $retry = fakeProvider(static function ($url, $params, $bearer) use (&$calls, &$logins, $failure) {
        if ($bearer === null) {
            ++$logins;
            return response(['token' => 'test']);
        }
        if (++$calls === 1) {
            return $failure === 196 ? [200, '{"code":196}', null] : [$failure, '', null];
        }
        return [200, '{"code":0,"data":{"price":{"reseller":{"currency":"GBP","price":12.34000001}},"is_promotion":false,"is_premium":false}}', null];
    });
    $t->same('12.34000001', $retry->quote('.example', 'renew', 1)['cost']['amount'], 'lexical decimal retry');
    $t->same(in_array($failure, [401, 403, 196], true) ? 2 : 1, $logins, 'auth refresh count');
}
foreach ([[503, '', null], [429, '', 120], [200, 'broken', null], [200, '{"code":0,"data":{}}', null], [302, '', null]] as $error) {
    $t->rejects(fn () => fakeProvider(fn () => $error)->page(0), 'unsafe response', RuntimeException::class);
}
foreach (['is_premium', 'is_promotion'] as $flag) {
    $provider = fakeProvider(fixtureTransport([fixtureRow()], fn ($data) => [$flag => true] + $data));
    $t->same(true, $provider->quote('.example', 'register', 1)['reason'] !== '', 'premium or promo');
}
$row = fixtureRow();
$row['prices']['transfer_price']['reseller']['price'] = 0;
$row['prices']['renew_price']['reseller']['price'] = 'x';
unset($row['prices']['create_price']['reseller']);
$t->same(['Missing or invalid reseller price', 'Missing or invalid reseller price', 'Free transfer'], array_values(Catalogue::item($row)['reason']), 'never fall back to product');
$now = 1900000000;
$host = ['currency' => 'GBP', 'tax' => '0', 'rates' => [], 'reason' => ''];
$tld = ['id' => 1, 'tld' => '.example', 'active' => 1, 'price_locked' => 0, 'tld_registrar_id' => 8,
    'price_registration' => '12.00', 'price_renew' => '14.00', 'price_transfer' => '8.00',
    'min_years' => 1, 'periods' => '1', 'allow_register' => 1, 'allow_transfer' => 1];
$s = ['account' => 8, 'rules' => $rules, 'tlds' => ['.example' => ['id' => 1, 'opt' => Catalogue::OPS]]] + Policy::initial();
$plan = static function ($tld, $s, $host, $time, int $min = 1, ?Closure $custom = null) use ($now): array {
    $wire = fakeProvider(fixtureTransport([fixtureRow('example', 'GBP', $min)], $custom));
    $item = $wire->page(0)['items']['.example'];
    $quotes = [];
    foreach (Planner::needs($tld, $item, $s) as $id => [$op, $years]) {
        $quotes[$id] = $wire->quote('.example', $op, $years);
    }

    return Planner::propose('register', $tld, $s, $host, $item, $quotes, $time, $now);
};
$t->same('pending', $plan($tld, $s, $host, $now)['status'], 'eligible registration');
$t->same('unchanged', $plan(['price_registration' => '13.50'] + $tld, $s, $host, $now)['status'], 'unchanged');
$t->same('failed', $plan($tld, $s, $host, $now - 86400)['status'], 'stale');
$t->same('failed', $plan($tld, $s, $host, $now + 1)['status'], 'future');
$t->same('failed', $plan($tld, $s, ['currency' => 'EUR'] + $host, $now)['status'], 'missing FX');
$t->same('review', $plan($tld, $s, ['reason' => 'Variable VAT'] + $host, $now)['status'], 'tax ambiguity');
$t->same('locked', $plan(['price_locked' => 1] + $tld, $s, $host, $now)['status'], 'native lock');
foreach (['excluded', 'paused', 'locked'] as $flag) {
    $local = $s;
    $local['tlds']['.example'][$flag] = true;
    $t->same('locked', $plan($tld, $local, $host, $now)['status'], $flag);
}
$multi = ['min_years' => 2, 'periods' => '2,3', 'price_renew' => '15.00'] + $tld;
$proposal = $plan($multi, $s, $host, $now, 2);
$t->same('10.00000000', Catalogue::firstYear('22', '12', 2), 'first year cost');
$t->same('12.50', $proposal['new'], 'two-year residual');
$t->same('1.50', $proposal['calculation']['processing'], 'one term processing fee');
$t->same('27.50', $proposal['calculation']['price'], 'two-year sale');
$t->same('review', $plan($multi, $s, $host, $now, 2, static function ($q, $params) {
    if ($params['operation'] === 'renew') {
        $q['price']['reseller']['price'] = 12;
    }
    return $q;
})['status'], 'ambiguous renewal');
$t->same('review', $plan($tld, $s, $host, $now, 1, fn ($q) => ['is_promotion' => true] + $q)['status'], 'promotion hold');
$t->same('review', $plan($tld, $s, $host, $now, 1, fn ($q) => ['is_premium' => true] + $q)['status'], 'premium hold');
$t->rejects(fn () => $wire->quote('.example', 'transfer', 1, 'existing'), 'never quote existing label for transfer');
$t->rejects(fn () => $wire->quote('.example', 'renew', 1, "not/a-label"), 'invalid existing label');
$cap = $s;
$cap['rules']['max_profit'] = '1.40';
$t->same('review', $plan($tld, $cap, ['tax' => '20'] + $host, $now)['status'], 'tax-exempt profit cap');
$t->rejects(fn () => Host::exchange(['rates' => ['EUR' => ['conversion_rate' => '1.1', 'updated_at' => '2000-01-01']]] + $host, 'EUR', $now), 'stale rate');
$two = ['price_registration' => '0.01', 'periods' => '1,2'] + $tld;
$evidence = ['portfolio' => ['done' => true, 'reason' => '']];
foreach (Planner::needs($two, $item, $s) as $id => [$op, $years]) {
    $evidence[$id] = $wire->quote('.example', $op, $years);
}
$risk = Planner::propose('renew', $two, $s, $host, $item, $evidence, $now, $now);
$t->same('review', $risk['status'], 'renewal impact on registration');
$t->same(true, $risk['calculation']['below_cost'], 'below-cost dependent registration');
$t->same('pending', Planner::propose('renew', ['price_registration' => '14.00'] + $two, $s, $host, $item, $evidence, $now, $now)['status'], 'safe dependent terms');
$t->same('locked', $plan(['id' => 2] + $tld, $s, $host, $now)['status'], 'recreated TLD not enrolled');
$decade = ['periods' => '10', 'allow_register' => 0] + $tld;
$terms = ['portfolio' => ['done' => true, 'reason' => '']];
foreach (Planner::needs($decade, $item, $s) as $id => [$op, $years]) {
    $terms[$id] = $wire->quote('.example', $op, $years);
}
$t->same([10], Policy::periods($decade), 'ten-year registration');
$t->same([9], Policy::renewalPeriods($decade), 'ClientFence renewal term cap');
$limited = Planner::propose('renew', $decade, $s, $host, $item, $terms, $now, $now);
$t->same([9], array_keys($limited['terms']), 'actual renewal period priced');
$t->same('108.00000000', $limited['terms'][9]['cost'], 'nine-year renewal quote');
echo "PASS $t->count calculation, policy and wire assertions\n";
