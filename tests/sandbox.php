<?php

declare(strict_types=1);

use ClientFence\Mod\Oppricing\{Catalogue, Engine, Host, Planner, Policy, Renewals, Store};

/**
 * Invoke from the root of a disposable sandbox ClientFence install with the module files in place.
 * This probe uses a read-only transaction, never calls a writer, and prints counts only.
 */
if (PHP_SAPI !== 'cli' || getenv('OPPRICING_SANDBOX') !== 'yes') {
    exit(2);
}
ob_start();
$stage = 'bootstrap';
try {
    require 'load.php';
    $di = include 'di.php';
    $di['translate']();
    $db = $di['dbal'];
    $db->executeStatement('START TRANSACTION READ ONLY');
    $stage = 'sandbox account';
    $ids = $db->fetchFirstColumn("SELECT id FROM tld_registrar WHERE registrar='Openprovider' AND test_mode=1");
    $id = getenv('OPPRICING_SANDBOX_ID') ?: (count($ids) === 1 ? $ids[0] : 0);
    if (!in_array((int) $id, array_map('intval', $ids), true)) {
        throw new RuntimeException();
    }
    $host = new Host($di);
    $settings = $host->account((int) $id, true) + Policy::initial();
    $settings['scope'] = bin2hex(random_bytes(16));
    $reader = $host->provider($settings);
    $context = $host->context();
    $names = $db->fetchFirstColumn('SELECT tld FROM tld WHERE tld_registrar_id=? AND active=1 ORDER BY tld', [$id]);
    if (!$names || count($names) > 20) {
        throw new RuntimeException();
    }
    $seen = $found = [];
    $total = null;
    $report = ['pages' => 0, 'extensions' => 0, 'assigned' => count($names), 'quotes' => 0, 'matched' => 0,
        'calculated' => 0, 'held' => 0, 'zero_transfers' => 0, 'checkout_guard' => $context['write_warning'] !== ''];
    $stage = 'catalogue';
    for ($offset = 0; $total === null || $offset < $total; $offset += \ClientFence\Mod\Oppricing\Provider::PAGE) {
        $page = $reader->page($offset, $total);
        $total = $page['total'];
        ++$report['pages'];
        foreach ($page['items'] as $name => $item) {
            if (isset($seen[$name])) {
                throw new RuntimeException();
            }
            $seen[$name] = true;
            if (in_array($name, $names, true)) {
                $found[$name] = $item;
            }
        }
    }
    $report['extensions'] = count($seen);
    if (count($seen) !== $total || count($found) !== count($names)) {
        throw new RuntimeException();
    }
    $stage = 'operation quotes';
    foreach ($found as $name => $item) {
        $tld = $host->tld($name);
        $settings['tlds'][$name] = ['id' => (int) $tld['id'], 'opt' => Catalogue::OPS];
        $evidence = [];
        // This test never sends an existing domain name, even to a sandbox.
        $hasNames = $db->fetchOne('SELECT COUNT(*) FROM service_domain WHERE tld IN (?,?)', [$name, substr($name, 1)]);
        if (!$hasNames) {
            Renewals::advance($db, $reader, $tld, $evidence, $settings['scope']);
        }
        $needs = Planner::needs($tld, $item, $settings);
        foreach (Catalogue::OPS as $op) {
            $years = $op === 'transfer' ? 1 : $item['min'];
            $needs["$op:$years"] = [$op, $years];
        }
        foreach ($needs as $key => [$op, $years]) {
            $evidence[$key] = $reader->quote($name, $op, $years);
            ++$report['quotes'];
        }
        foreach (Catalogue::OPS as $op) {
            $years = $op === 'transfer' ? 1 : $item['min'];
            if ($item['cost'][$op] && $item['cost'][$op] === $evidence["$op:$years"]['cost']) {
                ++$report['matched'];
            }
            if ($item['reason'][$op] === 'Free transfer') {
                ++$report['zero_transfers'];
            }
            $plan = Planner::propose($op, $tld, $settings, $context, $item, $evidence, time(), time());
            if (isset($plan['calculation'])) {
                ++$report['calculated'];
            }
            if (!$plan['approvable']) {
                ++$report['held'];
            }
        }
    }
    $db->executeStatement('ROLLBACK');
    ob_end_clean();
    echo json_encode($report, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($report['calculated'] ? 0 : 3);
} catch (Throwable $e) {
    ob_end_clean();
    echo 'Sandbox check stopped during ' . $stage . ' (' . $e::class . ', line ' . $e->getLine() . ')' . PHP_EOL;
    exit(1);
}
