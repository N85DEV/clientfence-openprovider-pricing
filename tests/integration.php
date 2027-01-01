<?php

declare(strict_types=1);

/**
 * Destructive ONLY to the temporary lab module and SQL fixtures. Requires a dedicated local database,
 * freshly seeded with upstream structure.sql and content.sql. Never point this at an installed business site.
 */
use ClientFence\Mod\Oppricing\{Catalogue, Dashboard, Decisions, Engine, Host, Policy, Scan, Service, Store};

if (PHP_SAPI !== 'cli' || getenv('OPPRICING_DISPOSABLE') !== 'yes' || !is_file('config.php')
    || is_dir('install') || !is_file('modules/Oppricing/manifest.json')) {
    throw new RuntimeException('Use a fresh disposable ClientFence release, see tests/README.md.');
}
$config = require 'config.php';
if (($config['db']['host'] ?? '') !== 'localhost' || !preg_match('/^oppricing_test_[0-9a-f]{8,16}$/D', $config['db']['name'] ?? '')
    || !in_array($config['url'], ['localhost/', 'localhost'], true)) {
    throw new RuntimeException('Refusing non-lab site.');
}
require __DIR__ . '/fixtures.php';
define('ADMIN_AREA', true);
require 'load.php';
set_exception_handler(static function (Throwable $e): void {
    $safe = $e instanceof ClientFence\InformationException || $e::class === RuntimeException::class;
    echo 'FAIL ' . $e::class . ' ' . basename($e->getFile()) . ':' . $e->getLine() . ' ' . ($safe ? $e->getMessage() : '') . "\n";
    foreach (array_slice($e->getTrace(), 0, 10) as $step) {
        echo 'ERROR ' . basename($step['file'] ?? '') . ':' . ($step['line'] ?? 0) . ' ' . $step['function'] . "\n";
    }
    exit(1);
});
$di = include 'di.php';
$di['translate']();
$db = $di['dbal'];
if ($db->fetchOne('SELECT DATABASE()') !== $config['db']['name']
    || $db->fetchOne('SELECT COUNT(*) FROM admin') || $db->fetchOne('SELECT COUNT(*) FROM client')
    || $db->fetchOne("SELECT COUNT(*) FROM tld_registrar WHERE registrar='Openprovider'")) {
    throw new RuntimeException('Refusing an existing installation.');
}
// Mirror install/install.php after importing the official structure and seed on this empty lab site.
(new ClientFence\UpdateFinalization())->writeCompleteState();
$t = new Checks();
$t->same(false, $di['update_finalization']->isRequired(), 'installer finalization');
$services = $di['mod_service'];
$mail = new class {
    public int $sent = 0;

    public function sendTemplate(array $message): bool
    {
        if (($message['to_staff'] ?? null) !== true || $message['code'] !== 'mod_oppricing_alert'
            || ($message['to_staff_permission'] ?? null) !== ['oppricing', 'view']) {
            throw new RuntimeException('Unexpected email.');
        }
        ++$this->sent;

        return true;
    }
};
$di['mod_service'] = $di->protect(static fn ($name, $sub = '') => strtolower($name) === 'email' ? $mail : $services($name, $sub));
foreach (['manager', 'restricted', 'analyst', 'operator', 'settings_navigator'] as $user) {
    $db->insert('admin', ['name' => $user, 'email' => $user . '@example.invalid', 'status' => 'active',
        'pass' => password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), 'created_at' => date('Y-m-d H:i:s')]);
}
$db->insert('admin_group_member', ['admin_id' => 1, 'admin_group_id' => 1, 'created_at' => date('Y-m-d H:i:s')]);
foreach ([3 => ['view' => true], 4 => ['view' => true, 'sync' => true, 'configure' => true, 'automate' => true], 5 => ['view' => true, 'manage_settings' => true]] as $id => $permissions) {
    $db->insert('admin_group', ['name' => 'Fixture ' . $id,
        'permissions' => Store::encode(['oppricing' => ['access' => true] + $permissions])]);
    $db->insert('admin_group_member', ['admin_id' => $id, 'admin_group_id' => $db->lastInsertId(), 'created_at' => date('Y-m-d H:i:s')]);
}
$admin = $di['db']->load('Admin', 1);
$restricted = $di['db']->load('Admin', 2);
$di['loggedin_admin'] = $admin;
$di['is_admin_logged'] = true;
$di['is_cron'] = true;
$csrf = bin2hex(random_bytes(32));
$di['session']->set('admin', ['id' => 1]);
$di['session']->set('csrf_token', $csrf);
$di['request']->setMethod('POST');
$di['request']->headers->set('X-CSRF-TOKEN', $csrf);
$dispatch = fn ($method, $args = []) => $di['api_dispatcher']->dispatch($admin, $method, $args);
$call = fn ($method, $payload = []) => $dispatch('oppricing_' . $method, ['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);

$ext = $services('extension');
$services('hook')->batchConnect();
$activate = ['type' => 'mod', 'id' => 'oppricing'];
$dispatch('extension_activate', $activate);
$t->same(true, $ext->isExtensionActive('mod', 'oppricing'), 'native activation');
$nativeModule = $di['mod']('oppricing');
$t->same('N85 DEV', $nativeModule->getManifest()['author'], 'native author attribution');
$t->same('https://n85.dev/', $nativeModule->getManifest()['author_url'], 'native author URL');
$t->same(true, $nativeModule->hasSettingsPage(), 'native settings entry');
$t->same(true, isset($ext->getSpecificModulePermissions('oppricing')['manage_settings']), 'native settings permission');
$ext->hasManagePermission('oppricing');
$t->same(true, true, 'super admin reaches native settings');

$t->same(2, (int) $db->fetchOne("SELECT value FROM setting WHERE param='migrations_oppricing'"), 'native migration');
$listeners = static fn () => (int) $db->fetchOne("SELECT COUNT(*) FROM extension_meta WHERE extension='mod_hook' AND rel_id='oppricing' AND meta_value='onAfterAdminCronRun'");
$t->same(1, $listeners(), 'native cron discovery');
$services('hook')->batchConnect('oppricing');
$t->same(1, $listeners(), 'no duplicate listener');
$store = $services('oppricing')->store();
$t->same('review', $call('dashboard')['settings']['mode'], 'default review');
$t->same(true, $services('email')->hasDefaultTemplate('mod_oppricing_alert'), 'native staff email discovery');
[$subject, $content] = $services('email')->renderTemplate('mod_oppricing_alert', []);
$t->same(true, str_contains($subject, 'pricing') && str_contains($content, 'staff Extensions'), 'staff alert renders');
$httpApi = new ClientFence\Mod\Api\Controller\Client();
$httpApi->setDi($di);
$httpApp = new ClientFence\AppClient();
$httpApp->setDi($di);
$di['request']->headers->set('Referer', 'http://localhost/admin/oppricing');
$di['request']->request->replace(['CSRFToken' => $csrf, 'payload' => '{"cost":"10","rules":{"target":"0"}}']);
$apiResponse = $httpApi->post_method($httpApp, 'admin', 'oppricing', 'calculate');
$envelope = json_decode($apiResponse->getContent(), true, 32, JSON_THROW_ON_ERROR);
$t->same(null, $envelope['error'], 'native POST route');
$t->same('10.00', $envelope['result']['price'], 'native response');
$di['request']->request->replace([]);
$t->same('13.50', $call('calculate', ['cost' => '10', 'rules' => ['fee' => '4', 'processing' => '1.50', 'step' => '0.50']])['price'], 'API calculator');
$di['request']->headers->remove('X-CSRF-TOKEN');
$t->rejects(fn () => $call('dashboard'), 'missing csrf', ClientFence\InformationException::class);
$di['request']->headers->set('X-CSRF-TOKEN', $csrf);
$di['request']->setMethod('GET');
$t->rejects(fn () => $call('dashboard'), 'get request', ClientFence\InformationException::class);
$di['request']->setMethod('POST');
$di['session']->set('admin', ['id' => 2]);
$t->rejects(fn () => $di['api_dispatcher']->dispatch($restricted, 'oppricing_dashboard', []), 'restricted role');
$di['session']->set('admin', ['id' => 3]);
$analyst = $di['db']->load('Admin', 3);
$asAnalyst = fn ($action) => $di['api_dispatcher']->dispatch($analyst, 'oppricing_' . $action, []);
$t->same('review', $asAnalyst('dashboard')['settings']['mode'], 'view-only role can read');
foreach (['sync', 'configure', 'approve', 'rollback_preview', 'rollback', 'export'] as $action) {
    $t->rejects(fn () => $asAnalyst($action), 'view-only role denied ' . $action, ClientFence\InformationException::class);
}
$di['session']->set('admin', ['id' => 4]);
$operator = $di['db']->load('Admin', 4);
$t->same(false, $store->host->mayAutomate(4), 'automate without native manage_tlds');
$t->rejects(fn () => $di['api_dispatcher']->dispatch($operator, 'oppricing_sync', ['payload' => '{"revision":1}']),
    'requires native manage_tlds', ClientFence\InformationException::class);
$t->rejects(fn () => $call('dashboard'), 'identity mismatch', ClientFence\InformationException::class);
$di['session']->set('admin', ['id' => 5]);
$settingsNav = $di['db']->load('Admin', 5);
$navDashboard = $di['api_dispatcher']->dispatch($settingsNav, 'oppricing_dashboard', []);
$t->same(false, $navDashboard['permissions']['configure'], 'native settings permission does not confer configure');
$t->rejects(fn () => $di['api_dispatcher']->dispatch($settingsNav, 'oppricing_configure', ['payload' => '{}']), 'native settings navigation cannot write rules', ClientFence\InformationException::class);
$di['session']->set('admin', ['id' => 1]);
$t->same(false, class_exists('ClientFence\Mod\Oppricing\Api\Client'), 'no client API');
$t->same(false, class_exists('ClientFence\Mod\Oppricing\Api\Guest'), 'no guest API');

$db->insert('tld_registrar', ['name' => 'Synthetic', 'registrar' => 'Openprovider', 'test_mode' => 1, 'config' => '{}']);
$registrar = (int) $db->lastInsertId();
$reg = $di['db']->load('TldRegistrar', $registrar);
$testPassword = bin2hex(random_bytes(16));
$db->update('tld_registrar', ['config' => Store::encode(['password' => $testPassword])], ['id' => $registrar]);
$t->rejects(fn () => $store->host->account($registrar, true), 'legacy plaintext configuration denied');
$services('servicedomain')->registrarUpdate($reg, ['config' => ['username' => 'synthetic', 'password' => $testPassword], 'test_mode' => 1]);
$encrypted = (string) $db->fetchOne('SELECT config FROM tld_registrar WHERE id=?', [$registrar]);
$t->same(false, str_contains($encrypted, $testPassword), 'native credential encryption');
$base = $db->fetchOne('SELECT code FROM currency WHERE is_default=1');
$db->insert('tld', ['tld' => '.example', 'tld_registrar_id' => $registrar, 'active' => 1, 'price_registration' => '11.50',
    'price_renew' => '18.00', 'price_transfer' => '10.00', 'min_years' => 1, 'periods' => '1', 'allow_register' => 1,
    'allow_transfer' => 1, 'require_transfer_code' => 1, 'price_locked' => 0]);
$original = $store->host->tld('.example');
$db->insert('service_domain', ['tld_registrar_id' => $registrar, 'sld' => 'synthetic-owned', 'tld' => '.example', 'period' => 1]);
$domainId = (int) $db->lastInsertId();
$rules = ['fee' => '4', 'processing' => '1.50', 'step' => '0.50', 'threshold' => '20'];
$global = ['kind' => 'global', 'account' => $registrar, 'sandbox' => true, 'mode' => 'review', 'rules' => $rules];
$save = fn ($changes) => $call('configure', $changes + ['revision' => $store->state()['revision']]);
$t->rejects(fn () => $save(['sandbox' => false] + $global), 'environment mismatch');
$t->same(true, $save($global), 'select encrypted account');
$t->same(true, $store->host->provider($store->state()) instanceof ClientFence\Mod\Oppricing\Provider, 'credential reuse without network');
$local = ['kind' => 'tld', 'tld' => '.example', 'tld_id' => $original['id'], 'operation' => 'all', 'opt' => Catalogue::OPS, 'rules' => [],
    'excluded' => false, 'locked' => false, 'paused' => false];
$t->rejects(fn () => $save(['tld_id' => 99999] + $local), 'replacement TLD cannot inherit an old selection');
$save(['rules' => ['target' => '12', 'min_profit' => '1']] + $local);
$save(['operation' => 'transfer', 'rules' => ['target' => '7', 'min_profit' => 'none']] + $local);
$t->same('12.0000', Policy::rule($store->state(), '.example', 'renew')['target'], 'TLD inherits common rule');
$t->same('7.0000', Policy::rule($store->state(), '.example', 'transfer')['target'], 'operation overrides common rule');
$t->same('', Policy::rule($store->state(), '.example', 'transfer')['min_profit'], 'disable inherited floor');
$save(['operation' => 'transfer'] + $local);
$save($local);
$rows = [fixtureRow('example', $base), fixtureRow('candidate', $base)];
$provider = fakeProvider(fixtureTransport($rows));
$scan = new Scan($store, $provider);
$view = new Dashboard($store);
$price = fn () => $store->host->tld('.example');
$refresh = fn () => $scan->tick(1, null, $store->state()['revision']);
$find = function ($op) use ($store) {
    return $store->latestOffer((int) $store->last($store->state()['revision'])['id'], '.example', $op);
};
$t->same('ready', $refresh()['status'], 'manual scan');
$t->same($original, $price(), 'dry run preserves TLD');
$t->same(3, $view->view([])['total'], 'three operation rows');
$t->same(1, $call('dashboard', ['status' => 'new'])['total'], 'new review candidate');
$t->same(0, (int) $db->fetchOne("SELECT COUNT(*) FROM tld WHERE tld='.candidate'"), 'no TLD creation');
$t->same('13.50', Store::decode($find('register')['detail'])['new'], 'proposed price');
$t->same(true, str_contains($call('export'), '.example,register'), 'CSV');
$t->same(3, count($call('history', ['tld' => '.example'])), 'proposal audit');
$t->same(false, str_contains(json_encode($call('history', ['tld' => '.example'])), 'synthetic-owned'), 'no renewal names in evidence');
$t->same(1, Store::decode($find('renew')['detail'])['quotes']['portfolio']['checked'], 'existing name verified');
$other = \ClientFence\Doctrine\DriverManagerFactory::getConnection();
$mutex = 'oppricing:' . substr(hash('sha256', $config['db']['name']), 0, 40);
$t->same(1, (int) $other->fetchOne('SELECT GET_LOCK(?,0)', [$mutex]), 'second connection exclusive lock');
$t->rejects(fn () => $refresh(), 'manual vs cron overlap', DomainException::class);
$other->fetchOne('SELECT RELEASE_LOCK(?)', [$mutex]);
$other->close();
require __DIR__ . '/impact.php';
$approve = fn ($row) => $call('approve', ['ids' => [$row['id']]]);
$t->same(1, $approve($find('register')), 'approve');
$after = $price();
$t->same('13.50', $after['price_registration'], 'service applied one registration price');
$t->same('13.50', $cartAmount(), 'existing active cart line recalculated');
$t->same($beforeAgreements, $agreements(), 'registration retained saved quotes and issued invoice');
$t->same('13.50', $view->view(['operation' => 'register'])['rows'][0]['current'], 'live price after approval');
$t->same(array_diff_key($original, array_flip(['updated_at', 'price_registration'])), array_diff_key($after, array_flip(['updated_at', 'price_registration'])), 'preserve sibling fields');
$t->rejects(fn () => $approve($find('register')), 'duplicate approval');
$event = $call('history', ['tld' => '.example'])[0]['id'];
$preview = $call('rollback_preview', ['event' => $event]);
$t->same(true, $preview['risk']['below_cost'], 'rollback detects loss');
$t->rejects(fn () => $call('rollback', $preview), 'unsafe rollback denied');
$refresh();
$t->same('unchanged', $find('register')['status'], 'unchanged after apply');
$t->same('10.00000000', $view->view(['operation' => 'register'])['rows'][0]['previous_cost'], 'previous cost');
$t->same(1, $approve($find('renew')), 'renew approval');
$event = $call('history', ['tld' => '.example'])[0]['id'];
$preview = $call('rollback_preview', ['event' => $event]);
$t->same('', $preview['risk']['reason'], 'safe rollback preview');
$t->rejects(fn () => $call('rollback', ['event' => $event, 'confirmation' => 'bad']), 'preview binding');
$t->same(true, $call('rollback', ['event' => $event, 'confirmation' => $preview['confirmation']])['applied'], 'rollback applied');
$t->same('18.00', $price()['price_renew'], 'rollback restores only old price');
$t->rejects(fn () => $call('rollback_preview', ['event' => $event]), 'rollback replay');

$refresh();
$change = static fn (array $data) => $db->update('tld', $data, ['tld' => '.example']);
$change(['price_transfer' => '19.00']);
$t->rejects(fn () => $approve($find('transfer')), 'manual edit preserved');
$t->same('19.00', $price()['price_transfer'], 'no stale overwrite');
$refresh();
$change(['price_locked' => 1]);
$t->rejects(fn () => $approve($find('transfer')), 'lock rechecked');
$change(['price_locked' => 0]);
$db->update('tld_registrar', ['price_sync' => '{"mode":"apply"}'], ['id' => $registrar]);
$t->rejects(fn () => $approve($find('transfer')), 'native job exclusion');
$db->update('tld_registrar', ['price_sync' => null], ['id' => $registrar]);
$t->rejects(fn () => $save(['mode' => 'automatic'] + $global), 'explicit impact acknowledgement');
$save(['mode' => 'automatic', 'impact' => true] + $global);
$t->same('ready', $refresh()['status'], 'manual refresh even when automatic');
$t->same('18.00', $price()['price_renew'], 'manual run never auto-applies');
// Resume a manual run between its completed catalogue pass and the first operation quote.
$pending = $store->state();
$seed = $store->last($pending['revision']);
$db->insert('oppricing_run', ['revision' => $pending['revision'], 'account' => $registrar, 'scope' => $pending['scope'],
    'sandbox' => 1, 'actor' => 'staff:1', 'status' => 'pricing', 'started' => time(), 'cursor_pos' => 2, 'total' => 2]);
$resumedId = (int) $db->lastInsertId();
$db->executeStatement('INSERT INTO oppricing_catalogue (run_id,tld,observed,item)
    SELECT ?,tld,observed,item FROM oppricing_catalogue WHERE run_id=?', [$resumedId, $seed['id']]);
$db->insert('oppricing_work', ['run_id' => $resumedId, 'tld' => '.example', 'evidence' => '{}']);
$resume = $scan->tick();
$t->same('ready', $resume['status'], 'cron resumes interrupted manual work');
$t->same($resumedId, $resume['run'], 'same run retained');
$t->same('18.00', $price()['price_renew'], 'cron cannot promote resumed manual work to automatic');
$t->same('complete', $scan->tick(1, $resumedId, $pending['revision'])['status'], 'idempotent browser continuation');
$t->same(3, (int) $db->fetchOne('SELECT COUNT(*) FROM oppricing_proposal WHERE run_id=?', [$resumedId]), 'one proposal per operation');
$cronResult = $scan->tick();
$t->same('ready', $cronResult['status'], 'cron');
$t->same(1, (int) $cronResult['counts']['applied'], 'cron counts confirmed writes');
$t->same('not_due', $scan->tick()['status'], 'duplicate cron');
$t->same('16.00', $price()['price_renew'], 'automatic eligible renewal');
$t->same('16.00', $renewalAmount('standard'), 'future invoice renewal uses new price');
$t->same('12.34', $renewalAmount('negotiated'), 'negotiated renewal preserved');
$t->same($beforeAgreements, $agreements(), 'renewal retained contracts, quotes and invoice lines');
$t->same('19.00', $price()['price_transfer'], 'above threshold held');
$t->same('review', $find('transfer')['status'], 'needs threshold approval');
$t->same(1, $approve($find('transfer')), 'manual threshold approval');
$t->same('10.00', $price()['price_transfer'], 'transfer independently applied');
$save($global);
$t->same('not_due', $scan->tick()['status'], 'settings revisions cannot restart a daily run');
$premium = new Scan($store, fakeProvider(fixtureTransport($rows, static function ($response, $params) {
    if ($params['domain.name'] === 'synthetic-owned') {
        $response['is_premium'] = true;
    }

    return $response;
})));
$premium->tick(1, null, $store->state()['revision']);
$t->same('review', $find('renew')['status'], 'premium existing renewal held');
$t->rejects(fn () => $approve($find('renew')), 'premium cannot be approved');
$refresh();
$db->update('service_domain', ['period' => 2], ['id' => $domainId]);
$t->rejects(fn () => $approve($find('renew')), 'existing inventory rechecked');
$db->update('service_domain', ['period' => 1], ['id' => $domainId]);
$refresh();
$offer = $find('renew');
$db->update('oppricing_run', ['started' => time() - 86400], ['id' => $offer['run_id']]);
$t->rejects(fn () => $approve($offer), 'old snapshot denied at write');
// An amount in the registrar currency is divided by units per one store currency unit.
$foreign = $base === 'EUR' ? 'GBP' : 'EUR';
$db->insert('currency', ['code' => $foreign, 'conversion_rate' => '1.250000', 'updated_at' => date('Y-m-d H:i:s')]);
$foreignScan = new Scan($store, fakeProvider(fixtureTransport([fixtureRow('example', $foreign)])));
$quoteFx = fn () => $foreignScan->tick(1, null, $store->state()['revision']);
$t->same('ready', $quoteFx()['status'], 'foreign currency preview');
$fxOffer = $find('register');
$t->same('11.50', Store::decode($fxOffer['detail'])['new'], 'foreign cost at native rate');
$db->update('currency', ['conversion_rate' => '1.240000'], ['code' => $foreign]);
$t->rejects(fn () => $approve($fxOffer), 'exchange rate changed since quote');
$db->update('currency', ['updated_at' => date('Y-m-d H:i:s', time() - Policy::DAY)], ['code' => $foreign]);
$quoteFx();
$t->same('failed', $find('register')['status'], 'stale foreign rate held');
$t->rejects(fn () => $approve($find('register')), 'stale exchange denied');
$refresh();
$changeRate = fn ($code) => $db->executeStatement('UPDATE currency SET is_default=IF(code=?,1,0),conversion_rate=1', [$code]);
$changeRate($foreign);
$t->same(false, $call('dashboard')['eligible'], 'changed base disarms writes');
$t->rejects(fn () => $approve($find('register')), 'changed base denied');
$changeRate($base);
$db->update('currency', ['is_default' => 0], ['code' => $base]);
$t->same(false, $call('dashboard')['eligible'], 'missing currency preserves view but blocks writes');
$t->same(true, count($call('history', ['tld' => '.example'])) > 0, 'history remains readable with broken rates');
$changeRate($base);
$save(['mode' => 'automatic', 'impact' => true] + $global);
$save(['paused' => true] + $local);
$t->same('review', $store->state()['mode'], 'scoping edit disarms automation');
$refresh();
$t->same('locked', $find('transfer')['status'], 'TLD pause');
$beforeFailure = $price();
$outage = new Scan($store, fakeProvider(fn () => [503, '', null]));
$outageResult = $outage->tick(1, null, $store->state()['revision']);
$t->same('failed', $outageResult['status'], 'downtime');
$t->same($beforeFailure, $price(), 'outage preserves retail');
$t->same(true, $mail->sent > 0, 'staff alert to stub');
// Expire only the preceding outage so the next request reaches the 429 fixture.
$db->update('oppricing_run', ['retry_after' => time() - 1], ['id' => $outageResult['run']]);

$maxBackoff = \ClientFence\Mod\Oppricing\RetryLater::MAX_SECONDS;
$backoffStarted = time();
$hostileBackoff = new Scan($store, fakeProvider(fn () => [429, '', PHP_INT_MAX]));
$hostileResult = $hostileBackoff->tick(1, null, $store->state()['revision']);
$t->same('failed', $hostileResult['status'], 'hostile back-off');
$t->same(true, isset($hostileResult['run']), '429 fixture started a new run');
$failed = $store->last($store->state()['revision']);
$storedBackoff = (int) $failed['retry_after'];
$t->same(true, $storedBackoff >= $backoffStarted + $maxBackoff
    && $storedBackoff <= time() + $maxBackoff, 'stored back-off capped');

// Simulate an old installation with an excessive deadline. Its cap is fixed at failure time.
$old = time() - $maxBackoff - 60;
$failedId = ['id' => $failed['id']];
$db->update('oppricing_run', ['started' => $old, 'retry_after' => time() + 2147483647], $failedId);
$t->same('failed', $refresh()['status'], 'recent failure still throttles a long-running scan');
$db->update('oppricing_run', ['finished' => $old], $failedId);
$t->same('ready', $refresh()['status'], 'legacy excessive back-off expired');
$db->update('oppricing_run', ['retry_after' => time() + 90], $failedId);
$t->same('ready', $refresh()['status'], 'expired legacy delay cannot reactivate in its final hour');
$db->update('oppricing_run', ['finished' => null], $failedId);
$t->same('ready', $refresh()['status'], 'missing finish falls back to the original start');

$throttled = new Scan($store, fakeProvider(fn () => [429, '', 90]));
$shortResult = $throttled->tick(1, null, $store->state()['revision']);
$t->same('failed', $shortResult['status'], 'short back-off');
$t->same(true, isset($shortResult['run']), 'short back-off recorded a new run');
$attempts = $db->fetchOne('SELECT COUNT(*) FROM oppricing_run');
$t->same('failed', $refresh()['status'], 'manual request honours cooldown');
$t->same($attempts, $db->fetchOne('SELECT COUNT(*) FROM oppricing_run'), 'no requests while throttled');
$t->same($beforeFailure, $price(), 'throttle preserves retail');
$save($global);
$t->same('failed', $refresh()['status'], 'settings revision preserves cooldown');
$t->same('failed', $scan->tick()['status'], 'cron honours the same cooldown');
$t->same($attempts, $db->fetchOne('SELECT COUNT(*) FROM oppricing_run'), 'settings cannot bypass throttling');
$shortId = ['id' => $shortResult['run']];
$db->update('oppricing_run', ['sandbox' => 0], $shortId);
$t->same('ready', $refresh()['status'], 'other environment is independent');
$db->update('oppricing_run', ['sandbox' => 1, 'account' => $registrar + 1], $shortId);
$t->same('ready', $refresh()['status'], 'other account is independent');
$db->update('oppricing_run', ['account' => $registrar, 'retry_after' => time() - 1], $shortId);
$t->same('ready', $refresh()['status'], 'refresh resumes after expiry');
$t->same($beforeFailure, $price(), 'cooldown recovery preserves retail');
$save(['kind' => 'stop']);
$t->same('off', $scan->tick()['status'], 'Off mode');
$event = new ClientFence\Event(null, 'onAfterAdminCronRun');
$event->setDi($di);
Service::onAfterAdminCronRun($event);
$t->same('off', $store->state()['mode'], 'cron hook');
$app = new ClientFence\AppAdmin();
$app->setUrl('/oppricing');
$app->setDi($di);
$controller = new ClientFence\Mod\Oppricing\Controller\Admin();
$controller->setDi($di);
$controller->register($app);
$html = $controller->get_index($app);
$t->same(true, str_contains(html_entity_decode($html), '/api/admin/oppricing/dashboard'), 'staff API route');
$t->same(true, str_contains($html, 'data-token="' . $csrf . '"'), 'CSRF data');
$t->same(true, str_contains($html, 'id="op-rows"') && str_contains($html, 'function calculator()'), 'native Twig template');
$t->same(false, str_contains($html, 'reseller_price'), 'no HTTP wires embedded');
$visible = $html . Store::encode($call('dashboard')) . Store::encode($call('history', ['tld' => '.example']));
$t->same(false, str_contains($visible, $testPassword), 'no raw credential rendered');
$t->same(false, str_contains($visible, $encrypted), 'no encrypted configuration rendered');
$originalScope = $store->state()['scope'];
$newSecret = bin2hex(random_bytes(16));
$services('servicedomain')->registrarUpdate($reg, ['config' => ['username' => 'synthetic', 'password' => $newSecret], 'test_mode' => 1]);
$t->rejects(fn () => $store->host->guard($store->state()), 'changed registrar configuration invalidates binding');
$t->rejects(fn () => $save(['mode' => 'automatic', 'impact' => true] + $global), 'cannot silently rebind automatic');
$save($global);
$t->same([], $store->state()['tlds'], 'new account identity clears enrolment');
$t->same(false, $originalScope === $store->state()['scope'], 'new history scope');
$t->same([], $call('history', ['tld' => '.example']), 'separate cost history');
$save($local);
$save(['mode' => 'automatic', 'impact' => true] + $global);
$dispatch('extension_deactivate', $activate);
$t->same(0, $listeners(), 'stop scheduled work on deactivation');
$dispatch('extension_activate', $activate);
$t->same(1, $listeners(), 'reactivation restores one hook');
$t->same('review', $store->state()['mode'], 'reactivation requires new consent');
$t->same(0, $store->state()['enabled_by'], 'old authorization cleared');
// Advance the fixture's clock beyond the back-off and schedule windows.
$db->executeStatement("UPDATE oppricing_run SET retry_after=NULL, started=started-86401");
$save(['mode' => 'automatic', 'impact' => true] + $global);
$revoked = $store->state();
unset($revoked['revision']);
$revoked['enabled_by'] = 4;
$db->update('oppricing_state', ['settings' => Store::encode($revoked)], ['id' => 1]);
$change(['price_registration' => '13.00']);
$t->same('failed', $scan->tick()['status'], 'lost rights block unattended apply');
$t->same('13.00', $price()['price_registration'], 'revoked operator cannot write');
$save($global);
$refresh();
$t->same('pending', $find('register')['status'], 'ready for checkout guard test');
require __DIR__ . '/checkout-guard.php';
$t->same(false, $call('dashboard')['eligible'], 'separate checkout enforcement is preview only');
$t->rejects(fn () => $approve($find('register')), 'custom checkout blocks approval');
$t->rejects(fn () => $save(['mode' => 'automatic', 'impact' => true] + $global), 'custom checkout blocks unattended writes');
$change(['price_registration' => $beforeFailure['price_registration'], 'updated_at' => $beforeFailure['updated_at']]);
$save(['kind' => 'stop']);
$module = $ext->getExtensionRepository()->findOneByTypeAndName('mod', 'oppricing');
$version = $module->getVersion();
$module->setVersion('0.0.1');
$di['em']->flush();
$t->same(true, $ext->upgradeModule($module), 'version migration');
$t->same($version, $module->getVersion(), 'current module version');
$t->same(false, $ext->upgradeModule($module), 'idempotent upgrade');
$t->same(1, $listeners(), 'upgrade does not double schedule');
$t->same('off', $store->state()['mode'], 'upgrade preserves settings');
$dir = realpath('modules/Oppricing');
if ($dir !== getcwd() . DIRECTORY_SEPARATOR . 'modules' . DIRECTORY_SEPARATOR . 'Oppricing'
    || $dir === realpath(__DIR__ . '/../modules/Oppricing') || is_link('modules/Oppricing')) {
    throw new RuntimeException('Refusing uninstall outside an isolated site copy.');
}
$dispatch('extension_deactivate', $activate);
$t->same(0, $listeners(), 'deactivation removes listener');
$dispatch('extension_uninstall', $activate);
clearstatcache();
$t->same(false, is_dir($dir), 'native uninstall removes only test copy');
$t->same(0, (int) $db->fetchOne("SELECT COUNT(*) FROM setting WHERE param='migrations_oppricing'"), 'migration checkpoint forgotten');
$t->same('review', $store->state()['mode'], 'reinstall disarmed');
$t->same(0, $store->state()['account'], 'account unbound');
$t->same(true, (int) $db->fetchOne("SELECT COUNT(*) FROM oppricing_audit WHERE action='uninstall'") > 0, 'audit retained');
$t->same($beforeFailure, $price(), 'uninstall preserves TLD');
$t->same($beforeAgreements, $agreements(), 'uninstall retains invoice, quote, cart and order records');
echo "PASS $t->count native ClientFence assertions on " . ClientFence\Version::CLIENTFENCE . "\n";
