<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteDbInstallPlugin;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\GalettePlugin;
use Galette\Core\Plugins\InstallInitInterface;

/**
 * Plugin class for fresh-install tests.
 * isInstalled() looks for the plugin table, as real plugins do: the plugin
 * stays in DISABLED_NOT_INSTALLED state until its SQL script has run.
 *
 * Class name follows Galette convention: 'PluginGalette' + ucfirst(route).
 * Route is 'plugdbinstall' → class is 'PluginGalettePlugdbinstall'.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginGalettePlugdbinstall extends GalettePlugin implements InstallInitInterface
{
    /** Error default data creation fails with */
    public static ?\Throwable $init_error = null;

    /** Seen as not installed, whatever tables exist */
    public static bool $ignore_tables = false;

    #[Inject]
    protected Db $zdb;

    /**
     * Plugin is installed once its table exists
     *
     * Tables list is read rather than the table itself: a query on a missing
     * table would abort the running transaction on PostgreSQL.
     */
    public function isInstalled(): bool
    {
        if (self::$ignore_tables) {
            return false;
        }
        return in_array(PREFIX_DB . 'plugin_db_install_test', $this->zdb->getTables(), strict: true);
    }

    /**
     * Create default data
     *
     * @param Db $zdb Database instance
     */
    public function installInit(Db $zdb): void
    {
        if (self::$init_error !== null) {
            throw self::$init_error;
        }
        $insert = $zdb->insert('plugin_db_install_test');
        $insert->values(['label' => _T('Default label', 'plugdbinstall')]);
        $zdb->execute($insert);
    }
}
