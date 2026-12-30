<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing\Api;

use ClientFence\Mod\Oppricing\{Dashboard, Decisions, Engine, Policy, Scan, Store};

/** Staff session only. The native API dispatcher checks module access and CSRF as well. */
final class Admin extends \ClientFence\Api\AbstractApi
{
    private function staff(string $permission, bool $writes = false): int
    {
        $user = $this->getIdentity();
        $di = $this->getDi();
        $request = $di['request'];
        $csrf = $di['session']->get('csrf_token');
        $supplied = $request->headers->get('X-CSRF-TOKEN');
        if (!$user instanceof \Model_Admin || $user->isCron() || $user->status !== \Model_Admin::STATUS_ACTIVE
            || (int) ($di['session']->get('admin')['id'] ?? 0) !== (int) $user->id
            || !$request->isMethod('POST') || !is_string($csrf) || $csrf === '' || !is_string($supplied)
            || !hash_equals($csrf, $supplied)) {
            throw new \ClientFence\InformationException('A valid staff POST session is required.', null, 403);
        }
        $this->checkPermissions('oppricing', 'view');
        if ($permission !== 'view') {
            $this->checkPermissions('oppricing', $permission);
        }
        if ($writes) {
            $this->checkPermissions('servicedomain', 'manage_tlds');
        }

        return (int) $user->id;
    }

    private function perform(array $data, string $permission, callable $callback, bool $writes = false): mixed
    {
        $id = $this->staff($permission, $writes);
        try {
            $raw = $data['payload'] ?? '{}';
            if (!is_string($raw) || strlen($raw) > 32768 || !json_validate($raw, 16)) {
                throw new \InvalidArgumentException('Invalid pricing request.');
            }
            $input = Store::decode($raw);

            return $callback($this->getService()->store(), $input, $id);
        } catch (\InvalidArgumentException|\DomainException $e) {
            throw new \ClientFence\InformationException($e->getMessage());
        } catch (\Throwable $e) {
            $this->getDi()['logger']->error('Pricing request failed in %s at %s line %s.', $e::class, basename($e->getFile()), $e->getLine());

            throw new \ClientFence\InformationException('The pricing request failed safely. Check the current run and settings.');
        }
    }

    public function dashboard(array $data): array
    {
        return $this->perform($data, 'view', function (Store $store, array $input): array {
            $permissions = [];
            $staff = $this->getDi()['mod_service']('staff');
            foreach (array_keys($this->getService()->getModulePermissions()) as $key) {
                $permissions[$key] = $staff->hasPermission($this->getIdentity(), 'oppricing', $key);
            }

            if (!$staff->hasPermission($this->getIdentity(), 'servicedomain', 'manage_tlds')) {
                foreach (['configure', 'sync', 'automate', 'approve', 'rollback'] as $action) {
                    $permissions[$action] = false;
                }
            }

            return ['permissions' => $permissions] + (new Dashboard($store))->view($input);
        });
    }

    public function calculate(array $data): array
    {
        return $this->perform($data, 'view', static fn (Store $store, array $i) => Engine::quote(
            $i['cost'] ?? null, $i['rules'] ?? [], $i['fx'] ?? null, $i['tax'] ?? '0', null,
            Policy::id($i['domains'] ?? 1), Policy::id($i['operations'] ?? 1)
        ));
    }

    public function configure(array $data): bool
    {
        return $this->perform($data, 'configure', function (Store $store, array $input, int $id): bool {
            $mayAutomate = $this->getDi()['mod_service']('staff')->hasPermission($this->getIdentity(), 'oppricing', 'automate');
            $store->configure($id, $input, $mayAutomate);

            return true;
        }, true);
    }

    public function sync(array $data): array
    {
        return $this->perform($data, 'sync', static fn (Store $store, array $i, int $actor) =>
            (new Scan($store))->tick($actor, isset($i['run']) ? Policy::id($i['run']) : null, Policy::id($i['revision'] ?? null)), true);
    }

    public function approve(array $data): int
    {
        return $this->perform($data, 'approve', static fn (Store $store, array $i, int $actor) =>
            (new Decisions($store))->approve($i['ids'] ?? [], $actor), true);
    }

    public function rollback_preview(array $data): array
    {
        return $this->perform($data, 'rollback', static fn (Store $store, array $i, int $actor) =>
            (new Decisions($store))->rollback(Policy::id($i['event'] ?? 0), $actor), true);
    }

    public function rollback(array $data): array
    {
        return $this->perform($data, 'rollback', static fn (Store $store, array $i, int $actor) =>
            (new Decisions($store))->rollback(Policy::id($i['event'] ?? 0), $actor, (string) ($i['confirmation'] ?? '')), true);
    }

    public function history(array $data): array
    {
        return $this->perform($data, 'view', static fn (Store $store, array $i) =>
            (new Dashboard($store))->history(name: $i['tld'] ?? '', before: Policy::id($i['before'] ?? PHP_INT_MAX)));
    }

    public function export(array $data): string
    {
        return $this->perform($data, 'export', static fn (Store $store, array $i) => (new Dashboard($store))->csv($i));
    }
}
