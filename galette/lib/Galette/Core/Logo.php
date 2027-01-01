<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Safe\DateTime;

/**
 * This class stores and serve the logo.
 * If no custom logo is found, we take galette's default one.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Logo extends Picture
{
    protected string|int $id = 'custom_logo';
    protected bool $custom = true;
    //chosen by an administrator: kept as is
    protected bool $rewrite_small = false;
    //PDF documents are laid out from the size of the stored logo
    protected int $max_width = 200;
    protected int $max_height = 200;

    /**
     * Default constructor.
     */
    public function __construct()
    {
        parent::__construct($this->id);
    }

    /**
     * Gets the default picture to show, anyway
     *
     * @see Picture::getDefaultPicture()
     */
    protected function getDefaultPicture(): void
    {
        $now = new DateTime();
        $special = ''; //default logo

        // Halloween special logo
        $compare_date = new DateTime(date('Y') . '-10-31');
        $date_diff = $compare_date->diff($now);
        if ($date_diff->days == 0 || $date_diff->invert == 1 && $date_diff->days <= 30) {
            $special = '_halloween';
        }

        // Xmas special logo
        $compare_date = new DateTime(date('Y') . '-12-25');
        $date_diff = $compare_date->diff($now);
        if ($date_diff->days == 0 || $date_diff->invert == 1 && $date_diff->days <= 30) {
            $special = '_xmas';
        }

        $this->format = 'webp';
        $this->mime = 'image/webp';
        $this->custom = false;
        $this->setDefaultPath(
            Themes::assetPath(sprintf('images/galette%s.webp', $special))
        );
    }

    /**
     * Returns custom state
     */
    public function isCustom(): bool
    {
        return $this->custom;
    }
}
