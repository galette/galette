<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api;

use Galette\Core\Routing\RouteLoader;
use Galette\Tests\GaletteApiTestCase;

/**
 * Plugins endpoints tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Plugins extends GaletteApiTestCase
{
    protected int $seed = 20261228150000;
    protected bool $load_plugins = true;

    /**
     * Plugins that have endpoints are listed, and only them
     */
    public function testList(): void
    {
        $this->buildApi();
        $this->assertGreaterThan(1, count($this->plugins->getActiveModules()));

        $token = $this->createToken((int)$this->getMemberOne()->id);
        $response = $this->apiRequest('/plugins', $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(
            ['data' => [['id' => 'plugin1', 'name' => 'Galette Test1 Plugin', 'version' => '1.0', 'api' => 2]]],
            $this->decode($response)
        );

        $this->assertProblem($this->apiRequest('/plugins'), 401);
    }

    /**
     * Plugin actions are served under the plugin route, to the token owner
     */
    public function testPluginRoute(): void
    {
        $this->buildApi();

        $route = $this->api->getRouteCollector()->getNamedRoute('api.plugin1.things');
        $this->assertSame('/api/v1/plugins/plugin1/things', $route->getPattern());
        $this->assertSame([\GaletteTest1Plugin\Api\Actions\ListThings::class, '__invoke'], $route->getCallable());
        //plugins get their information in the API as well
        $this->assertSame(
            'plugin-test1',
            $this->api_container->get('Plugin Galette Test1 Plugin')['module_id']
        );

        $member = $this->getMemberOne();
        $response = $this->apiRequest('/plugins/plugin1/things', $this->createToken((int)$member->id));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['data' => [['id' => 1]]], $this->decode($response));

        $staff = $this->getStaffMember($this->getMemberTwo());
        $response = $this->apiRequest('/plugins/plugin1/things', $this->createToken((int)$staff->id));
        $this->assertSame(['data' => [['id' => 1], ['id' => 2]]], $this->decode($response));

        $this->assertProblem($this->apiRequest('/plugins/plugin1/things'), 401);
        $this->assertProblem($this->apiRequest('/plugins/plugin1/things', 'gal_unknown'), 401);
        //web routes of the plugin are not API ones, nor are other plugins there
        $this->assertProblem($this->apiRequest('/plugins/plugin1/public/page'), 404);
        $this->assertProblem($this->apiRequest('/plugins/plugin2/things'), 404);
    }

    /**
     * Fallback routes of a plugin do not take requests of its other ones, and need a token too
     */
    public function testFallbackRoute(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $response = $this->apiRequest('/plugins/plugin1/whatever', $token);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['data' => ['name' => 'whatever']], $this->decode($response));

        $response = $this->apiRequest('/plugins/plugin1/things', $token);
        $this->assertSame(['data' => [['id' => 1]]], $this->decode($response));

        $this->assertProblem($this->apiRequest('/plugins/plugin1/whatever'), 401);
    }

    /**
     * Plugins endpoints do not answer while the API is disabled
     */
    public function testApiDisabled(): void
    {
        $this->buildApi(setting: false);
        $token = $this->createToken((int)$this->getMemberOne()->id);
        $this->assertProblem($this->apiRequest('/plugins', $token), 403);
        $this->assertProblem($this->apiRequest('/plugins/plugin1/things', $token), 403);
    }

    /**
     * A disabled plugin has no endpoint, and is not listed
     */
    public function testDisabledPlugin(): void
    {
        $this->plugins->deactivateModule('plugin-test1');
        try {
            $this->buildApi();
            $token = $this->createToken((int)$this->getMemberOne()->id);

            $this->assertSame(['data' => []], $this->decode($this->apiRequest('/plugins', $token)));
            $this->assertProblem($this->apiRequest('/plugins/plugin1/things', $token), 404);
        } finally {
            $this->plugins->activateModule('plugin-test1');
        }
    }

    /**
     * Plugin routes are named after the plugin
     */
    public function testUnprefixedName(): void
    {
        $root = GALETTE_TESTS_PATH . '/fixtures/routes/pluginapi-unprefixed';
        require_once $root . '/lib/GaletteTestsUnprefixedApi/Api/Actions/Unprefixed.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Route "api.members" declared for GaletteTestsUnprefixedApi\Api\Actions\Unprefixed::__invoke() must have a name that starts with "api.unprefixed."');
        (new RouteLoader())->collectPluginApi($root, 'unprefixed');
    }

    /**
     * Plugin routes all need a token
     */
    public function testPublicRoute(): void
    {
        $root = GALETTE_TESTS_PATH . '/fixtures/routes/pluginapi-public';
        require_once $root . '/lib/GaletteTestsPublicApi/Api/Actions/Open.php';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Route "api.publicapi.open" declared for GaletteTestsPublicApi\Api\Actions\Open::__invoke() must require authentication');
        (new RouteLoader())->collectPluginApi($root, 'publicapi');
    }
}
