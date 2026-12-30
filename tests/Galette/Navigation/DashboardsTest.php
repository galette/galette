<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Navigation;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * Dashboards tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DashboardsTest extends GaletteTestCase
{
    protected int $seed = 20230324120838;
    protected bool $load_plugins = true;

    /**
     * New releases notices
     */
    private function releases(): \Galette\Navigation\ReleaseNotices
    {
        return new \Galette\Navigation\ReleaseNotices(
            fn(): \Galette\Util\Release => $this->container->get(\Galette\Util\Release::class)
        );
    }

    /**
     * Dashboards built from the services tests replace with mocks
     *
     * @phpstan-impure
     */
    private function dashboards(): \Galette\Navigation\Dashboards
    {
        return new \Galette\Navigation\Dashboards(
            zdb: $this->zdb,
            login: $this->login,
            plugins: $this->plugins,
            access: $this->container->get(\Galette\Access\AccessControl::class),
            releases: $this->releases(),
            preferences: $this->preferences
        );
    }

    /**
     * Test getDashboards
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetDashboards(): void
    {
        $db = new \Galette\Core\Db();

        $dashboards = $this->dashboards()->getEntries();
        $mydashboards = $this->dashboards()->getMyEntries();
        $this->assertCount(0, $dashboards);
        $this->assertCount(0, $mydashboards);

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(true);
        $this->login->method('isSuperAdmin')->willReturn(true);

        $dashboards = $this->dashboards()->getEntries();
        $mydashboards = $this->dashboards()->getMyEntries();
        $this->assertSame(
            [
                'members',
                'groups',
                'mailings',
                'contributions',
                'contributions',
                'reminders',
                'documentsPublicList',
                'preferences',
                'plugins'
            ],
            array_map(fn(\Galette\Navigation\MenuEntry $entry): ?string => $entry->route?->name, $dashboards)
        );
        $this->assertSame(['type' => 'transactions'], $dashboards[4]->route?->args);
        $this->assertSame('icons/settings.svg', $dashboards[7]->image);
        $this->assertNull($dashboards[8]->badge);
        $this->assertCount(0, $mydashboards);

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(true);
        $this->login->method('isSuperAdmin')->willReturn(false);

        $dashboards = $this->dashboards()->getEntries();
        $mydashboards = $this->dashboards()->getMyEntries();
        $this->assertCount(8, $dashboards);
        $this->assertSame(['My information', 'My contributions', 'My transactions'], array_column($mydashboards, 'label'));

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(false);
        $this->login->method('isSuperAdmin')->willReturn(false);

        $dashboards = $this->dashboards()->getEntries();
        $mydashboards = $this->dashboards()->getMyEntries();
        $this->assertCount(6, $dashboards);
        $this->assertCount(3, $mydashboards);

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(false);
        $this->login->method('isAdmin')->willReturn(false);
        $this->login->method('isSuperAdmin')->willReturn(false);

        $dashboards = $this->dashboards()->getEntries();
        $mydashboards = $this->dashboards()->getMyEntries();
        $this->assertCount(0, $dashboards);
        $this->assertCount(3, $mydashboards);
    }

    /**
     * Test getDashboards for groups managers
     *
     * Contributions and transactions entries depend on dedicated preferences.
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetGroupManagerDashboards(): void
    {
        $db = new \Galette\Core\Db();

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin', 'isGroupManager', 'getManagedGroups'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(false);
        $this->login->method('isAdmin')->willReturn(false);
        $this->login->method('isSuperAdmin')->willReturn(false);
        $this->login->method('isGroupManager')->willReturn(true);
        $this->login->method('getManagedGroups')->willReturn([1]);

        //groups managers cannot see contributions nor transactions
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        $dashboards = $this->dashboards()->getEntries();
        $this->assertSame(
            ['Members', 'Groups'],
            array_column($dashboards, 'label')
        );
        $this->assertCount(3, $this->dashboards()->getMyEntries());

        //groups managers can see contributions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        $dashboards = $this->dashboards()->getEntries();
        $this->assertSame(
            ['Members', 'Groups', 'Contributions'],
            array_column($dashboards, 'label')
        );

        //groups managers can see transactions
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        $dashboards = $this->dashboards()->getEntries();
        $this->assertSame(
            ['Members', 'Groups', 'Transactions'],
            array_column($dashboards, 'label')
        );

        //groups managers can see both contributions and transactions
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:read', 'transaction:attach']);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        $dashboards = $this->dashboards()->getEntries();
        $this->assertSame(
            ['Members', 'Groups', 'Contributions', 'Transactions'],
            array_column($dashboards, 'label')
        );

        //mailings and reminders are never proposed to groups managers
        $this->assertNotContains('Mailings', array_column($dashboards, 'label'));
        $this->assertNotContains('Reminders', array_column($dashboards, 'label'));

        //staff members get all entries, whatever groups managers preferences are
        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin', 'isGroupManager'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(false);
        $this->login->method('isSuperAdmin')->willReturn(false);
        $this->login->method('isGroupManager')->willReturn(true);

        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'contribution:read');
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'transaction:read');

        $dashboards = $this->dashboards()->getEntries();
        $this->assertSame(
            ['Members', 'Groups', 'Mailings', 'Contributions', 'Transactions', 'Reminders'],
            array_column($dashboards, 'label')
        );
    }

    /**
     * Test images of plugins entries: files of their webroot, a default drawing as a fallback
     */
    public function testPluginImages(): void
    {
        $plugin = new class extends \Galette\Core\GalettePlugin implements \Galette\Core\Plugins\DashboardProviderInterface {
            /**
             * @return array<int, array<string, mixed>>
             */
            public function getDashboards(): array
            {
                $entry = ['label' => 'Test', 'route' => ['name' => 'plugins'], 'icon' => 'star'];
                return [
                    $entry + ['image' => basename(__FILE__)],
                    $entry + ['image' => 'missing.svg'],
                    $entry
                ];
            }

            /**
             * @return array<int, array<string, mixed>>
             */
            public function getMyDashboards(): array
            {
                return array_slice($this->getDashboards(), 0, 1);
            }
        };
        $this->plugins = $this->createStub(\Galette\Core\Plugins::class);
        $this->plugins->method('getProviders')->willReturn(['plugin-test' => $plugin]);
        $this->plugins->method('getWebrootPath')->willReturn(__DIR__);

        $image = new \Galette\Navigation\RouteTarget('plugin_res', ['plugin' => 'plugin-test', 'path' => basename(__FILE__)]);
        $entries = $this->dashboards()->getEntries();
        $this->assertEquals([$image, 'icons/slice.svg', 'icons/slice.svg'], array_column($entries, 'image'));
        $this->assertEquals([$image], array_column($this->dashboards()->getMyEntries(), 'image'));
    }
}
