<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\CompileLocales;
use Galette\Console\Command\ExtractStrings;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\preg_replace;
use function Safe\realpath;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * ExtractStrings command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ExtractStringsTest extends TestCase
{
    private string $plugin;
    private string $plugin_dir;
    /** @var list<string> */
    private array $directories = [];

    /**
     * Create a plugin with translatable strings, next to real ones:
     * templates are compiled from there
     */
    public function setUp(): void
    {
        parent::setUp();
        foreach (['xgettext', 'msginit'] as $tool) {
            if (CompileLocales::findBinary($tool) === null) {
                $this->markTestSkipped($tool . ' is not available');
            }
        }

        $this->plugin = 'plugin-extract-' . uniqid();
        $this->plugin_dir = realpath(GALETTE_BASE_PATH) . '/plugins/' . $this->plugin;
        $this->directories[] = $this->plugin_dir;
        mkdir($this->plugin_dir . '/lang', 0o755, recursive: true);
        mkdir($this->plugin_dir . '/lib/GaletteExtract', 0o755, recursive: true);
        mkdir($this->plugin_dir . '/templates/default', 0o755, recursive: true);

        file_put_contents(
            $this->plugin_dir . '/_define.php',
            <<<'PHP'
                <?php

                return new \Galette\Core\Plugins\PluginDefinition(
                    name: 'Extract',
                    desc: 'Extraction test',
                    author: 'Galette',
                    version: '1.0.0',
                    route: 'extract'
                );

                PHP
        );
        file_put_contents(
            $this->plugin_dir . '/lib/GaletteExtract/Sample.php',
            <<<'PHP'
                <?php

                //TRANS: %1$s is the name of a member
                $one = sprintf(_T('Hello %1$s', 'extract'), 'you');
                $two = _Tn('%1$d apple', '%1$d apples', 2, 'extract');
                $core = _T('Not a string of the plugin');
                $raw = _T('Not translated twice', 'extract', false);
                $raws = _Tn('%1$d raw pear', '%1$d raw pears', 2, 'extract', false);
                $context = _Tx('fruit', 'Raw date', 'extract', false);
                $contexts = _Tnx('fruit', '%1$d raw date', '%1$d raw dates', 2, 'extract', false);

                PHP
        );
        file_put_contents(
            $this->plugin_dir . '/templates/default/sample.html.twig',
            <<<'TWIG'
                <p>
                    {{ _T('From a template', 'extract') }}
                </p>

                TWIG
        );
    }

    /**
     * Remove created directories
     */
    public function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($directory);
        }
        parent::tearDown();
    }

    /**
     * Test strings of a plugin are extracted from PHP files and templates
     */
    public function testExtractPlugin(): void
    {
        $tester = new CommandTester(new ExtractStrings(GALETTE_BASE_PATH));
        $tester->execute(['plugin' => $this->plugin]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        //domain is the route, as there was no POT file
        $this->assertStringContainsString('extract: 7 message(s), changed', $tester->getDisplay());

        $pot = $this->plugin_dir . '/lang/extract.pot';
        $en_us = $this->plugin_dir . '/lang/extract_en_US.po';
        $this->assertFileExists($pot);
        $this->assertFileExists($en_us);

        $content = file_get_contents($pot);
        $this->assertStringContainsString(
            <<<'POT'
                #. TRANS: %1$s is the name of a member
                #: ../lib/GaletteExtract/Sample.php:4
                #, php-format
                msgid "Hello %1$s"
                msgstr ""
                POT,
            $content
        );
        $this->assertStringContainsString(
            <<<'POT'
                #: ../lib/GaletteExtract/Sample.php:5
                #, php-format
                msgid "%1$d apple"
                msgid_plural "%1$d apples"
                POT,
            $content
        );
        //calls with the "nt" flag
        foreach (
            [
                'msgid "Not translated twice"',
                'msgid_plural "%1$d raw pears"',
                "msgctxt \"fruit\"\nmsgid \"Raw date\"",
                "msgctxt \"fruit\"\nmsgid \"%1\$d raw date\"\nmsgid_plural \"%1\$d raw dates\"",
            ] as $expected
        ) {
            $this->assertStringContainsString($expected, $content);
        }
        //reference is the template, not the compiled one
        $this->assertStringContainsString(
            <<<'POT'
                #: ../templates/default/sample.html.twig:2
                msgid "From a template"
                msgstr ""
                POT,
            $content
        );
        $this->assertStringNotContainsString('Not a string of the plugin', $content);
        $this->assertStringContainsString('Report-Msgid-Bugs-To: translations@galette.eu', $content);

        $translated = file_get_contents($en_us);
        $this->assertStringContainsString('charset=UTF-8', $translated);
        //whatever the name of the directory Galette is in
        $this->assertStringContainsString('# English translations for PACKAGE package.', $translated);
        $this->assertStringContainsString('"Project-Id-Version: PACKAGE VERSION\n"', $translated);
        $this->assertStringContainsString(
            <<<'PO'
                msgid "From a template"
                msgstr "From a template"
                PO,
            $translated
        );

        //nothing but the creation date would change: files are left as they are
        $dated = preg_replace('/^"POT-Creation-Date: .*$/m', '"POT-Creation-Date: 2020-01-01 00:00+0000\n"', $content);
        $this->assertNotSame($content, $dated);
        file_put_contents($pot, $dated);
        $tester->execute(['plugin' => $this->plugin]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('extract: 7 message(s), unchanged', $tester->getDisplay());
        $this->assertSame($dated, file_get_contents($pot));
        $this->assertSame($translated, file_get_contents($en_us));

        //a new string; en_US is created again, not merged
        file_put_contents($en_us, str_replace('msgstr "From a template"', 'msgstr "Changed"', $translated));
        file_put_contents(
            $this->plugin_dir . '/templates/default/other.html.twig',
            "{{ _T('From another template', 'extract') }}\n"
        );
        $tester->execute(['plugin' => $this->plugin]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('extract: 8 message(s), changed', $tester->getDisplay());
        $this->assertStringContainsString('msgid "From another template"', file_get_contents($pot));
        $this->assertStringNotContainsString('2020-01-01', file_get_contents($pot));
        $this->assertStringContainsString('msgstr "From another template"', file_get_contents($en_us));
        $this->assertStringNotContainsString('msgstr "Changed"', file_get_contents($en_us));
    }

    /**
     * Test domain is the name of the POT file when there is one
     */
    public function testDomainFromPot(): void
    {
        file_put_contents($this->plugin_dir . '/lang/another.pot', '');
        $tester = new CommandTester(new ExtractStrings(GALETTE_BASE_PATH));
        $tester->execute(['plugin' => $this->plugin]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('another: 7 message(s), changed', $tester->getDisplay());
        $this->assertFileExists($this->plugin_dir . '/lang/another_en_US.po');
        $this->assertFileDoesNotExist($this->plugin_dir . '/lang/extract.pot');
    }

    /**
     * Test a plugin without templates is extracted from its PHP files only
     */
    public function testPluginWithoutTemplates(): void
    {
        unlink($this->plugin_dir . '/templates/default/sample.html.twig');
        rmdir($this->plugin_dir . '/templates/default');
        rmdir($this->plugin_dir . '/templates');
        //left by a former extraction, when the plugin had templates
        mkdir($this->plugin_dir . '/tempcache');
        file_put_contents(
            $this->plugin_dir . '/tempcache/old.html.twig',
            "<?php\necho _T('From a former template', 'extract');\n"
        );

        $tester = new CommandTester(new ExtractStrings(GALETTE_BASE_PATH));
        $tester->execute(['plugin' => $this->plugin]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('extract: 6 message(s), changed', $tester->getDisplay());

        $content = file_get_contents($this->plugin_dir . '/lang/extract.pot');
        $this->assertStringContainsString('msgid "Hello %1$s"', $content);
        $this->assertStringNotContainsString('From a former template', $content);
        $this->assertFileExists($this->plugin_dir . '/lang/extract_en_US.po');
    }

    /**
     * Test files are left as they were when extraction fails
     */
    public function testFailureKeepsFiles(): void
    {
        $pot = $this->plugin_dir . '/lang/extract.pot';
        file_put_contents($pot, 'previous content');
        //templates cannot be compiled
        file_put_contents($this->plugin_dir . '/templates/default/broken.html.twig', '{% if %}');

        $tester = new CommandTester(new ExtractStrings(GALETTE_BASE_PATH));
        try {
            $tester->execute(['plugin' => $this->plugin]);
            $this->fail('Extraction should have failed');
        } catch (\Twig\Error\SyntaxError) {
            $this->assertSame('previous content', file_get_contents($pot));
            $this->assertFileDoesNotExist($this->plugin_dir . '/lang/extract_en_US.po');
        }
    }

    /**
     * Test a failing target does not prevent others to be extracted
     */
    public function testAll(): void
    {
        //templates are always read from the real directories: core ones are compiled, but
        //sources come from this root; its plugin does not exist there, and fails
        $root = sys_get_temp_dir() . '/galette-extract-' . uniqid();
        $this->directories[] = $root;
        mkdir($root . '/lang', 0o755, recursive: true);
        mkdir($root . '/plugins/plugin-missing-' . uniqid() . '/lang', 0o755, recursive: true);
        mkdir($root . '/plugins/plugin-nopot/lang', 0o755, recursive: true);
        $missing = basename(dirname(glob($root . '/plugins/plugin-missing-*/lang')[0]));
        file_put_contents($root . '/plugins/' . $missing . '/lang/missing.pot', '');
        mkdir($root . '/plugins/' . $missing . '/templates/default', 0o755, recursive: true);
        file_put_contents($root . '/plugins/' . $missing . '/templates/default/sample.html.twig', '');
        file_put_contents($root . '/index.php', "<?php\n//TRANS: a comment\necho _T('A core string');\n");

        $tester = new CommandTester(new ExtractStrings($root));
        $tester->execute(['--all' => true]);
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('galette: 1 message(s), changed', $display);
        $this->assertStringContainsString('[ERROR] ' . $missing, $display);
        //plugins without a POT file are left alone
        $this->assertStringNotContainsString('nopot', $display);

        $this->assertStringContainsString(
            <<<'POT'
                #. TRANS: a comment
                #: ../index.php:3
                msgid "A core string"
                POT,
            file_get_contents($root . '/lang/galette.pot')
        );
        $this->assertFileExists($root . '/lang/galette_en_US.po');
    }

    /**
     * Test invalid calls
     */
    public function testInvalidCalls(): void
    {
        $tester = new CommandTester(new ExtractStrings(GALETTE_BASE_PATH));
        try {
            $tester->execute(['plugin' => $this->plugin, '--all' => true]);
            $this->fail('A plugin and --all should not be accepted');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('A plugin cannot be specified along with --all.', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unable to find lang directory');
        $tester->execute(['plugin' => 'plugin-does-not-exist']);
    }
}
