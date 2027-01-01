<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Analog\Handler\LevelName;
use Analog\Handler\Variable;
use Galette\Core\CachedGettextLoader;
use Laminas\I18n\Exception\InvalidArgumentException;
use Laminas\I18n\Translator\Loader\Gettext;
use PHPUnit\Framework\TestCase;

use function Safe\file_put_contents;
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
     * Write a MO file: real translations may change at any time
     */
    public function setUp(): void
    {
        $this->dir = GALETTE_DATA_PATH . 'gettextloader-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/cache', 0o755, recursive: true);
        $this->mo = $this->dir . '/galette.mo';
        $this->writeMo($this->mo, [
            '' => "Content-Type: text/plain; charset=UTF-8\nPlural-Forms: nplurals=2; plural=(n > 1);\n",
            'Members' => 'Adhérents',
            "file\x00files" => "fichier\x00fichiers",
        ]);

        //logs where tests read them, whichever test ran before
        global $galette_log_var;
        $galette_log_var = null;
        Analog::handler(LevelName::init(Variable::init($galette_log_var)));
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
            $expected_rule = $expected->getPluralRule();
            $loaded_rule = $loaded->getPluralRule();
            $this->assertNotNull($expected_rule);
            $this->assertNotNull($loaded_rule);
            foreach ([0, 1, 2, 5, 21, 101] as $count) {
                $this->assertSame(
                    $expected_rule->evaluate($count),
                    $loaded_rule->evaluate($count),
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

        $this->writeMo($this->mo, [
            '' => "Content-Type: text/plain; charset=UTF-8\nPlural-Forms: nplurals=2; plural=(n != 1);\n",
            'Members' => 'Mitglieder',
        ]);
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

    /**
     * Translations are loaded from the MO file when the cache cannot be read
     */
    public function testUnreadableCache(): void
    {
        $loader = new CachedGettextLoader($this->dir . '/cache');
        $loader->load('fr_FR.utf8', $this->mo);
        $cache = $loader->getCacheFile($this->mo);
        $this->assertFileExists((string)$cache);
        file_put_contents((string)$cache, '<?php return "not translations";');

        $this->assertSame('Adhérents', $loader->load('fr_FR.utf8', $this->mo)['Members']);

        //reported; drained, for next tests not to find it
        global $galette_log_var;
        $this->assertStringContainsString('WARNING - Unable to read cached translations of', (string)$galette_log_var);
        $galette_log_var = null;
    }

    /**
     * Plural rule is cached wherever it is in the header
     */
    public function testPluralFormsFirstInHeader(): void
    {
        $this->writeMo($this->mo, [
            '' => "Plural-Forms: nplurals=2; plural=(n > 1);\nContent-Type: text/plain; charset=UTF-8\n",
            "file\x00files" => "fichier\x00fichiers",
        ]);

        $loader = new CachedGettextLoader($this->dir . '/cache');
        foreach (['written', 'read'] as $pass) {
            //(n > 1): zero is singular, as opposed to the default (n != 1)
            $rule = $loader->load('fr_FR.utf8', $this->mo)->getPluralRule();
            $this->assertNotNull($rule, $pass);
            $this->assertSame(0, $rule->evaluate(0), $pass);
        }
    }

    /**
     * Write a MO file
     *
     * @param string                $file     File to write
     * @param array<string, string> $messages Translations, per original string
     */
    private function writeMo(string $file, array $messages): void
    {
        $count = count($messages);
        $offset = 28 + 16 * $count;
        $originals = $translations = $strings = '';
        foreach (array_keys($messages) as $original) {
            $originals .= pack('VV', strlen((string)$original), $offset + strlen($strings));
            $strings .= $original . "\x00";
        }
        foreach ($messages as $translation) {
            $translations .= pack('VV', strlen($translation), $offset + strlen($strings));
            $strings .= $translation . "\x00";
        }
        file_put_contents(
            $file,
            pack('V7', 0x950412de, 0, $count, 28, 28 + 8 * $count, 0, $offset) . $originals . $translations . $strings
        );
    }
}
