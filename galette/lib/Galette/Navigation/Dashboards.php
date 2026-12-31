<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Navigation;

use Galette\Access\AccessControl;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ParentInvitations;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Repository\Documents;

/**
 * Dashboard entries
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Dashboards
{
    /**
     * Constructor
     *
     * @param Db             $zdb         Database instance
     * @param Login          $login       Login instance
     * @param Plugins        $plugins     Plugins instance
     * @param AccessControl  $access      Access control
     * @param ReleaseNotices $releases    New releases
     * @param Preferences    $preferences Preferences instance
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Plugins $plugins,
        private readonly AccessControl $access,
        private readonly ReleaseNotices $releases,
        private readonly Preferences $preferences
    ) {
    }

    /**
     * Get current logged-in user dashboards
     *
     * @return list<MenuEntry>
     */
    public function getMyEntries(): array
    {
        $dashboards = [];
        if ($this->login->isLogged() && !$this->login->isSuperAdmin()) {
            // Single member
            $dashboards = [
                new MenuEntry(
                    label: _T("My information"),
                    route: new RouteTarget('me'),
                    title: _T("View my member card"),
                    image: 'icons/member.svg'
                ),
                new MenuEntry(
                    label: _T("My contributions"),
                    route: new RouteTarget('myContributions', ['type' => 'contributions']),
                    title: _T("View and filter all my contributions"),
                    image: 'icons/contributions.svg'
                ),
                new MenuEntry(
                    label: _T("My transactions"),
                    route: new RouteTarget('myContributions', ['type' => 'transactions']),
                    title: _T("View and filter all my transactions"),
                    image: 'icons/transactions.svg'
                )
            ];

            if ((new ParentInvitations($this->zdb))->concerns((int)$this->login->id)) {
                $dashboards[] = new MenuEntry(
                    label: _T("My family"),
                    route: new RouteTarget('myFamily'),
                    title: _T("View my children, and invitations between parents"),
                    image: 'icons/family.svg'
                );
            }

            if ($this->preferences->pref_maps_enabled) {
                $dashboards[] = new MenuEntry(
                    label: _T("My localization"),
                    route: new RouteTarget('mapsLocalizeMe'),
                    title: _T('Set my position on the members map'),
                    image: 'icons/maps.svg'
                );
            }
        }

        foreach ($this->plugins->getProviders(Plugins\DashboardProviderInterface::class) as $id => $plugin) {
            array_push($dashboards, ...$this->getPluginEntries($id, $plugin->getMyDashboards()));
        }

        return $dashboards;
    }

    /**
     * Get dashboards
     *
     * @return list<MenuEntry>
     */
    public function getEntries(): array
    {
        $dashboards = [];

        if ($this->access->getGroupScope('member:read', $this->login) !== []) {
            $dashboards[] = new MenuEntry(
                label: _T("Members"),
                route: new RouteTarget('members'),
                title: _T("View, search into and filter member's list"),
                image: 'icons/users.svg'
            );
        }

        if ($this->access->can('group:read', login: $this->login)) {
            $dashboards[] = new MenuEntry(
                label: _T("Groups"),
                route: new RouteTarget('groups'),
                title: _T("View and manage groups"),
                image: 'icons/groups.svg'
            );
        }

        if ($this->access->can('mailing:history', login: $this->login)) {
            $dashboards[] = new MenuEntry(
                label: _T("Mailings"),
                route: new RouteTarget('mailings'),
                title: _T("Manage mailings that has been sent"),
                image: 'icons/mail.svg'
            );
        }

        if ($this->access->getGroupScope('contribution:read', $this->login) !== []) {
            $dashboards[] = new MenuEntry(
                label: _T("Contributions"),
                route: new RouteTarget('contributions', ['type' => 'contributions']),
                title: _T("View and filter contributions"),
                image: 'icons/contributions.svg'
            );
        }

        if ($this->access->getGroupScope('transaction:read', $this->login) !== []) {
            $dashboards[] = new MenuEntry(
                label: _T("Transactions"),
                route: new RouteTarget('contributions', ['type' => 'transactions']),
                title: _T("View and filter transactions"),
                image: 'icons/transactions.svg'
            );
        }

        if ($this->access->can('contribution:remind', login: $this->login)) {
            $dashboards[] = new MenuEntry(
                label: _T("Reminders"),
                route: new RouteTarget('reminders'),
                title: _T("Send reminders to late members"),
                image: 'icons/reminders.svg'
            );
        }

        //display documents menu if at least one document is present with current ACLs
        $documents = new Documents($this->zdb, $this->login);
        if ($this->login->isSuperAdmin() || count($documents->getList())) {
            $dashboards[] = new MenuEntry(
                label: _T("Documents"),
                route: new RouteTarget('documentsPublicList'),
                title: _T("View documents related to your association"),
                image: 'icons/documents.svg'
            );
        }

        if ($this->access->can('config:preferences', login: $this->login)) {
            $dashboards[] = new MenuEntry(
                label: _T("Settings"),
                route: new RouteTarget('preferences'),
                title: _T("Set applications preferences (address, website, member's cards configuration, ...)"),
                image: 'icons/settings.svg'
            );
        }

        if ($this->access->can('plugin:manage', login: $this->login)) {
            $plugins_updates = count($this->releases->getPluginsUpdates());
            $dashboards[] = new MenuEntry(
                label: _T("Plugins"),
                route: new RouteTarget('plugins'),
                title: $plugins_updates > 0
                    ? sprintf(
                        //TRANS: %1$d is the number of plugins that have a new release
                        _Tn('%1$d plugin has a new release available', '%1$d plugins have a new release available', $plugins_updates),
                        $plugins_updates
                    ) : _T("Information about available plugins"),
                image: 'icons/plugin.svg',
                badge: $plugins_updates > 0 ? $plugins_updates : null
            );
        }

        foreach ($this->plugins->getProviders(Plugins\DashboardProviderInterface::class) as $id => $plugin) {
            array_push($dashboards, ...$this->getPluginEntries($id, $plugin->getDashboards()));
        }

        return $dashboards;
    }

    /**
     * Get entries of a plugin
     *
     * An image is a file of the plugin webroot; a default drawing is used when it is missing.
     *
     * @param string       $id      Module ID
     * @param array<mixed> $entries Entries, as the plugin provides them
     *
     * @return list<MenuEntry>
     */
    private function getPluginEntries(string $id, array $entries): array
    {
        foreach ($entries as &$entry) {
            if (!is_array($entry)) {
                continue;
            }
            $image = $entry['image'] ?? null;
            $entry['image'] = is_string($image) && is_file($this->plugins->getWebrootPath($id) . '/' . $image)
                ? ['name' => 'plugin_res', 'args' => ['plugin' => $id, 'path' => $image]]
                : 'icons/slice.svg';
        }
        unset($entry);

        return MenuEntry::listFromArray($entries);
    }
}
