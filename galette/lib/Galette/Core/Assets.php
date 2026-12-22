<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use function Safe\filemtime;
use function Safe\filesize;

/**
 * Public files of the core (scripts and stylesheets)
 *
 * Their addresses change along with the files, so browsers never keep using
 * the ones they cached from a former version.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Assets
{
    /**
     * Get path of a core public file, relative to Galette base URL
     *
     * @param string $asset File path, relative to the assets directory (js/jquery.min.js)
     */
    public static function url(string $asset): string
    {
        $path = 'assets/' . ltrim($asset, '/');
        return $path . self::version(GALETTE_ROOT . 'webroot/' . $path);
    }

    /**
     * Get the query string to add to the address of a public file; empty if
     * the file does not exist
     *
     * Galette version is part of it: files of a release may all have the same
     * modification time.
     *
     * @param string $file File path
     */
    public static function version(string $file): string
    {
        if (!is_file($file)) {
            return '';
        }
        $state = implode('|', [GALETTE_VERSION, filemtime($file), filesize($file)]);
        return '?v=' . substr(hash('xxh128', $state), 0, 10);
    }
}
