<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

use ClientFence\Mod\Servicedomain\PriceSync;
use Doctrine\DBAL\Connection;
use Symfony\Component\Intl\Currencies;

/** The only adapter to ClientFence services and read models. No direct core price writes. */
final class Host
{
    public readonly Connection $db;

    public function __construct(private readonly \Pimple\Container $di)
    {
        $this->db = $di['dbal'];
    }

    public function accounts(): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT id, name, test_mode FROM tld_registrar WHERE registrar = 'Openprovider' ORDER BY name, id"
        );
    }

    public function account(int $id, bool $sandbox, bool $lock = false): array
    {
        $record = $this->db->fetchAssociative(
            "SELECT id, test_mode, config, price_sync FROM tld_registrar WHERE id = ? AND registrar = 'Openprovider'"
            . ($lock ? ' FOR UPDATE' : ''), [$id]
        );
        if (!$record || (string) $record['test_mode'] !== ($sandbox ? '1' : '0') || !$record['config']) {
            throw new \InvalidArgumentException('Select a configured Openprovider account in the matching environment.');
        }
        $saved = json_decode($record['config'], true, 32, JSON_THROW_ON_ERROR);
        if (!is_string($saved['password'] ?? null) || !str_starts_with($saved['password'], \ClientFence\Crypt::CURRENT_FORMAT_PREFIX)) {
            throw new \InvalidArgumentException('Use an encrypted registrar configuration saved by ClientFence.');
        }
        $sync = empty($record['price_sync']) ? [] : json_decode($record['price_sync'], true, 32, JSON_THROW_ON_ERROR);
        $native = PriceSync::settings($this->di, $id);
        if (!is_array($sync) || ($sync['mode'] ?? 'off') !== 'off' || $native['mode'] !== 'off') {
            throw new \InvalidArgumentException('Switch native scheduled price sync off for this registrar first.');
        }

        $base = $this->db->fetchFirstColumn('SELECT code FROM currency WHERE is_default=1' . ($lock ? ' FOR UPDATE' : ''));
        if (count($base) !== 1) {
            throw new \InvalidArgumentException('No unique default currency.');
        }

        return ['binding' => hash('sha256', $record['config']), 'account' => $id, 'sandbox' => $sandbox, 'base' => $base[0]];
    }

    public function guard(array $settings, bool $lock = false): void
    {
        $account = $this->account($settings['account'], $settings['sandbox'], $lock);
        if (($settings['base'] ?? '') !== $account['base'] || !hash_equals($settings['binding'], $account['binding'])) {
            throw new \InvalidArgumentException('The registrar or base currency changed. Review the rules and re-enrol TLDs.');
        }
    }

    public function provider(array $settings): Provider
    {
        $this->guard($settings);
        $registrar = $this->di['db']->load('TldRegistrar', $settings['account']);
        if (!$registrar instanceof \Model_TldRegistrar || $registrar->registrar !== 'Openprovider'
            || (bool) $registrar->test_mode !== $settings['sandbox']
            || !hash_equals($settings['binding'], hash('sha256', (string) $registrar->config))) {
            throw new \InvalidArgumentException('The registrar changed. Verify the account and environment.');
        }
        $config = $this->di['mod_service']('servicedomain')->registrarGetConfiguration($registrar);

        $stored = json_decode($registrar->config, true, 32, JSON_THROW_ON_ERROR);
        if (!is_string($config['password'] ?? null) || hash_equals($stored['password'], $config['password'])) {
            throw new \RuntimeException('The registrar password could not be decrypted.');
        }

        return new Provider($config, $settings['sandbox']);
    }

    public function tld(string $name, bool $lock = false): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT id, tld_registrar_id, tld, active, price_locked, allow_register, allow_transfer,
                    price_registration, price_renew, price_transfer, min_years, periods, require_transfer_code, updated_at
             FROM tld WHERE tld = ?' . ($lock ? ' FOR UPDATE' : ''), [$name]
        );
        if (!$row || $row['tld'] !== $name) {
            throw new \InvalidArgumentException('Missing or changed TLD.');
        }

        return $row;
    }

    public function context(bool $lock = false): array
    {
        $suffix = $lock ? ' FOR UPDATE' : '';
        $currencies = $this->db->fetchAllAssociative(
            'SELECT code, is_default, fraction_digits, conversion_rate, updated_at FROM currency ORDER BY code' . $suffix
        );
        $currency = array_values(array_filter($currencies, static fn ($v) => (int) $v['is_default'] === 1));
        if (count($currency) !== 1) {
            throw new \InvalidArgumentException('No unique default currency.');
        }
        $code = $currency[0]['code'];
        $digits = $currency[0]['fraction_digits'] ?? (Currencies::exists($code) ? Currencies::getFractionDigits($code) : null);
        $tax = $this->db->fetchAllKeyValue("SELECT param, value FROM setting WHERE param IN ('tax_enabled','tax_inclusive')" . $suffix);
        $enabled = ($tax['tax_enabled'] ?? '0') === '1';
        $rates = $enabled ? $this->db->fetchAllAssociative('SELECT country, state, taxrate FROM tax ORDER BY id' . $suffix) : [];
        $reason = match (true) {
            !preg_match('/^[A-Z]{3}$/D', $code) || Decimal::cmp(Decimal::read($currency[0]['conversion_rate']), '1') !== 0 => 'Invalid base currency or rate',
            array_diff(array_values($tax), ['0', '1']) !== [] => 'Unknown tax setting',
            (int) $digits !== 2 => 'Unsupported retail currency precision',
            \ClientFence\Site::active($this->di) => 'Site-specific prices or taxes need separate verification',
            $enabled && ($tax['tax_inclusive'] ?? '0') !== '0' => 'Inclusive catalogue tax needs an installation-specific model',
            $enabled && (count($rates) !== 1 || $rates[0]['country'] || $rates[0]['state']) => 'Variable or unknown tax rules',
            default => '',
        };

        return [
            'currency' => $code, 'rates' => array_column($currencies, null, 'code'),
            'tax' => $enabled && $reason === '' ? Decimal::read($rates[0]['taxrate'], 4) : '0',
            'reason' => $reason,
            'write_warning' => class_exists(\ClientFence\Mod\Servicedomain\OpenproviderRetail::class)
                ? 'Separate checkout price enforcement detected. Preview only until compatibility is verified.' : '',
        ];
    }

    public static function exchange(array $context, string $currency, int $now): array
    {
        if ($currency === $context['currency']) {
            return ['rate' => null, 'observed' => null];
        }
        $fx = $context['rates'][$currency] ?? [];
        $time = strtotime($fx['updated_at'] ?? '') ?: 0;
        $rate = Decimal::read($fx['conversion_rate'] ?? '0');
        if (!Policy::fresh($time, $now) || Decimal::cmp($rate, '0') <= 0) {
            throw new \InvalidArgumentException('Missing, invalid or stale exchange rate.');
        }

        return ['rate' => $rate, 'observed' => $time];
    }

    public function mayAutomate(int $actor): bool
    {
        $admin = $this->di['db']->load('Admin', $actor);
        $staff = $this->di['mod_service']('staff');

        return $admin instanceof \Model_Admin && (int) $admin->id === $actor && $admin->status === 'active'
            && $staff->hasPermission($admin, 'oppricing', 'view')
            && $staff->hasPermission($admin, 'oppricing', 'configure')
            && $staff->hasPermission($admin, 'oppricing', 'automate')
            && $staff->hasPermission($admin, 'servicedomain', 'manage_tlds');
    }

    public function update(array $expected, string $op, string $price): array
    {
        if (!$this->db->isTransactionActive() || $this->db->getNativeConnection() !== $this->di['pdo']) {
            throw new \RuntimeException('A shared ClientFence transaction is required.');
        }
        $service = $this->di['mod_service']('servicedomain');
        $model = $service->tldFindOneById((int) $expected['id']);
        $field = Catalogue::FIELDS[$op];
        if (!$model instanceof \Model_Tld || !$service->tldUpdate($model, [$field => $price])) {
            throw new \RuntimeException('TLD service rejected the update.');
        }
        $after = $this->tld($expected['tld'], true);
        $expected[$field] = $price;
        $expected['updated_at'] = $after['updated_at'];
        if ($expected !== $after) {
            throw new \RuntimeException('TLD read-back mismatch.');
        }

        return $after;
    }

    public function alert(): void
    {
        $this->di['logger']->error('Openprovider pricing requires staff review. Check the module dashboard.');
        $this->di['mod_service']('email')->sendTemplate(['code' => 'mod_oppricing_alert', 'to_staff' => true, 'to_staff_permission' => ['oppricing', 'view']]);
    }
}
