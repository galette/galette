<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\CachedGettextLoader;
use Laminas\I18n\Exception\InvalidArgumentException;
use Laminas\I18n\Translator\Loader\Gettext;
use PHPUnit\Framework\TestCase;

use function Safe\copy;
use function Safe\filemtime;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

/**
 * Cached gettext loader tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CachedGettextLoaderTest extends TestCase
{
    private string $dir;
    private string $mo;

    /**
     * Copy a MO file aside
     */
    public function setUp(): void
    {
        $this->dir = GALETTE_DATA_PATH . 'gettextloader-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/cache', 0o755, recursive: true);
        $this->mo = $this->dir . '/galette.mo';
        copy(GALETTE_ROOT . 'lang/fr_FR.utf8/LC_MESSAGES/galette.mo', $this->mo);
    }

    /**
     * Remove test files
     */
    public function tearDown(): void
    {
        foreach ([...glob($this->dir . '/cache/*'), ...glob($this->dir . '/*.mo')] as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/cache');
        rmdir($this->dir);
    }

    /**
     * Cached translations are the ones of the MO file, plural rule included
     */
    public function testSameAsGettext(): void
    {
        $expected = (new Gettext())->load('fr_FR.utf8', $this->mo);
        $loader = new CachedGettextLoader($this->dir . '/cache');

        //first load decodes the MO file and writes the cache, second one reads it
        foreach (['written', 'read'] as $pass) {
            $loaded = $loader->load('fr_FR.utf8', $this->mo);
            $this->assertSame($expected->getArrayCopy(), $loaded->getArrayCopy(), $pass);
            $this->assertSame('Adhérents', $loaded['Members']);
            foreach ([0, 1, 2, 5, 21, 101] as $count) {
                $this->assertSame(
                    $expected->getPluralRule()->evaluate($count),
                    $loaded->getPluralRule()->evaluate($count),
                    $pass . ', ' . $count
                );
            }
            $this->assertCount(1, glob($this->dir . '/cache/*.php'));
            $this->assertSame([], glob($this->dir . '/cache/*.tmp'));
        }
    }

    /**
     * A MO file built again does not use the cache of the previous one
     */
    public function testChangedFile(): void
    {
        $loader = new CachedGettextLoader($this->dir . '/cache');
        $this->assertSame('Adhérents', $loader->load('fr_FR.utf8', $this->mo)['Members']);
        $previous = $loader->getCacheFile($this->mo);

        copy(GALETTE_ROOT . 'lang/de_DE.utf8/LC_MESSAGES/galette.mo', $this->mo);
        touch($this->mo, filemtime($this->mo) + 10);
        clearstatcache();

        $this->assertNotSame($previous, $loader->getCacheFile($this->mo));
        $this->assertSame('Mitglieder', $loader->load('de_DE.utf8', $this->mo)['Members']);
        $this->assertCount(2, glob($this->dir . '/cache/*.php'));
    }

    /**
     * A MO file that does not exist has no cache, and is reported by the Gettext loader
     */
    public function testMissingFile(): void
    {
        $loader = new CachedGettextLoader($this->dir . '/cache');
        $this->assertNull($loader->getCacheFile($this->dir . '/missing.mo'));

        $this->expectException(InvalidArgumentException::class);
        $loader->load('fr_FR.utf8', $this->dir . '/missing.mo');
    }

    /**
     * Translations are loaded even though the cache cannot be written
     */
    public function testUnwritableCache(): void
    {
        //a file where the cache directory is expected
        $loader = new CachedGettextLoader($this->mo);
        foreach (['first', 'second'] as $pass) {
            $this->assertSame('Adhérents', $loader->load('fr_FR.utf8', $this->mo)['Members'], $pass);
        }

        //reported; drained, for next tests not to find it
        global $galette_log_var;
        $this->assertStringContainsString('WARNING - Unable to cache translations of', (string)$galette_log_var);
        $galette_log_var = null;
    }
}
