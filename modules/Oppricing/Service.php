<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing;

final class Service implements \ClientFence\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        $permissions = [];
        foreach ([
            'view' => 'View wholesale costs, margins, history and calculator',
            'configure' => 'Configure rules, scope and operating mode',
            'manage_settings' => 'Open the native pricing Settings page (requires separate configure permission to edit rules)',
            'sync' => 'Request a read-only registrar price refresh',
            'approve' => 'Approve eligible price changes including threshold exceptions',
            'automate' => 'Authorise unattended catalogue writes',
            'rollback' => 'Preview and perform a safe rollback',
            'export' => 'Export private pricing data as CSV',
        ] as $key => $description) {
            $permissions[$key] = ['type' => 'bool', 'display_name' => __trans($description), 'description' => __trans($description)];
        }

        return $permissions;
    }

    public function store(): Store
    {
        return new Store(new Host($this->di));
    }

    public function install(): void
    {
        if (PHP_INT_SIZE < 8) {
            throw new \ClientFence\InformationException('Openprovider pricing needs 64-bit PHP.');
        }
        // ClientFence calls install again on reactivation, before any new migration steps.
        $store = $this->store();
        if ($store->db->fetchOne("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='oppricing_state'")
            && $store->db->fetchOne('SELECT 1 FROM oppricing_state WHERE id=1')) {
            $store->exclusive(static function () use ($store): void {
                $store->db->transactional(static function () use ($store): void {
                    $state = $store->state(true);
                    $revision = $state['revision'];
                    unset($state['revision']);
                    if ($state['mode'] === 'automatic') {
                        $state['mode'] = 'review';
                        $state['enabled_by'] = 0;
                    }
                    $store->db->update('oppricing_state', [
                        'settings' => Store::encode($state), 'revision' => $revision + 1,
                    ], ['id' => 1]);
                    $store->audit('activate', 'extension-manager', ['revision' => $revision + 1, 'mode' => $state['mode']]);
                });
            });
        }
    }

    public function upgrade(string $from): void
    {
        $this->install();
    }

    public function uninstall(): void
    {
        // Retain audit evidence. A reinstall always starts unbound in Review.
        $store = $this->store();
        $store->exclusive(static function () use ($store): void {
            $store->db->transactional(static function () use ($store): void {
                $state = $store->state(true);
                $store->db->update('oppricing_state', [
                    'settings' => Store::encode(Policy::initial()), 'revision' => $state['revision'] + 1,
                ], ['id' => 1]);
                $store->audit('uninstall', 'extension-manager', ['revision' => $state['revision']]);
            });
        });
    }

    public static function onAfterAdminCronRun(\ClientFence\Event $event): void
    {
        $di = $event->getDi();
        try {
            $store = new Store(new Host($di));
            (new Scan($store))->tick();
        } catch (\DomainException) {
            // Another worker has the exclusive session lock. A later cron tick resumes its work.
            return;
        } catch (\Throwable) {
            $di['logger']->error('Openprovider pricing cron failed. Review the pricing dashboard.');
        }
    }
}
