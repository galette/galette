<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use function Safe\hash_file;
use function Safe\imagecreatefromwebp;
use function Safe\imagepng;

/**
 * This class stores a logo for printing that could be different
 * from the default one.
 * If no print logo is found, we take the default Logo instead.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
*/
class PrintLogo extends Logo
{
    protected string|int $id = 'custom_print_logo';
    // Database wants a member id (integer), not a string.
    // Will be used to query the correct id
    protected int $db_id = 999999;

    /**
     * Default constructor
     *
     * @param ?Logo $logo Logo to fall back on, to not look it up again; built when missing
     */
    public function __construct(private readonly ?Logo $logo = null)
    {
        parent::__construct();
    }

    /**
     * Gets the default picture to show, anyway
     *
     * @see Logo::getDefaultPicture()
     */
    protected function getDefaultPicture(): void
    {
        //if we are here, we want to serve default logo
        $pic = $this->getLogo();
        $this->format = $pic->getFormat();
        $this->mime = $pic->getMime();
        //anyway, we have no custom print logo
        $this->custom = false;
        //do not use getPath(), it would throw on a missing logo; report it on use
        $this->setDefaultPath((string)$pic->getDefaultPath());
    }

    /**
     * Logo the print logo is built upon
     */
    protected function getLogo(): Logo
    {
        return $this->logo ?? new Logo();
    }

    /**
     * Returns current file full path
     *
     * @return string full file path
     */
    public function getPath(): string
    {
        $this->checkAvailable();
        if ($this->getFormat() !== 'webp') {
            return $this->file_path;
        }

        //TCPDF does not support background transparency for WEBP images, create a PNG version
        $this->format = 'png';
        $this->mime = 'image/png';
        //named after the contents of the logo, to be converted again once the logo has changed
        $converted_logo_path = sprintf(
            '%s/galette_printlogo_converted.%s.png',
            GALETTE_CACHE_DIR,
            hash_file('xxh128', $this->file_path)
        );
        if (!file_exists($converted_logo_path)) {
            $print_logo = imagecreatefromwebp($this->file_path);
            imagepng($print_logo, $converted_logo_path);
        }
        return $converted_logo_path;
    }
}
