<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteDbUpgradePlugin;

use Galette\Core\GalettePlugin;

/**
 * Plugin class for upgrade tests.
 * isInstalled() returns true; the DISABLED_NOT_UP2DATE state is achieved by
 * pre-seeding an older version (0.1) in galette_plugins while the plugin
 * declares dbver 0.2.
 *
 * Class name follows Galette convention: 'PluginGalette' + ucfirst(route).
 * Route is 'plugdbupgrade' → class is 'PluginGalettePlugdbupgrade'.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginGalettePlugdbupgrade extends GalettePlugin
{
    /** Version reported for tables that predate versions tracking */
    public static ?float $legacy_version = null;

    /** Make the update class fail */
    public static bool $upgrade_fails = false;

    /**
     * Is plugin installed
     */
    public function isInstalled(): bool
    {
        return true;
    }

    /**
     * Get version of tables that predate versions tracking
     */
    public function getLegacyDbVersion(): ?float
    {
        return self::$legacy_version;
    }
}
