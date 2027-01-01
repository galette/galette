<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Core\Db\Migrations\Report;
use Galette\Core\Preferences;
use Galette\Core\Themes;
use Galette\Migrations\Version202612281050;
use Galette\Tests\GaletteTestCase;
use Galette\Tests\MigrationHelper;
use Galette\Updater\AbstractUpdater;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Default theme renaming (2.0 migration)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ThemeRename extends GaletteTestCase
{
    use MigrationHelper;

    private string $themes_path;
    private string $local_path;
    private Report $report;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->themes_path = sys_get_temp_dir() . '/galette-themes-' . uniqid() . '/';
        mkdir($this->themes_path . 'classic', recursive: true);
        $this->local_path = $this->themes_path . 'config-local/';
        $this->report = new Report();
    }

    /**
     * Remove created files
     */
    public function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->themes_path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->themes_path);
        parent::tearDown();
    }

    /**
     * Get report messages of a type
     *
     * @param int $type Report entry type
     *
     * @return array<string>
     */
    private function getMessages(int $type): array
    {
        return array_column(
            array_filter($this->report->getEntries(), static fn(array $entry): bool => $entry['type'] === $type),
            'message'
        );
    }

    /**
     * Test an updated instance uses the classic theme
     */
    public function testTheme(): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => 'default'])->where(['nom_pref' => 'pref_theme']);
        $this->zdb->execute($update);

        $this->migrate(Version202612281050::class, 'renameTheme', $this->themes_path, $this->local_path);

        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_theme']);
        $this->assertSame(Themes::BASE, self::notNull($this->zdb->execute($select)->current())->val_pref);
    }

    /**
     * Copy local files
     */
    private function keepLocalFiles(): void
    {
        $this->report = $this->migrate(Version202612281050::class, 'keepLocalFiles', $this->themes_path, $this->local_path);
    }

    /**
     * Test local files are copied, without overwriting existing ones
     */
    public function testLocalFiles(): void
    {
        mkdir($this->themes_path . 'default');
        file_put_contents($this->themes_path . 'default/galette_local.css', 'former');
        file_put_contents($this->themes_path . 'default/galette_print_local.css', 'former print');
        file_put_contents($this->themes_path . 'default/tracking.js', 'former script');
        mkdir($this->local_path);
        file_put_contents($this->local_path . 'galette_print_local.classic.css', 'new print');

        $this->keepLocalFiles();

        $this->assertSame('former', file_get_contents($this->local_path . 'galette_local.classic.css'));
        $this->assertSame('new print', file_get_contents($this->local_path . 'galette_print_local.classic.css'));
        $this->assertSame('former script', file_get_contents($this->local_path . 'tracking.js'));
        $this->assertSame(
            [
                'webroot/themes/default/galette_local.css has been copied to config/local/galette_local.classic.css.',
                'webroot/themes/default/tracking.js has been copied to config/local/tracking.js.',
            ],
            $this->getMessages(AbstractUpdater::REPORT_SUCCESS)
        );
        $this->assertSame([], $this->getMessages(AbstractUpdater::REPORT_WARNING));
    }

    /**
     * Stylesheets, and whether they use files from a relative address
     *
     * @return array<string, array{string, bool}>
     */
    public static function stylesheetsProvider(): array
    {
        return [
            'relative' => ['a { background: url(images/logo.png); }', true],
            'quoted' => ['a { background: url( "../logo.png" ); }', true],
            'import' => ['@import "other.css";', true],
            'absolute path' => ["a { background: url('/logo.png'); }", false],
            'address' => ['a { background: url( https://example.org/logo.png); }', false],
            'data' => ['a { background: url("data:image/png;base64,AAAA"); }', false],
            'none' => ['a { color: red; }', false],
        ];
    }

    /**
     * Test the administrator is warned when a stylesheet uses files that are not copied
     *
     * @param string $css      Stylesheet
     * @param bool   $relative Is there a relative address?
     */
    #[DataProvider('stylesheetsProvider')]
    public function testRelativeAddresses(string $css, bool $relative): void
    {
        mkdir($this->themes_path . 'default');
        file_put_contents($this->themes_path . 'default/galette_local.css', $css);

        $this->keepLocalFiles();

        $this->assertSame($css, file_get_contents($this->local_path . 'galette_local.classic.css'));
        $warnings = $this->getMessages(AbstractUpdater::REPORT_WARNING);
        $this->assertCount($relative ? 1 : 0, $warnings);
        if ($relative) {
            $this->assertStringStartsWith('config/local/galette_local.classic.css uses images', $warnings[0]);
        }
    }

    /**
     * Test nothing is said when there was no local file, or no former directory at all
     */
    public function testNoLocalFile(): void
    {
        $this->keepLocalFiles();
        $this->assertSame([], $this->report->getEntries());

        mkdir($this->themes_path . 'default');
        $this->keepLocalFiles();
        $this->assertSame([], $this->report->getEntries());
        $this->assertDirectoryDoesNotExist($this->local_path);
    }

    /**
     * Test the administrator is warned when files cannot be copied
     */
    public function testCopyFailure(): void
    {
        mkdir($this->themes_path . 'default');
        file_put_contents($this->themes_path . 'default/galette_local.css', 'former');
        //the directory cannot be created
        $this->local_path = $this->themes_path . 'missing/local/';

        $this->keepLocalFiles();

        $warnings = $this->getMessages(AbstractUpdater::REPORT_WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('webroot/themes/default/galette_local.css cannot be copied', $warnings[0]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'galette_local.css cannot be copied');
    }
}
