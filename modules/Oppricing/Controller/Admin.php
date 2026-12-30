<?php

declare(strict_types=1);

namespace ClientFence\Mod\Oppricing\Controller;

final class Admin implements \ClientFence\InjectionAwareInterface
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

    public function fetchNavigation(): array
    {
        return ['subpages' => [[
            'location' => 'extensions', 'label' => __trans('Openprovider pricing'), 'index' => 3000,
            'uri' => $this->di['url']->adminLink('oppricing'), 'class' => '',
        ]]];
    }

    public function register(\ClientFence\App &$app): void
    {
        $app->get('/oppricing', 'get_index', [], static::class);
    }

    public function get_index(\ClientFence\App $app): string
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('staff')->checkPermissionsAndThrowException('oppricing', 'view', null, $this->di['loggedin_admin']);

        return $app->render('mod_oppricing_index');
    }
}
