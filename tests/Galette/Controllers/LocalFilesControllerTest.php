<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\LocalFiles;
use Galette\Core\Themes;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rmdir;
use function Safe\symlink;
use function Safe\unlink;

/**
 * Local files tests: which ones are used, and how they are served
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LocalFilesControllerTest extends GaletteRoutingTestCase
{
    private string $directory;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->directory = GALETTE_CONFIG_PATH . LocalFiles::DIRECTORY;
        mkdir($this->directory . 'images', recursive: true);
    }

    /**
     * Remove created files
     */
    public function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
        Themes::setPreview(theme: null);
        parent::tearDown();
    }

    /**
     * Test nothing is found when the administrator added no file
     */
    public function testNoFile(): void
    {
        $this->assertSame([], LocalFiles::getStylesheets());
        $this->assertNull(LocalFiles::getTrackingScript());
    }

    /**
     * Test stylesheets and script are found, those of the current theme only
     */
    public function testFiles(): void
    {
        $current = Themes::current();
        $other = $current === Themes::BASE ? Themes::DEFAULT : Themes::BASE;
        foreach (['', '.' . $current, '.' . $other] as $theme) {
            file_put_contents($this->directory . 'galette_local' . $theme . '.css', '');
            file_put_contents($this->directory . 'galette_print_local' . $theme . '.css', '');
        }
        file_put_contents($this->directory . 'tracking.js', '');

        $expected = static fn(string $theme): array => [
            ['galette_local.css', false],
            ["galette_local.$theme.css", false],
            ['galette_print_local.css', true],
            ["galette_print_local.$theme.css", true],
        ];
        $files = static fn(): array => array_map(
            static fn(array $stylesheet): array => [$stylesheet['file'], $stylesheet['print']],
            LocalFiles::getStylesheets()
        );
        $this->assertSame($expected($current), $files());
        $this->assertSame('tracking.js', LocalFiles::getTrackingScript()['file'] ?? null);
        $this->assertStringStartsWith('?v=', LocalFiles::getStylesheets()[0]['version']);

        //a previewed theme comes with its own files
        Themes::setPreview($other);
        $this->assertSame($expected($other), $files());
    }

    /**
     * Test pages link to local files, stylesheets being the last ones
     */
    public function testPage(): void
    {
        file_put_contents($this->directory . 'galette_local.css', '');
        file_put_contents($this->directory . 'galette_print_local.css', '');
        file_put_contents($this->directory . 'tracking.js', '');

        $body = (string)$this->app->handle($this->createRequest('login'))->getBody();
        $this->assertMatchesRegularExpression('~href="/local/galette_local\.css\?v=\w+" />~', $body);
        $this->assertMatchesRegularExpression('~href="/local/galette_print_local\.css\?v=\w+" media="print" />~', $body);
        $this->assertMatchesRegularExpression('~src="/local/tracking\.js\?v=\w+"~', $body);
        $this->assertStringNotContainsString('rel="stylesheet"', explode('/local/galette_print_local.css', $body)[1]);
    }

    /**
     * Test files are served, and kept by browsers
     */
    public function testServed(): void
    {
        file_put_contents($this->directory . 'galette_local.css', 'body {}');
        file_put_contents($this->directory . 'images/logo.png', 'image');

        $request = $this->createRequest('localFile', ['path' => 'galette_local.css']);
        $response = $this->app->handle($request->withQueryParams(['v' => 'abc']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('body {}', (string)$response->getBody());
        $this->assertSame('text/css', $response->getHeaderLine('Content-Type'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        $this->assertSame('private, max-age=31536000', $response->getHeaderLine('Cache-Control'));

        $response = $this->app->handle($this->createRequest('localFile', ['path' => 'images/logo.png']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->getHeaderLine('Content-Type'));
        $this->assertSame('private, max-age=3600', $response->getHeaderLine('Cache-Control'));
    }

    /**
     * Files that must not be served
     *
     * @return array<string, array{string}>
     */
    public static function refusedProvider(): array
    {
        return [
            'missing' => ['missing.css'],
            'directory' => ['images'],
            'none' => [''],
            'configuration' => ['../config.inc.php'],
            'parent directory' => ['../outside.css'],
            'parent directory, from another one' => ['images/../../outside.css'],
            'type' => ['script.php'],
            'type, in capitals' => ['script.PHP'],
            'text' => ['readme.txt'],
            'hidden' => ['.hidden.css'],
            'null byte' => ["galette_local.css\0.css"],
            'link to the outside' => ['link.css'],
            'link to another type' => ['script.css'],
        ];
    }

    /**
     * Test nothing else than public files of the directory can be read
     *
     * @param string $path Requested path
     */
    #[DataProvider('refusedProvider')]
    public function testRefused(string $path): void
    {
        $outside = GALETTE_CONFIG_PATH . 'outside.css';
        foreach (['script.php', 'script.PHP', 'readme.txt', '.hidden.css', 'galette_local.css'] as $file) {
            file_put_contents($this->directory . $file, 'content');
        }
        file_put_contents($outside, 'secret');
        symlink($outside, $this->directory . 'link.css');
        symlink($this->directory . 'script.php', $this->directory . 'script.css');

        try {
            $this->assertNull(LocalFiles::getPath($path));
        } finally {
            unlink($outside);
        }
    }

    /**
     * Test a file that cannot be served is not found
     */
    public function testNotFound(): void
    {
        $response = $this->app->handle($this->createRequest('localFile', ['path' => 'missing.css']));
        $this->assertSame(404, $response->getStatusCode());
    }
}
