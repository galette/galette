<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Util;

use Galette\Core\I18n;
use MessageFormatter;

/**
 * File sizes, written the way a reader takes them in
 *
 * One formatter for the whole application: the size an import file shows, the
 * one an upload error names, and the one a form announces before the upload.
 * A limit is stored in kilobytes and a file is measured in bytes, so both are
 * offered rather than left to each caller to convert - and to get wrong.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Filesize
{
    /** Bytes in a kilobyte */
    public const int KILOBYTE = 1024;

    /**
     * Human readable size, from a number of bytes
     *
     * Units and numbers are written the way the locale does.
     *
     * @param int|float $bytes  Size in bytes
     * @param ?string   $locale Locale; defaults to the one Galette set
     */
    public static function fromBytes(int|float $bytes, ?string $locale = null): string
    {
        [$value, $unit] = match (true) {
            $bytes >= self::KILOBYTE ** 3 => [round($bytes / self::KILOBYTE ** 3, 2), 'gigabyte'],
            $bytes >= self::KILOBYTE ** 2 => [round($bytes / self::KILOBYTE ** 2, 2), 'megabyte'],
            $bytes >= self::KILOBYTE => [round($bytes / self::KILOBYTE, 2), 'kilobyte'],
            default => [(int)$bytes, 'byte'],
        };
        //a short "B" would be cryptic, bytes are spelled out
        $width = $unit === 'byte' ? 'unit-width-full-name' : 'unit-width-short';

        $formatted = MessageFormatter::formatMessage(
            $locale ?? self::getLocale(),
            '{0,number,::unit/' . $unit . ' ' . $width . ' .##}',
            [$value]
        );
        return $formatted === false ? $value . ' ' . $unit : $formatted;
    }

    /**
     * Locale of the current Galette language
     *
     * The POSIX locale is not reliable here: PHP has no LC_MESSAGES on Windows,
     * locale names differ there, and the locale may not be installed at all.
     */
    private static function getLocale(): string
    {
        global $i18n;

        return $i18n instanceof I18n ? $i18n->getID() : I18n::DEFAULT_LANG;
    }

    /**
     * Human readable size, from a number of kilobytes
     *
     * That is the unit the upload size preferences are expressed in.
     *
     * @param int|float $kilobytes Size in kilobytes
     * @param ?string   $locale    Locale; defaults to the one Galette set
     */
    public static function fromKilobytes(int|float $kilobytes, ?string $locale = null): string
    {
        return self::fromBytes($kilobytes * self::KILOBYTE, $locale);
    }
}
