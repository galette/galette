<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Navigation;

use Galette\Core\GalettePlugin;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Navigation\MainMenu;
use Galette\Navigation\Menu;
use Galette\Navigation\MenuEntry;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * Main menu tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MainMenuTest extends GaletteTestCase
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
     * Public menu built from the services tests replace with mocks
     *
     * @phpstan-impure
     */
    private function publicMenu(): \Galette\Navigation\PublicMenu
    {
        return new \Galette\Navigation\PublicMenu(
            login: $this->login,
            preferences: $this->preferences,
            plugins: $this->plugins,
            zdb: $this->zdb
        );
    }

    /**
     * Main menu built from the services tests replace with mocks
     *
     * @phpstan-impure
     */
    private function mainMenu(): \Galette\Navigation\MainMenu
    {
        return new \Galette\Navigation\MainMenu(
            invitations: new \Galette\Core\ParentInvitations($this->zdb),
            login: $this->login,
            preferences: $this->preferences,
            plugins: $this->plugins,
            access: $this->container->get(\Galette\Access\AccessControl::class),
            releases: $this->releases(),
            publicMenu: $this->publicMenu()
        );
    }

    /**
     * Outline of menu entries: route names, and sections titles with their own outline
     *
     * @param Menu|list<MenuEntry> $items Menu, or entries
     *
     * @return list<string|array<string, mixed>>
     */
    private function outline(Menu|array $items): array
    {
        $outline = [];
        foreach ($items instanceof Menu ? $items->items : $items as $item) {
            $outline[] = $item->isSection()
                ? [$item->label => $this->outline($item->children)]
                : (string)$item->route?->name;
        }
        return $outline;
    }

    /**
     * Test getMenus
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetMenus(): void
    {
        $db = new \Galette\Core\Db();
        $this->plugins = new \Galette\Core\Plugins();
        $this->preferences = $this->getMockBuilder(\Galette\Core\Preferences::class)
            ->setConstructorArgs([$db])
            ->onlyMethods(['arePublicPagesEnabled', 'showPublicPage'])
            ->getMock();

        $this->preferences->method('arePublicPagesEnabled')->willReturn(true);
        $this->preferences->method('showPublicPage')->willReturn(true);

        $menus = $this->mainMenu()->getMenus();
        $this->assertCount(0, $menus);

        $menus = $this->mainMenu()->getMenus(public: true);
        $this->assertCount(1, $menus);
        $this->assertArrayHasKey('public', $menus);

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(true);
        $this->login->method('isSuperAdmin')->willReturn(false);

        $menus = $this->mainMenu()->getMenus(public: true);
        $this->assertCount(6, $menus);

        $this->assertArrayHasKey('myaccount', $menus);
        $this->assertArrayHasKey('members', $menus);
        $this->assertArrayHasKey('contributions', $menus);
        $this->assertArrayHasKey('management', $menus);
        $this->assertArrayHasKey('configuration', $menus);
        $this->assertArrayHasKey('public', $menus);

        $this->assertSame(
            [
                'preferences',
                'mapsSettings',
                ['Administration' => ['firstLaunch']],
                ['Forms and lists' => [
                    'configureCoreFields',
                    'configureListFields',
                    'configureDynamicFields',
                    'dynamicTranslations'
                ]],
                ['Reference lists' => ['contributionsTypes', 'paymentTypes', 'status', 'titles']],
                ['Templates' => ['pdfModels', 'texts']],
                ['Access and integrations' => ['roles', 'webhooks', 'allApiTokens', 'oauthClients', 'plugins']]
            ],
            $this->outline($menus['configuration'])
        );
        $this->assertSame(
            [
                'groups',
                'documentsList',
                'mailings',
                'charts',
                ['Data' => ['export', 'import']],
                ['Monitoring' => ['authAttempts', 'history']]
            ],
            $this->outline($menus['management'])
        );

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(false);
        $this->login->method('isSuperAdmin')->willReturn(false);

        $menus = $this->mainMenu()->getMenus(public: true);
        $this->assertCount(6, $menus);

        $this->assertArrayHasKey('myaccount', $menus);
        $this->assertArrayHasKey('members', $menus);
        $this->assertArrayHasKey('contributions', $menus);
        $this->assertArrayHasKey('management', $menus);
        $this->assertArrayHasKey('configuration', $menus);
        $this->assertArrayHasKey('public', $menus);
        $this->assertSame(
            [
                'groups',
                'documentsList',
                'mailings',
                'charts',
                ['Data' => ['export', 'import']],
                ['Monitoring' => ['history']]
            ],
            $this->outline($menus['management'])
        );
        //staff members get configuration pages their role allows; empty sections are dropped
        $this->assertSame(
            [
                ['Forms and lists' => ['dynamicTranslations']],
                ['Reference lists' => ['contributionsTypes', 'paymentTypes', 'status', 'titles']],
                ['Templates' => ['pdfModels', 'texts']]
            ],
            $this->outline($menus['configuration'])
        );

        $this->login = $this->getMockBuilder(\Galette\Core\Login::class)
            ->setConstructorArgs([$db, new \Galette\Core\I18n()])
            ->onlyMethods(['isLogged', 'isStaff', 'isAdmin', 'isSuperAdmin'])
            ->getMock();

        $this->login->method('isLogged')->willReturn(true);
        $this->login->method('isStaff')->willReturn(true);
        $this->login->method('isAdmin')->willReturn(true);
        $this->login->method('isSuperAdmin')->willReturn(true);

        $menus = $this->mainMenu()->getMenus(public: true);
        $this->assertCount(6, $menus);

        $this->assertArrayHasKey('myaccount', $menus);
        $this->assertArrayHasKey('members', $menus);
        $this->assertArrayHasKey('contributions', $menus);
        $this->assertArrayHasKey('management', $menus);
        $this->assertArrayHasKey('configuration', $menus);
        $this->assertArrayHasKey('public', $menus);
        $this->assertSame(
            ['preferences', 'mapsSettings', ['Administration' => ['advancedConfig', 'adminTools', 'firstLaunch']]],
            array_slice($this->outline($menus['configuration']), 0, 3)
        );

        //the super administrator holds a second factor of its own, kept in
        //preferences no form may write: without this entry, that account has
        //no way to enrol from the interface
        $menus = $this->mainMenu()->getMenus(public: true);
        $this->assertCount(2, $menus['myaccount']->items);
        $this->assertSame(
            'adminCredentials',
            $menus['myaccount']->items[0]->route?->name
        );
        $this->assertSame(
            'two-factor-manage',
            $menus['myaccount']->items[1]->route?->name
        );
    }

    /**
     * Plugins add entries to core menus, and menus of their own
     */
    public function testPluginsMenus(): void
    {
        $plugin = new class extends GalettePlugin implements MenuProviderInterface {
            /**
             * Get plugins menus
             *
             * @return array<string, string|array<string,mixed>>
             */
            public function getMenus(): array
            {
                return [
                    'myaccount' => [
                        'items' => [['label' => 'My map', 'route' => ['name' => 'maps_mymap']]]
                    ],
                    'management' => [
                        'items' => [['label' => 'Events', 'route' => ['name' => 'events_events']]]
                    ],
                    'configuration' => [
                        'title' => 'Paypal',
                        'items' => [
                            ['label' => 'Settings', 'route' => ['name' => 'paypal_preferences']],
                            ['label' => 'Object categories', 'route' => ['name' => 'objectslend_categories']],
                            [
                                'label' => 'Cars',
                                'children' => [['label' => 'Colors list', 'route' => ['name' => 'colorsList']]]
                            ]
                        ]
                    ],
                    'plugin' => [
                        'title' => 'Plugin',
                        'icon' => 'puzzle piece',
                        'items' => [['label' => 'Plugin page', 'route' => ['name' => 'plugin_page']]]
                    ],
                    'empty' => [
                        'title' => 'Empty',
                        'icon' => 'circle',
                        'items' => []
                    ]
                ];
            }

            /**
             * Get plugins public menus
             *
             * @return array<int, string|array<string,mixed>>
             */
            public function getPublicMenus(): array
            {
                return [];
            }

            /**
             * Is plugin fully installed?
             */
            public function isInstalled(): bool
            {
                return true;
            }
        };
        $plugins = $this->createStub(\Galette\Core\Plugins::class);
        $plugins->method('getProviders')->willReturnCallback(
            fn(string $interface): array => $plugin instanceof $interface ? [$plugin] : []
        );

        $this->logSuperAdmin();
        $menus = (new MainMenu(
            invitations: new \Galette\Core\ParentInvitations($this->zdb),
            login: $this->login,
            preferences: $this->preferences,
            plugins: $plugins,
            access: $this->container->get(\Galette\Access\AccessControl::class),
            releases: $this->releases(),
            publicMenu: new \Galette\Navigation\PublicMenu(
                login: $this->login,
                preferences: $this->preferences,
                plugins: $plugins,
                zdb: $this->zdb
            )
        ))->getMenus();
        $this->login->logOut();

        //plugin entry is added before the ones the core keeps at the end
        $this->assertSame(
            ['adminCredentials', 'maps_mymap', 'two-factor-manage'],
            array_map(fn(MenuEntry $item): ?string => $item->route?->name, $menus['myaccount']->items)
        );
        $this->assertSame('My Account', $menus['myaccount']->title);
        //plugin menu comes after core ones, an empty one is dropped
        $this->assertSame(
            ['myaccount', 'members', 'contributions', 'management', 'configuration', 'plugin'],
            array_keys($menus)
        );
        $this->assertSame('Plugin', $menus['plugin']->title);
        $this->assertSame('puzzle piece', $menus['plugin']->icon);
        $this->assertSame(['plugin_page'], $menus['plugin']->getRouteNames());

        //plugins entries come before core sections, so they are not displayed under their title
        $this->assertSame(
            [
                'groups',
                'documentsList',
                'mailings',
                'charts',
                'events_events',
                ['Data' => ['export', 'import']],
                ['Monitoring' => ['authAttempts', 'history']]
            ],
            $this->outline($menus['management'])
        );

        //plugins sections go along core ones, other entries in the "Plugin settings" section;
        //a generic settings entry is named after the plugin
        $configuration = $this->outline($menus['configuration']);
        $this->assertSame(['Cars' => ['colorsList']], $configuration[7]);
        $this->assertSame(['Plugin settings' => ['paypal_preferences', 'objectslend_categories']], $configuration[8]);
        $this->assertSame(
            ['Paypal', 'Object categories'],
            array_column($menus['configuration']->items[8]->children, 'label')
        );
        //the former label still finds it
        $this->assertSame(['Settings'], $menus['configuration']->items[8]->children[0]->keywords);
    }

    /**
     * Entries plugins add to the configuration menu, for a user who sees nothing else there
     */
    public function testPluginsConfigurationOnly(): void
    {
        $plugin = new class extends GalettePlugin implements MenuProviderInterface {
            /**
             * Get plugins menus
             *
             * @return array<string, string|array<string,mixed>>
             */
            public function getMenus(): array
            {
                return [
                    'configuration' => [
                        'title' => 'Objects lend',
                        'items' => [['label' => 'Preferences', 'route' => ['name' => 'objectslend_preferences']]]
                    ]
                ];
            }

            /**
             * Get plugins public menus
             *
             * @return array<int, string|array<string,mixed>>
             */
            public function getPublicMenus(): array
            {
                return [];
            }

            /**
             * Is plugin fully installed?
             */
            public function isInstalled(): bool
            {
                return true;
            }
        };
        $plugins = $this->createStub(\Galette\Core\Plugins::class);
        $plugins->method('getProviders')->willReturnCallback(
            fn(string $interface): array => $plugin instanceof $interface ? [$plugin] : []
        );

        $menus = (new MainMenu(
            invitations: new \Galette\Core\ParentInvitations($this->zdb),
            login: $this->login,
            preferences: $this->preferences,
            plugins: $plugins,
            access: $this->container->get(\Galette\Access\AccessControl::class),
            releases: $this->releases(),
            publicMenu: new \Galette\Navigation\PublicMenu(
                login: $this->login,
                preferences: $this->preferences,
                plugins: $plugins,
                zdb: $this->zdb
            )
        ))->getMenus();

        //a single section would only repeat the menu title
        $this->assertSame(['configuration'], array_keys($menus));
        $this->assertSame('Configuration', $menus['configuration']->title);
        $this->assertSame(['objectslend_preferences'], $this->outline($menus['configuration']));
        $this->assertSame('Objects lend', $menus['configuration']->items[0]->label);
    }

    /**
     * The menu search finds menus entries, and shortcuts the menus do not display
     */
    public function testSearchIndex(): void
    {
        $this->logSuperAdmin();
        $index = $this->mainMenu()->getSearchIndex();
        $this->login->logOut();

        $by_path = [];
        foreach ($index as $entry) {
            $by_path[$entry['path'] . ' / ' . $entry['label']] = $entry;
        }

        $settings = $by_path['Configuration / Settings'];
        $this->assertSame('preferences', $settings['route']->name);
        $this->assertSame([], $settings['route']->query);

        $mail = $by_path['Configuration › Settings / E-Mail'];
        $this->assertSame('preferences', $mail['route']->name);
        $this->assertSame(['tab' => 'mail'], $mail['route']->query);
        $this->assertContains('SMTP', $mail['keywords']);
        //the settings page shows this tab to administrators only
        $this->assertArrayHasKey('Configuration › Settings / Security parameters', $by_path);

        $contributions_dynamic = $by_path['Configuration › Forms and lists › Dynamic fields / Contributions'];
        $this->assertSame(['form_name' => 'contrib'], $contributions_dynamic['route']->args);

        $types = $by_path['Configuration › Reference lists / Contributions types'];
        $this->assertSame('Manage contributions types', $types['description']);
        $this->assertSame(['Membership fee', 'Donation'], $types['keywords']);

        //rights were a tab of the settings page
        $this->assertSame(['Rights'], $by_path['Configuration › Access and integrations / Roles']['keywords']);
        $this->assertArrayNotHasKey('Configuration › Settings / Rights', $by_path);

        //entries outside of sections
        $this->assertArrayHasKey('Management / Groups', $by_path);
        $this->assertArrayHasKey('Management › Data / Exports', $by_path);
        //sections are not entries
        $this->assertArrayNotHasKey('Configuration / Administration', $by_path);

        //built from menus already there, when given
        $this->assertEquals(
            [['label' => 'Home', 'path' => 'Public', 'route' => new \Galette\Navigation\RouteTarget('slash'), 'description' => null, 'keywords' => []]],
            $this->mainMenu()->getSearchIndex(
                ['public' => new Menu('Public', 'eye', [new MenuEntry('Home', new \Galette\Navigation\RouteTarget('slash'))])]
            )
        );
    }

    /**
     * The menu search only finds what the user can reach
     */
    public function testSearchIndexForMember(): void
    {
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $index = $this->mainMenu()->getSearchIndex();
        $this->login->logOut();

        $paths = array_unique(array_column($index, 'path'));
        $this->assertSame(['My Account'], array_values($paths));
        $this->assertNotContains('preferences', array_map(fn(array $entry): string => $entry['route']->name, $index));
    }
}
