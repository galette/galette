<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Navigation;

use Galette\Access\AccessControl;
use Galette\Core\Galette;
use Galette\Core\Login;
use Galette\Core\ParentInvitations;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\DynamicFields\DynamicField;
use Galette\Entity\Contribution;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\ServerFactory;

/**
 * Main menu
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MainMenu
{
    /**
     * Separator of the levels of the path of an entry, as the menu search shows it
     */
    public const string PATH_SEPARATOR = ' › ';

    /**
     * Constructor
     *
     * @param Login             $login       Login instance
     * @param Preferences       $preferences Preferences instance
     * @param Plugins           $plugins     Plugins instance
     * @param AccessControl     $access      Access control
     * @param ReleaseNotices    $releases    New releases
     * @param PublicMenu        $publicMenu  Public pages menu
     * @param ParentInvitations $invitations Invitations between parents
     */
    public function __construct(
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly Plugins $plugins,
        private readonly AccessControl $access,
        private readonly ReleaseNotices $releases,
        private readonly PublicMenu $publicMenu,
        private readonly ParentInvitations $invitations
    ) {
    }

    /**
     * Get all menus, public ones included
     *
     * @return array<string, Menu>
     */
    public function getAllMenus(): array
    {
        return $this->getMenus(public: true);
    }

    /**
     * Get menus
     *
     * @param bool $public Include public menus. Defaults to false
     *
     * @return array<string, Menu>
     */
    public function getMenus(bool $public = false): array
    {
        $menus = [];
        $plugins_menus = $this->getPluginsMenus();

        if ($this->login->isLogged()) {
            $menus = [
                'myaccount' => $this->getMyAccountMenu(),
                'members' => $this->getMembersMenu(),
                'contributions' => $this->getContributionsMenu(),
                'management' => $this->getManagementMenu()
            ];
        }

        //core entries need a logged in user; plugins decide who can see theirs
        $configuration = $this->getConfigurationMenu(
            $plugins_menus['configuration'] ?? [],
            core: $this->login->isLogged()
        );
        if ($configuration !== null) {
            $menus['configuration'] = $configuration;
        }
        unset($plugins_menus['configuration']);

        $menus = $this->addPluginsMenus($menus, $plugins_menus);

        //cleanup empty menus; a menu with a single section does not need its title
        $menus = array_map($this->flatten(...), array_filter($menus, fn(Menu $menu): bool => $menu->items !== []));

        if ($public) {
            //never empty
            $menus += $this->publicMenu->getMenus();
        }

        return $menus;
    }

    /**
     * Get the entries the menu search finds: those of the menus, sections
     * unfolded, and their shortcuts the menus do not display
     *
     * @param array<string, Menu>|null $menus Menus already built for the page; built when null
     *
     * @return list<array{label: string, path: string, route: RouteTarget, description: ?string, keywords: list<string>}>
     */
    public function getSearchIndex(?array $menus = null): array
    {
        $index = [];
        foreach ($menus ?? $this->getMenus() as $menu) {
            $this->indexEntries($menu->items, [$menu->title], $index);
        }
        return $index;
    }

    /**
     * Add entries to the menu search index
     *
     * @param list<MenuEntry>                                                                                            $entries Entries
     * @param list<string>                                                                                               $path    Labels of the menu and sections the entries are in
     * @param list<array{label: string, path: string, route: RouteTarget, description: ?string, keywords: list<string>}> $index   Index
     */
    private function indexEntries(array $entries, array $path, array &$index): void
    {
        foreach ($entries as $entry) {
            if ($entry->route !== null) {
                $index[] = [
                    'label' => $entry->label,
                    'path' => implode(self::PATH_SEPARATOR, $path),
                    'route' => $entry->route,
                    'description' => $entry->title,
                    'keywords' => $entry->keywords
                ];
            }
            $this->indexEntries([...$entry->children, ...$entry->shortcuts], [...$path, $entry->label], $index);
        }
    }

    /**
     * Get "My account" menu
     */
    private function getMyAccountMenu(): Menu
    {
        if (!$this->login->isSuperAdmin()) {
            //member menu
            $items = [
                new MenuEntry(
                    label: _T('My information'),
                    route: new RouteTarget('me'),
                    title: _T('View my member card')
                ),
                new MenuEntry(
                    label: _T('My contributions'),
                    route: new RouteTarget('myContributions', ['type' => 'contributions']),
                    title: _T('View and filter all my contributions')
                ),
                new MenuEntry(
                    label: _T('My scheduled payments'),
                    route: new RouteTarget('myScheduledPayments'),
                    title: _T('View and filter all my scheduled payments')
                ),
                new MenuEntry(
                    label: _T('My transactions'),
                    route: new RouteTarget('myContributions', ['type' => 'transactions']),
                    title: _T('View and filter all my transactions')
                )
            ];
        } else {
            $items = [
                new MenuEntry(
                    label: _T('My information'),
                    route: new RouteTarget('adminCredentials'),
                    title: _T('Modify my login and password')
                )
            ];
        }

        if (!$this->login->isSuperAdmin() && $this->preferences->pref_maps_enabled) {
            $items[] = new MenuEntry(
                label: _T('My localization'),
                route: new RouteTarget('mapsLocalizeMe'),
                title: _T('Set my position on the members map')
            );
        }

        if (!$this->login->isSuperAdmin() && $this->invitations->concerns((int)$this->login->id)) {
            $items[] = new MenuEntry(
                label: _T('My family'),
                route: new RouteTarget('myFamily'),
                title: _T('View my children, and invitations between parents')
            );
        }

        if (!$this->login->isSuperAdmin() && $this->access->can('member:create-child', login: $this->login)) {
            $items[] = new MenuEntry(
                label: _T('Add a child member'),
                route: new RouteTarget('addMemberChild'),
                title: _T('Add new child member in database')
            );
        }

        if (!$this->login->isSuperAdmin() && $this->isApiEnabled()) {
            $items[] = new MenuEntry(
                label: _T('API tokens'),
                route: new RouteTarget('apiTokens'),
                title: _T('Let other applications read data on my behalf')
            );
        }

        if (!$this->login->isSuperAdmin() && $this->hasApplications()) {
            $items[] = new MenuEntry(
                label: _T('Connected applications'),
                route: new RouteTarget('connectedApplications'),
                title: _T('See and disconnect the applications that use my account')
            );
        }

        //outside the member menu block above: the super administrator is not a
        //member, but it does hold a second factor of its own. That one lives in
        //the preferences, which are read only in the settings -- no form may
        //write them -- so this entry is the only way in from the interface.
        $items[] = new MenuEntry(
            label: _T('Two-factor authentication'),
            route: new RouteTarget('two-factor-manage'),
            title: _T('Manage my two-factor authentication')
        );

        return new Menu(_T("My Account"), 'user', $items);
    }

    /**
     * Get members menu
     */
    private function getMembersMenu(): Menu
    {
        $items = [];

        if ($this->access->getGroupScope('member:read', $this->login) !== []) {
            $items[] = new MenuEntry(
                label: _T("List of members"),
                route: new RouteTarget('members', aliases: ['editMember', 'member']),
                title: _T("View, search into and filter member's list")
            );
            $items[] = new MenuEntry(
                label: _T("Advanced search"),
                route: new RouteTarget('advanced-search'),
                title: _T("Perform advanced search into members list")
            );
            $items[] = new MenuEntry(
                label: _T("Saved searches"),
                route: new RouteTarget('searches')
            );
        }

        if ($this->access->can('member:create', login: $this->login)) {
            $items[] = new MenuEntry(
                label: _T("Add a member"),
                route: new RouteTarget('addMember'),
                title: _T("Add new member in database")
            );
            $items[] = new MenuEntry(
                label: _T("Empty adhesion form"),
                route: new RouteTarget('emptyAdhesionForm'),
                title: _T("Download empty adhesion form")
            );
        }

        return new Menu(_T("Members"), 'users', $items);
    }

    /**
     * Get contributions menu
     */
    private function getContributionsMenu(): Menu
    {
        $items = [];

        if ($this->access->getGroupScope('contribution:read', $this->login) !== []) {
            $items[] = new MenuEntry(
                label: _T("List of contributions"),
                route: new RouteTarget('contributions', ['type' => 'contributions'], ['editContribution']),
                title: _T("View and filter contributions")
            );
        }

        if ($this->access->can('contribution:schedule', login: $this->login)) {
            $items[] = new MenuEntry(
                label: _T("List of scheduled payments"),
                route: new RouteTarget('scheduledPayments', aliases: ['addScheduledPayment', 'editScheduledPayment']),
                title: _T("View and filter scheduled payments")
            );
        }

        if ($this->access->getGroupScope('transaction:read', $this->login) !== []) {
            $items[] = new MenuEntry(
                label: _T("List of transactions"),
                route: new RouteTarget('contributions', ['type' => 'transactions'], ['editTransaction']),
                title: _T("View and filter transactions")
            );
        }

        if ($this->access->can('contribution:create', login: $this->login)) {
            $items[] = new MenuEntry(
                label: _T("Add a membership fee"),
                route: new RouteTarget('addContribution', ['type' => Contribution::TYPE_FEE]),
                title: _T("Add new membership fee in database")
            );
            $items[] = new MenuEntry(
                label: _T("Add a donation"),
                route: new RouteTarget('addContribution', ['type' => Contribution::TYPE_DONATION]),
                title: _T("Add new donation in database")
            );
        }

        if ($this->access->can('transaction:create', login: $this->login)) {
            $items[] = new MenuEntry(
                label: _T("Add a transaction"),
                route: new RouteTarget('addTransaction'),
                title: _T("Add new transaction in database")
            );
        }

        if ($this->access->can('contribution:remind', login: $this->login)) {
            $items[] = new MenuEntry(
                label: _T("Reminders"),
                route: new RouteTarget('reminders'),
                title: _T("Send reminders to late members")
            );
        }

        return new Menu(_T('Contributions'), 'receipt', $items);
    }

    /**
     * Get management menu
     */
    private function getManagementMenu(): Menu
    {
        return new Menu(_T("Management"), 'dharmachakra', [
            ...$this->granted([
                ['group:read', new MenuEntry(
                    label: _T("Groups"),
                    route: new RouteTarget('groups', aliases: ['editGroup']),
                    title: _T("View and manage groups")
                )],
                ['document:manage', new MenuEntry(
                    label: _T("Documents"),
                    route: new RouteTarget('documentsList', aliases: ['editDocument', 'addDocument']),
                    title: _T("Add documents to share related to your association (status, rules of procedure, ...)")
                )],
                ['mailing:history', new MenuEntry(
                    label: _T("Mailings"),
                    route: new RouteTarget('mailings'),
                    title: _T("Manage mailings that has been sent")
                )],
                ['system:info', new MenuEntry(
                    label: _T("Charts"),
                    route: new RouteTarget('charts'),
                    title: _T("Various charts")
                )]
            ]),
            ...$this->section(
                //TRANS: title of a section of the management menu: exports and imports
                _T("Data"),
                $this->granted([
                    ['data:export', new MenuEntry(
                        label: _T("Exports"),
                        route: new RouteTarget('export'),
                        title: _T("Export some data in various formats")
                    )],
                    ['member:import|contribution:import', new MenuEntry(
                        label: _T("Imports"),
                        route: new RouteTarget('import', aliases: ['importModel']),
                        title: _T("Import members or contributions from CSV files")
                    )]
                ])
            ),
            ...$this->section(
                //TRANS: title of a section of the management menu: logs and authentication attempts
                _T("Monitoring"),
                $this->granted([
                    ['security:manage', new MenuEntry(
                        label: _T("Authentication attempts"),
                        route: new RouteTarget('authAttempts'),
                        title: _T("See what is being refused after repeated failures, and lift it")
                    )],
                    ['history:manage', new MenuEntry(
                        label: _T("Logs"),
                        route: new RouteTarget('history'),
                        title: _T("View application's logs")
                    )]
                ])
            )
        ]);
    }

    /**
     * Get configuration menu, if any entry is granted
     *
     * @param list<array{title: ?string, items: list<MenuEntry>}> $extensions Entries plugins add, with the
     *                                                                        title of the menu they declared
     * @param bool                                                $core       Include core entries
     */
    private function getConfigurationMenu(array $extensions = [], bool $core = true): ?Menu
    {
        $items = $core ? $this->getCoreConfigurationEntries() : [];

        //plugins sections are kept as they come, other entries are grouped
        $extended = [];
        foreach ($extensions as $extension) {
            foreach ($extension['items'] as $item) {
                if ($item->isSection()) {
                    $items[] = $item;
                    continue;
                }
                //"Settings" would not tell which plugin it is about
                $extended[] = $extension['title'] !== null && $this->isSettingsLabel($item->label)
                    ? $item->withLabel($extension['title'], keyword: $item->label)
                    : $item;
            }
        }
        array_push(
            $items,
            //TRANS: title of the section of the configuration menu that holds plugins settings
            ...$this->section(_T("Plugin settings"), $extended)
        );

        return $items === [] ? null : new Menu(_T("Configuration"), 'tools', $items);
    }

    /**
     * Get core configuration entries granted to login, in sections
     *
     * @return list<MenuEntry>
     */
    private function getCoreConfigurationEntries(): array
    {
        $plugins_updates = $this->access->can('plugin:manage', login: $this->login)
            ? count($this->releases->getPluginsUpdates())
            : 0;

        //everyday settings stay out of the sections, always visible
        $settings = $this->granted([
            ['config:preferences', new MenuEntry(
                label: _T("Settings"),
                route: new RouteTarget('preferences'),
                title: _T("Set applications preferences (address, website, member's cards configuration, ...)"),
                shortcuts: $this->getPreferencesShortcuts()
            )],
            //listed even when maps are disabled: they are enabled from there
            ['config:preferences', new MenuEntry(
                label: _T("Maps settings"),
                route: new RouteTarget('mapsSettings'),
                title: _T("Display members positions on maps, and choose the background map")
            )]
        ]);
        $administration = [];
        if ($this->login->isSuperAdmin()) {
            $administration = [
                new MenuEntry(
                    label: _T("Advanced configuration"),
                    route: new RouteTarget('advancedConfig'),
                    title: _T("Edit every setting, including those the settings form does not show")
                ),
                new MenuEntry(
                    label: _T("Administration tools"),
                    route: new RouteTarget('adminTools'),
                    title: _T("Various administrative tools")
                )
            ];
        }
        //seldom run again once the instance is set up; demo mode locks part of what it sets
        if (!Galette::isDemo()) {
            array_push($administration, ...$this->granted([
                ['config:preferences', new MenuEntry(
                    label: _T("Set up Galette"),
                    route: new RouteTarget('firstLaunch'),
                    title: _T("Set the association, emails, memberships and public pages up, step by step")
                )]
            ]));
        }

        $dynamic_forms = [];
        foreach (DynamicField::getFormsNames() as $form_name => $form_label) {
            $dynamic_forms[] = new MenuEntry(
                label: $form_label,
                route: new RouteTarget('configureDynamicFields', ['form_name' => $form_name])
            );
        }

        return [
            ...$settings,
            //TRANS: title of the section of the configuration menu for tools seldom used: advanced configuration, administration tools, first launch assistant ("Set up Galette")
            ...$this->section(_T("Administration"), $administration),
            ...$this->section(
                //TRANS: title of a section of the configuration menu: fields and lists of the forms
                _T("Forms and lists"),
                $this->granted([
                    ['config:fields', new MenuEntry(
                        label: _T("Core fields"),
                        route: new RouteTarget('configureCoreFields'),
                        title: _T("Customize fields order, set which are required, and for who they're visibles")
                    )],
                    ['config:fields', new MenuEntry(
                        label: _T("Core lists"),
                        route: new RouteTarget('configureListFields', ['table' => 'adherents']),
                        title: _T("Customize lists fields and order")
                    )],
                    ['config:fields', new MenuEntry(
                        label: _T("Dynamic fields"),
                        route: new RouteTarget('configureDynamicFields', aliases: ['editDynamicField']),
                        title: _T("Manage additional fields for various forms"),
                        shortcuts: $dynamic_forms
                    )],
                    ['config:references', new MenuEntry(
                        label: _T("Labels translation"),
                        route: new RouteTarget('dynamicTranslations', aliases: ['dynamicTranslation']),
                        title: _T("Manage translatable labels")
                    )]
                ])
            ),
            ...$this->section(
                //TRANS: title of a section of the configuration menu: contributions types, titles, statuses...
                _T("Reference lists"),
                $this->granted([
                    ['config:references', new MenuEntry(
                        label: _T("Contributions types"),
                        route: new RouteTarget('contributionsTypes', aliases: ['editContributionType']),
                        title: _T("Manage contributions types"),
                        keywords: [_T("Membership fee"), _T("Donation")]
                    )],
                    ['config:references', new MenuEntry(
                        label: _T("Payment types"),
                        route: new RouteTarget('paymentTypes', aliases: ['editPaymentType']),
                        title: _T("Manage payment types")
                    )],
                    ['config:references', new MenuEntry(
                        label: _T("User statuses"),
                        route: new RouteTarget('status', aliases: ['editStatus'])
                    )],
                    ['config:references', new MenuEntry(
                        label: _T("Titles"),
                        route: new RouteTarget('titles', aliases: ['editTitle']),
                        title: _T("Manage titles")
                    )]
                ])
            ),
            ...$this->section(
                //TRANS: title of a section of the configuration menu: PDF models and emails contents
                _T("Templates"),
                $this->granted([
                    ['config:templates', new MenuEntry(
                        label: _T("PDF models"),
                        route: new RouteTarget('pdfModels'),
                        title: _T("Manage PDF models")
                    )],
                    ['config:templates', new MenuEntry(
                        label: _T("Emails content"),
                        route: new RouteTarget('texts'),
                        title: _T("Manage emails texts and subjects")
                    )]
                ])
            ),
            ...$this->section(
                //TRANS: title of a section of the configuration menu: roles, webhooks and plugins
                _T("Access and integrations"),
                $this->granted([
                    ['role:manage', new MenuEntry(
                        label: _T("Roles"),
                        route: new RouteTarget('roles', aliases: ['editRole']),
                        title: _T("Manage roles and their permissions"),
                        keywords: [_T("Rights")]
                    )],
                    ['webhook:manage', new MenuEntry(
                        label: _T("Webhooks"),
                        route: new RouteTarget('webhooks', aliases: ['addWebhook', 'editWebhook', 'webhookDeliveries']),
                        title: _T("Notify external services when data changes")
                    )],
                    ['api:manage', new MenuEntry(
                        label: _T("API tokens"),
                        route: new RouteTarget('allApiTokens'),
                        title: _T("See and revoke the API tokens of all members")
                    )],
                    ...(ServerFactory::isAvailable() ? [['api:manage', new MenuEntry(
                        label: _T("Applications"),
                        route: new RouteTarget('oauthClients', aliases: ['addOauthClient', 'editOauthClient']),
                        title: _T("Manage the applications members can give an access to")
                    )]] : []),
                    ['plugin:manage', new MenuEntry(
                        label: _T("Plugins"),
                        route: new RouteTarget('plugins'),
                        title: $plugins_updates > 0
                            ? sprintf(
                                //TRANS: %1$d is the number of plugins that have a new release
                                _Tn('%1$d plugin has a new release available', '%1$d plugins have a new release available', $plugins_updates),
                                $plugins_updates
                            ) : _T("Information about available plugins"),
                        badge: $plugins_updates > 0 ? $plugins_updates : null
                    )]
                ])
            )
        ];
    }

    /**
     * Get shortcuts to the tabs of the settings page
     *
     * @return list<MenuEntry>
     */
    private function getPreferencesShortcuts(): array
    {
        $tabs = [
            'general' => [_T("General"), []],
            'social' => [_T("Social networks"), []],
            'parameters' => [_T("Parameters"), []],
            //"e-mail" is understood in most languages, even when the tab is named otherwise
            'mail' => [_T("E-Mail"), ['SMTP', 'e-mail', _T("Mail")]],
            'labels' => [_T("Labels"), []],
            'cards' => [_T("Cards"), []],
            'dyn_fields' => [_T("Dynamic fields"), []]
        ];
        //the settings page shows this tab to administrators only
        if ($this->login->isAdmin()) {
            $tabs['security'] = [_T("Security parameters"), []];
        }

        $shortcuts = [];
        foreach ($tabs as $tab => [$label, $keywords]) {
            $shortcuts[] = new MenuEntry(
                label: $label,
                route: new RouteTarget('preferences', query: ['tab' => $tab]),
                keywords: $keywords
            );
        }
        return $shortcuts;
    }

    /**
     * Get a section, titling the entries it groups
     *
     * @param string          $label   Section title
     * @param list<MenuEntry> $entries Entries
     *
     * @return list<MenuEntry> The section, or nothing when there is no entry
     */
    private function section(string $label, array $entries): array
    {
        return $entries === [] ? [] : [new MenuEntry(label: $label, children: $entries)];
    }

    /**
     * Get a menu without the title of its only section, which would only repeat
     * the menu one
     *
     * @param Menu $menu Menu
     */
    private function flatten(Menu $menu): Menu
    {
        if (count($menu->items) === 1 && $menu->items[0]->isSection()) {
            return new Menu($menu->title, $menu->icon, $menu->items[0]->children);
        }
        return $menu;
    }

    /**
     * Does a label name a generic settings page?
     *
     * @param string $label Label
     */
    private function isSettingsLabel(string $label): bool
    {
        $generic = [
            'settings',
            'preferences',
            mb_strtolower(_T("Settings")),
            //TRANS: generic label of the settings page of a plugin
            mb_strtolower(_T("Preferences"))
        ];
        return in_array(mb_strtolower(trim($label)), $generic, strict: true);
    }

    /**
     * Get menus declared by plugins
     *
     * Plugins declare menus of their own, or add entries to core ones, using
     * their keys: "myaccount", "members", "contributions", "management" and
     * "configuration". Entries a plugin adds to "configuration" are not added
     * at its end: sections go along core ones, other entries are grouped in
     * the "Plugin settings" section.
     *
     * @return array<string, list<array{title: ?string, icon: ?string, items: list<MenuEntry>}>>
     */
    private function getPluginsMenus(): array
    {
        $menus = [];
        foreach ($this->plugins->getProviders(Plugins\MenuProviderInterface::class) as $plugin) {
            foreach ($plugin->getMenus() as $key => $menu) {
                if (!is_array($menu)) {
                    continue;
                }
                $menus[$key][] = [
                    'title' => is_string($menu['title'] ?? null) ? $menu['title'] : null,
                    'icon' => is_string($menu['icon'] ?? null) ? $menu['icon'] : null,
                    'items' => MenuEntry::listFromArray(is_array($menu['items'] ?? null) ? $menu['items'] : [])
                ];
            }
        }
        return $menus;
    }

    /**
     * Add plugins menus entries
     *
     * Plugins add entries to existing menus, or new menus.
     *
     * @param array<string, Menu>                                                               $menus         Core menus
     * @param array<string, list<array{title: ?string, icon: ?string, items: list<MenuEntry>}>> $plugins_menus Plugins menus
     *
     * @return array<string, Menu>
     */
    private function addPluginsMenus(array $menus, array $plugins_menus): array
    {
        foreach ($plugins_menus as $key => $declared) {
            foreach ($declared as $menu) {
                $menus[$key] = isset($menus[$key])
                    ? $menus[$key]->withItems(...$menu['items'])
                    : new Menu($menu['title'] ?? '', $menu['icon'] ?? '', $menu['items']);
            }
        }

        // Moves the "Add a child member" and the "Two-factor authentication"
        // items to the end of the "My Account" menu.
        if (isset($menus['myaccount'])) {
            $menus['myaccount'] = $this->moveItemsLast($menus['myaccount'], ['addMemberChild', 'two-factor-manage']);
        }

        return $menus;
    }

    /**
     * Move some items to the end of a menu
     *
     * @param Menu          $menu Menu
     * @param array<string> $last Route names of the items to move, in order
     */
    private function moveItemsLast(Menu $menu, array $last): Menu
    {
        $items = array_filter(
            $menu->items,
            fn(MenuEntry $item): bool => !in_array($item->route?->name, $last, strict: true)
        );
        foreach ($last as $name) {
            foreach ($menu->items as $item) {
                if ($item->route?->name === $name) {
                    $items[] = $item;
                }
            }
        }
        return new Menu($menu->title, $menu->icon, array_values($items));
    }

    /**
     * Can members use applications with their account?
     */
    private function hasApplications(): bool
    {
        return !Galette::isDemo() && ServerFactory::isAvailable() && (
            $this->preferences->pref_api_enabled
            || $this->preferences->pref_openid_enabled
            || OpenIdProvider::findKeepingPlugin($this->plugins) !== null
        );
    }

    /**
     * Whether the REST API is turned on
     */
    private function isApiEnabled(): bool
    {
        return $this->preferences->pref_api_enabled;
    }

    /**
     * Get menu entries granted to login
     *
     * @param list<array{0: string, 1: MenuEntry}> $items Permission and menu entry pairs;
     *                                                    any of several permissions separated with a pipe
     *
     * @return list<MenuEntry>
     */
    private function granted(array $items): array
    {
        $granted = [];
        foreach ($items as [$permissions, $item]) {
            foreach (explode('|', $permissions) as $permission) {
                if ($this->access->can($permission, login: $this->login)) {
                    $granted[] = $item;
                    break;
                }
            }
        }
        return $granted;
    }
}
