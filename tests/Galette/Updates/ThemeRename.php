<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Core\Preferences;
use Galette\Core\Themes;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\unlink;

/**
 * Default theme renaming (1.40 upgrade script)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ThemeRename extends GaletteTestCase
{
    private string $themes_path;
    private AbstractUpdater $updater;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->themes_path = sys_get_temp_dir() . '/galette-themes-' . uniqid() . '/';
        mkdir($this->themes_path . 'classic', recursive: true);

        include_once GALETTE_BASE_PATH . 'install/scripts/upgrade-to-1.40.php';
        $this->updater = new \Galette\Updates\UpgradeTo140();
        $zdb = new \ReflectionProperty($this->updater, 'zdb');
        $zdb->setValue($this->updater, $this->zdb);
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
            array_filter($this->updater->getReport(), static fn(array $entry): bool => $entry['type'] === $type),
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

        (new \ReflectionMethod($this->updater, 'keepTheme'))->invoke($this->updater);

        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_theme']);
        $this->assertSame(Themes::BASE, self::notNull($this->zdb->execute($select)->current())->val_pref);
    }

    /**
     * Copy local files
     */
    private function keepLocalFiles(): void
    {
        (new \ReflectionMethod($this->updater, 'keepLocalFiles'))->invoke($this->updater, $this->themes_path);
    }

    /**
     * Test local files are copied, without overwriting existing ones
     */
    public function testLocalFiles(): void
    {
        mkdir($this->themes_path . 'default');
        file_put_contents($this->themes_path . 'default/galette_local.css', 'former');
        file_put_contents($this->themes_path . 'default/galette_print_local.css', 'former print');
        file_put_contents($this->themes_path . 'classic/galette_print_local.css', 'new print');
        file_put_contents($this->themes_path . 'default/tracking.js', '');

        $this->keepLocalFiles();

        $this->assertSame('former', file_get_contents($this->themes_path . 'classic/galette_local.css'));
        $this->assertSame('new print', file_get_contents($this->themes_path . 'classic/galette_print_local.css'));
        $this->assertSame(
            ['galette_local.css has been copied to themes/classic/.'],
            $this->getMessages(AbstractUpdater::REPORT_SUCCESS)
        );
        $warnings = $this->getMessages(AbstractUpdater::REPORT_WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('tracking.js is still used from themes/default/', $warnings[0]);
    }

    /**
     * Test nothing is said when there was no local file
     */
    public function testNoLocalFile(): void
    {
        mkdir($this->themes_path . 'default');
        $this->keepLocalFiles();
        $this->assertSame([], $this->updater->getReport());
    }

    /**
     * Test the administrator is warned when former files are not there
     */
    public function testNoFormerDirectory(): void
    {
        $this->keepLocalFiles();
        $warnings = $this->getMessages(AbstractUpdater::REPORT_WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('If you had added galette_local.css', $warnings[0]);
    }

    /**
     * Test the administrator is warned when files cannot be copied
     */
    public function testCopyFailure(): void
    {
        mkdir($this->themes_path . 'default');
        file_put_contents($this->themes_path . 'default/galette_local.css', 'former');
        rmdir($this->themes_path . 'classic');

        $this->keepLocalFiles();

        $warnings = $this->getMessages(AbstractUpdater::REPORT_WARNING);
        $this->assertCount(1, $warnings);
        $this->assertStringStartsWith('galette_local.css cannot be copied', $warnings[0]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'galette_local.css cannot be copied');
    }
}
