<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Twig;

use Galette\Core\Assets;
use Galette\Core\LocalFiles;
use Galette\Core\Themes;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig extension for public files: core, current theme, and local ones
 *
 * Files missing from the current theme are taken from the base one:
 * <code>{{ base_path() }}/{{ theme_asset('images/favicon.png') }}</code>
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ThemeExtension extends AbstractExtension
{
    /**
     * Get functions
     *
     * @return TwigFunction[]
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('asset', Assets::url(...)),
            new TwigFunction('theme_asset', Themes::assetUrl(...)),
            new TwigFunction('theme_asset_exists', Themes::hasAsset(...)),
            new TwigFunction('current_theme', Themes::current(...)),
            new TwigFunction('theme_preview_label', Themes::getPreviewLabel(...)),
            new TwigFunction('local_stylesheets', LocalFiles::getStylesheets(...)),
            new TwigFunction('tracking_script', LocalFiles::getTrackingScript(...)),
        ];
    }
}
