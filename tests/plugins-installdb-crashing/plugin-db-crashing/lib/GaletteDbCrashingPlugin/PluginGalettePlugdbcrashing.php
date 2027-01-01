<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteDbCrashingPlugin;

use Galette\Core\GalettePlugin;

/**
 * Plugin that prevents all others from being loaded
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginGalettePlugdbcrashing extends GalettePlugin
{
    /**
     * Crash while plugins are loaded
     */
    public function isInstalled(): bool
    {
        throw new \RuntimeException('Crashing plugin');
    }
}
