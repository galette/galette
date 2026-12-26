<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Util;

use Galette\Core\I18n;
use Galette\Util\Filesize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Filesize tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FilesizeTest extends TestCase
{
    /**
     * Sizes in bytes, and how they read in English
     *
     * @return array<int, array<int, int|string>>
     */
    public static function bytesProvider(): array
    {
        return [
            [0, '0 bytes'],
            [1, '1 byte'],
            [1023, '1,023 bytes'],
            [1024, '1 kB'],
            [1536, '1.5 kB'],
            [1024 * 1024 - 1, '1,024 kB'],
            [1024 * 1024, '1 MB'],
            [2048 * 1024, '2 MB'],
            [1024 * 1024 * 1024, '1 GB'],
            [5 * 1024 * 1024 * 1024, '5 GB'],
        ];
    }

    /**
     * Test size from bytes
     *
     * @param int    $bytes    Size in bytes
     * @param string $expected Expected text
     */
    #[DataProvider('bytesProvider')]
    public function testFromBytes(int $bytes, string $expected): void
    {
        $this->assertSame($expected, Filesize::fromBytes($bytes, 'en_US'));
    }

    /**
     * Units and numbers follow the locale
     */
    public function testLocalized(): void
    {
        $this->assertSame("1\u{202F}023\u{A0}octets", Filesize::fromBytes(1023, 'fr_FR'));
        $this->assertSame("1,5\u{202F}ko", Filesize::fromBytes(1536, 'fr_FR.utf8'));
        $this->assertSame("5\u{202F}Go", Filesize::fromBytes(5 * 1024 * 1024 * 1024, 'fr_FR'));
        $this->assertSame('2,5 MB', Filesize::fromKilobytes(2560, 'de_DE'));
    }

    /**
     * The current Galette language is used, whatever the system locale is
     *
     * On Windows, LC_MESSAGES does not exist and locales have other names.
     */
    public function testDefaultLocale(): void
    {
        global $i18n;

        $previous_i18n = $i18n;
        $previous_locale = setlocale(LC_ALL, '0');
        $this->assertIsString($previous_locale);
        try {
            setlocale(LC_ALL, 'C');

            $i18n = new I18n('fr_FR');
            $this->assertSame("1,5\u{202F}ko", Filesize::fromBytes(1536));

            $i18n = new I18n('en_US');
            $this->assertSame('1.5 kB', Filesize::fromBytes(1536));
        } finally {
            $i18n = $previous_i18n;
            setlocale(LC_ALL, $previous_locale);
        }
    }

    /**
     * English is used when no language is set
     */
    public function testNoLanguage(): void
    {
        global $i18n;

        $previous = $i18n;
        try {
            $i18n = null;
            $this->assertSame('1.5 kB', Filesize::fromBytes(1536));
        } finally {
            $i18n = $previous;
        }
    }

    /**
     * A limit is stored in kilobytes, and reads in the unit that fits
     */
    public function testFromKilobytes(): void
    {
        $this->assertSame('1 kB', Filesize::fromKilobytes(1, 'en_US'));
        $this->assertSame('42 kB', Filesize::fromKilobytes(42, 'en_US'));
        $this->assertSame('1 MB', Filesize::fromKilobytes(1024, 'en_US'));
        $this->assertSame('2 MB', Filesize::fromKilobytes(2048, 'en_US'));
        $this->assertSame('8 MB', Filesize::fromKilobytes(8192, 'en_US'));
        $this->assertSame('1 GB', Filesize::fromKilobytes(1024 * 1024, 'en_US'));
    }
}
