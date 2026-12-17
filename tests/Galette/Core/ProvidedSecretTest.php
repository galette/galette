<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\ProvidedSecret;
use Galette\Tests\GaletteTestCase;

use function Safe\file_put_contents;
use function Safe\putenv;
use function Safe\unlink;

/**
 * Secrets provided by the environment tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ProvidedSecretTest extends GaletteTestCase
{
    private const string NAME = 'GALETTE_TEST_SECRET';

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        putenv(self::NAME);
        putenv(self::NAME . '_FILE');
        parent::tearDown();
    }

    /**
     * Nothing is provided, nor by an empty variable
     */
    public function testNotProvided(): void
    {
        $this->assertFalse(ProvidedSecret::isProvided(self::NAME));
        $this->assertNull(ProvidedSecret::get(self::NAME));

        putenv(self::NAME . '=');
        putenv(self::NAME . '_FILE=');
        $this->assertFalse(ProvidedSecret::isProvided(self::NAME));
        $this->assertNull(ProvidedSecret::get(self::NAME));
    }

    /**
     * From a file, then from the variable itself, which wins
     */
    public function testProvided(): void
    {
        $file = GALETTE_CACHE_DIR . 'provided-secret-' . uniqid();
        //only line breaks ending the file are dropped
        file_put_contents($file, " from file \n");
        try {
            putenv(self::NAME . '_FILE=' . $file);
            $this->assertTrue(ProvidedSecret::isProvided(self::NAME));
            $this->assertSame(' from file ', ProvidedSecret::get(self::NAME));

            putenv(self::NAME . '=from variable');
            $this->assertSame('from variable', ProvidedSecret::get(self::NAME));
        } finally {
            unlink($file);
        }
    }

    /**
     * An unreadable file is reported, it does not read as "not provided"
     */
    public function testUnreadableFile(): void
    {
        putenv(self::NAME . '_FILE=/nonexistent-' . uniqid());
        $this->assertTrue(ProvidedSecret::isProvided(self::NAME));
        $this->assertSame('', ProvidedSecret::get(self::NAME));
        $this->expectLogEntry(\Analog\Analog::ERROR, 'given by ' . self::NAME . '_FILE cannot be read');
    }
}
