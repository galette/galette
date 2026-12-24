<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\IO\ServedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Response;

use function Safe\file_put_contents;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * Served files tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ServedFileTest extends TestCase
{
    /**
     * File names, and the type to send
     *
     * @return array<string,array{string,string}>
     */
    public static function typesProvider(): array
    {
        return [
            'pdf' => ['status.pdf', 'application/pdf'],
            'uppercase' => ['PHOTO.JPG', 'image/jpeg'],
            'text' => ['notes.txt', 'text/plain'],
            'several extensions' => ['page.html.txt', 'text/plain'],
            'html' => ['page.html', ServedFile::DEFAULT_TYPE],
            'svg' => ['drawing.svg', ServedFile::DEFAULT_TYPE],
            'javascript' => ['code.js', ServedFile::DEFAULT_TYPE],
            'unknown' => ['file.whatever', ServedFile::DEFAULT_TYPE],
            'no extension' => ['file', ServedFile::DEFAULT_TYPE],
        ];
    }

    /**
     * Type only depends on the extension
     *
     * @param string $filename File name
     * @param string $expected Expected type
     */
    #[DataProvider('typesProvider')]
    public function testGetMimeType(string $filename, string $expected): void
    {
        $this->assertSame($expected, ServedFile::getMimeType($filename));
    }

    /**
     * Contents do not change the type, and names are kept within the header
     */
    public function testDownload(): void
    {
        $contents = [
            '"use strict";' . "\n",
            '<!DOCTYPE html><html><body>Some text</body></html>',
            '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ];
        $path = tempnam(sys_get_temp_dir(), 'served');
        try {
            foreach ($contents as $content) {
                file_put_contents($path, $content);
                $response = ServedFile::download(new Response(), $path, "my \"no\ntes\".txt");
                $this->assertSame('text/plain', $response->getHeaderLine('Content-Type'));
                $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
                $this->assertSame(
                    'attachment;filename="my \"notes\".txt"',
                    $response->getHeaderLine('Content-Disposition')
                );
                $this->assertSame($content, (string)$response->getBody());
            }
        } finally {
            unlink($path);
        }
    }
}
