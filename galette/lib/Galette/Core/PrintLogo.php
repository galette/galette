<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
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
     * Is the logo converted to be printed?
     *
     * TCPDF does not support background transparency for WEBP images: a PNG version is used.
     */
    private function isConverted(): bool
    {
        return $this->format === 'webp';
    }

    /**
     * Returns format of the file getPath() gives
     */
    public function getFormat(): string
    {
        return $this->isConverted() ? 'png' : parent::getFormat();
    }

    /**
     * Returns mime type of the file getPath() gives
     */
    public function getMime(): string
    {
        return $this->isConverted() ? 'image/png' : parent::getMime();
    }

    /**
     * Returns full path of the logo, at the requested size
     *
     * @param PictureSize $size Requested size; the stored logo by default
     *
     * @return string full file path
     */
    public function getPath(PictureSize $size = PictureSize::Full): string
    {
        $this->checkAvailable();
        //without a print logo of its own, smaller versions are the ones of the logo it is built upon
        $path = $this->has_picture || $size === PictureSize::Full
            ? parent::getPath($size)
            : $this->getLogo()->getPath($size);
        if (!$this->isConverted()) {
            return $path;
        }

        //named after the contents of the logo, to be converted again once the logo has changed
        $converted_logo_path = sprintf(
            '%s/galette_printlogo_converted.%s.png',
            GALETTE_CACHE_DIR,
            hash_file('xxh128', $path)
        );
        if (!file_exists($converted_logo_path)) {
            $print_logo = imagecreatefromwebp($path);
            imagepng($print_logo, $converted_logo_path);
        }
        return $converted_logo_path;
    }
}
