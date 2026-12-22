<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\MakeTwigCache;
use Galette\Console\Command\TwigPotReferences as TwigPotReferencesCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\file;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\glob;
use function Safe\mkdir;
use function Safe\realpath;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * TwigPotReferences command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TwigPotReferences extends TestCase
{
    private string $lang_dir;

    /**
     * Compile templates, and create a directory for the POT file
     * at the same level as the core lang directory
     */
    public function setUp(): void
    {
        parent::setUp();
        $tester = new CommandTester(new MakeTwigCache(GALETTE_BASE_PATH));
        $tester->execute([]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        $this->lang_dir = realpath(GALETTE_BASE_PATH) . '/test-lang-' . uniqid();
        mkdir($this->lang_dir);
    }

    /**
     * Remove POT file directory
     */
    public function tearDown(): void
    {
        foreach (glob($this->lang_dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($this->lang_dir);
        parent::tearDown();
    }

    /**
     * Test references to compiled templates are rewritten, others are kept
     */
    public function testFixReferences(): void
    {
        //compiled lines depend on Twig version
        $id_line = $this->getCompiledLine('pages/saved_searches_list.html.twig', '_T("ID")');
        $date_line = $this->getCompiledLine('pages/saved_searches_list.html.twig', '_T("Creation date")');
        $next_date_line = $date_line + 1;

        $pot = $this->lang_dir . '/galette.pot';
        file_put_contents(
            $pot,
            <<<POT
                #: ../lib/Galette/IO/CsvIn.php:164 ../../tempcache/pages/saved_searches_list.html.twig:{$id_line}
                msgid "ID"
                msgstr ""

                #: ../../tempcache/pages/saved_searches_list.html.twig:{$date_line}
                #: ../../tempcache/pages/saved_searches_list.html.twig:{$next_date_line}
                msgid "Creation date"
                msgstr ""

                POT
        );

        $tester = new CommandTester(new TwigPotReferencesCommand(GALETTE_BASE_PATH));
        $tester->execute(['pot' => $pot]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        $this->assertSame(
            <<<'POT'
                #: ../lib/Galette/IO/CsvIn.php:164 ../templates/default/pages/saved_searches_list.html.twig:37
                msgid "ID"
                msgstr ""

                #: ../templates/default/pages/saved_searches_list.html.twig:40
                msgid "Creation date"
                msgstr ""

                POT,
            file_get_contents($pot)
        );
    }

    /**
     * Test templates overridden by a theme are compiled apart,
     * and their references point to the theme directory
     */
    public function testThemeOverrides(): void
    {
        $theme = 'test_' . uniqid();
        $theme_dir = GALETTE_ROOT . 'templates/' . $theme;
        mkdir($theme_dir . '/pages', recursive: true);
        try {
            file_put_contents(
                $theme_dir . '/pages/saved_searches_list.html.twig',
                "{% extends 'page.html.twig' %}\n{% block content %}\n{{ _T(\"Overridden list\") }}\n{% endblock %}\n"
            );

            $tester = new CommandTester(new MakeTwigCache(GALETTE_BASE_PATH));
            $tester->execute([]);
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

            $compiled = '_themes/' . $theme . '/pages/saved_searches_list.html.twig';
            $this->assertFileExists(GALETTE_BASE_PATH . '../tempcache/' . $compiled);
            //base templates are not compiled again with the theme
            $this->assertFileDoesNotExist(GALETTE_BASE_PATH . '../tempcache/_themes/' . $theme . '/page.html.twig');

            $line = $this->getCompiledLine($compiled, '_T("Overridden list")');
            $pot = $this->lang_dir . '/galette.pot';
            file_put_contents(
                $pot,
                <<<POT
                    #: ../../tempcache/{$compiled}:{$line}
                    msgid "Overridden list"
                    msgstr ""

                    POT
            );

            $tester = new CommandTester(new TwigPotReferencesCommand(GALETTE_BASE_PATH));
            $tester->execute(['pot' => $pot]);
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

            $this->assertSame(
                <<<POT
                    #: ../templates/{$theme}/pages/saved_searches_list.html.twig:3
                    msgid "Overridden list"
                    msgstr ""

                    POT,
                file_get_contents($pot)
            );
        } finally {
            unlink($theme_dir . '/pages/saved_searches_list.html.twig');
            rmdir($theme_dir . '/pages');
            rmdir($theme_dir);
        }
    }

    /**
     * Test empty override directories are skipped, and numeric theme names handled
     */
    public function testEmptyAndNumericOverrides(): void
    {
        $empty_dir = GALETTE_ROOT . 'templates/test_empty_' . uniqid();
        $numeric = (string)random_int(100000, 999999);
        $numeric_dir = GALETTE_ROOT . 'templates/' . $numeric;
        mkdir($empty_dir);
        mkdir($numeric_dir);
        try {
            file_put_contents($numeric_dir . '/page.html.twig', "{{ _T(\"Numeric theme\") }}\n");

            $tester = new CommandTester(new MakeTwigCache(GALETTE_BASE_PATH));
            $tester->execute([]);
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
            $this->assertFileExists(GALETTE_BASE_PATH . '../tempcache/_themes/' . $numeric . '/page.html.twig');
            $this->assertDirectoryDoesNotExist(GALETTE_BASE_PATH . '../tempcache/_themes/' . basename($empty_dir));

            $compiled = '_themes/' . $numeric . '/page.html.twig';
            $line = $this->getCompiledLine($compiled, '_T("Numeric theme")');
            $pot = $this->lang_dir . '/galette.pot';
            file_put_contents(
                $pot,
                "#: ../../tempcache/{$compiled}:{$line}\nmsgid \"Numeric theme\"\nmsgstr \"\"\n"
            );
            $tester = new CommandTester(new TwigPotReferencesCommand(GALETTE_BASE_PATH));
            $tester->execute(['pot' => $pot]);
            $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
            $this->assertStringContainsString(
                "#: ../templates/{$numeric}/page.html.twig:1\n",
                file_get_contents($pot)
            );
        } finally {
            unlink($numeric_dir . '/page.html.twig');
            rmdir($numeric_dir);
            rmdir($empty_dir);
        }
    }

    /**
     * Get line of compiled template where a string is output
     *
     * @param string $template Template path, relative to the cache directory
     * @param string $search   String to look for
     */
    private function getCompiledLine(string $template, string $search): int
    {
        $compiled = file(GALETTE_BASE_PATH . '../tempcache/' . $template);
        foreach ($compiled as $index => $line) {
            if (str_contains($line, 'yield') && str_contains($line, $search)) {
                return $index + 1;
            }
        }
        $this->fail(sprintf('"%s" not found in compiled template "%s"', $search, $template));
    }
}
