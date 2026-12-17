<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Throwable;

use function Safe\file_get_contents;

/**
 * Secrets given by the hosting environment instead of being kept by Galette
 *
 * Optional. A secret is looked for in an environment variable, then in the file
 * another variable, suffixed with _FILE, gives the path of: this is how Docker
 * and systemd hand secrets over.
 *
 * A provided secret always wins over the one Galette holds.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class ProvidedSecret
{
    /** Database password */
    public const string DATABASE_PASSWORD = 'GALETTE_DB_PASSWORD';
    /** SMTP password */
    public const string SMTP_PASSWORD = 'GALETTE_SMTP_PASSWORD';

    /** Suffix of the variable giving the path of a file */
    private const string FILE_SUFFIX = '_FILE';

    /**
     * Is a secret provided? An empty variable provides nothing
     *
     * @param string $name Variable name
     */
    public static function isProvided(string $name): bool
    {
        return self::read($name) !== null || self::read($name . self::FILE_SUFFIX) !== null;
    }

    /**
     * Get a provided secret
     *
     * A file that cannot be read gives an empty secret, not null: falling back
     * on another one would hide the mistake.
     *
     * @param string $name Variable name
     *
     * @return ?string null when it is not provided
     */
    public static function get(string $name): ?string
    {
        $value = self::read($name);
        if ($value !== null) {
            return $value;
        }

        $file = self::read($name . self::FILE_SUFFIX);
        if ($file === null) {
            return null;
        }

        try {
            //editors and echo end files with a line break, not part of the secret
            return rtrim(file_get_contents($file), "\r\n");
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                sprintf('File %1$s given by %2$s cannot be read.', $file, $name . self::FILE_SUFFIX),
                Analog::ERROR
            );
            return '';
        }
    }

    /**
     * Read an environment variable
     *
     * @param string $name Variable name
     *
     * @return ?string null when it is missing or empty
     */
    private static function read(string $name): ?string
    {
        //$_ENV stays empty unless variables_order holds "E", getenv() does not
        $value = $_ENV[$name] ?? getenv($name);
        return is_string($value) && $value !== '' ? $value : null;
    }
}
