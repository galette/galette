<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\PictureSize;
use Galette\Tests\BaseGaletteTestCase;

use function Safe\filesize;
use function Safe\getimagesize;
use function Safe\imagecreatetruecolor;
use function Safe\imagepng;
use function Safe\imagewebp;
use function Safe\unlink;

/**
 * Print logo tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PrintLogo extends BaseGaletteTestCase
{
    /**
     * Test defaults after initialization
     */
    public function testDefaults(): void
    {
        $logo = new \Galette\Core\PrintLogo();
        $this->assertNull($logo->getDestDir());
        $this->assertNull($logo->getFileName());

        $this->assertMatchesRegularExpression(
            '#^' . preg_quote(GALETTE_CACHE_DIR, '#') . '/galette_printlogo_converted\.[0-9a-f]{32}\.png$#',
            $logo->getPath()
        );

        $this->assertSame('image/png', $logo->getMime());
        $this->assertSame('png', $logo->getFormat());
        $this->assertFalse($logo->isCustom());
    }

    /**
     * Test the converted logo is given each time its path is asked for
     */
    public function testConvertedLogoIsSteady(): void
    {
        //format of the file that is given is known before it is asked for
        $logo = new \Galette\Core\PrintLogo();
        $this->assertSame('image/png', $logo->getMime());
        $this->assertSame('png', $logo->getFormat());

        $path = $logo->getPath();
        $this->assertSame('image/png', \Galette\Core\Picture::getMimeType($path));
        $this->assertSame($path, $logo->getPath());
        $this->assertSame('image/png', $logo->getMime());
        $this->assertSame('png', $logo->getFormat());
    }

    /**
     * Test the converted logo follows the logo it comes from
     */
    public function testConvertedLogoFollowsLogo(): void
    {
        $source = GALETTE_CACHE_DIR . '/logo_to_convert.webp';
        $converted = [];

        try {
            foreach ([10, 20] as $size) {
                imagewebp(imagecreatetruecolor($size, $size), $source);
                $logo = $this->getPrintLogoFrom($source);
                $path = $logo->getPath();
                $converted[] = $path;
                $this->assertSame($size, getimagesize($path)[0]);
            }

            //the same logo is not converted again
            $this->assertSame($path, $this->getPrintLogoFrom($source)->getPath());
            $this->assertNotSame($converted[0], $converted[1]);
        } finally {
            foreach ([$source, ...$converted] as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }

    /**
     * Get a print logo built upon given file
     *
     * @param string $path Path to a WEBP image
     */
    private function getPrintLogoFrom(string $path): \Galette\Core\PrintLogo
    {
        $logo = new \Galette\Core\PrintLogo();
        foreach (['file_path' => $path, 'format' => 'webp'] as $name => $value) {
            (new \ReflectionProperty(\Galette\Core\PrintLogo::class, $name))->setValue($logo, $value);
        }
        return $logo;
    }

    /**
     * Test smaller versions of the print logo are the ones of the logo, when it has none of its own
     */
    public function testSmallerVersionsOfLogo(): void
    {
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng(imagecreatetruecolor(500, 250), $source);
        $this->assertTrue((new \Galette\Core\Logo())->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));

        try {
            $logo = new \Galette\Core\Logo();
            $print_logo = new \Galette\Core\PrintLogo($logo);
            $this->assertTrue($logo->isCustom());
            $this->assertFalse($print_logo->isCustom());

            //stored as it was sent, displayed smaller
            $this->assertSame([500, 250], [$print_logo->getWidth(), $print_logo->getHeight()]);
            $this->assertSame([200, 100], [$print_logo->getOptimalWidth(), $print_logo->getOptimalHeight()]);
            $this->assertSame($logo->getPath(), $print_logo->getPath());

            $path = $print_logo->getPath(PictureSize::Thumb2x);
            $this->assertSame($logo->getPath(PictureSize::Thumb2x), $path);
            $this->assertSame(GALETTE_PHOTOS_PATH . 'thumbs/custom_logo_400.png', $path);
            [$width, $height] = getimagesize($path);
            $this->assertSame([400, 200], [$width, $height]);
        } finally {
            $this->assertTrue((new \Galette\Core\Logo())->delete());
        }
        $this->assertFalse(is_file(GALETTE_PHOTOS_PATH . 'thumbs/custom_logo_400.png'));
    }

    /**
     * Test the logo given to the print logo is reused
     */
    public function testReuseLogo(): void
    {
        $logo = new \Galette\Core\Logo();
        $property = new \ReflectionProperty(\Galette\Core\PrintLogo::class, 'logo');
        //format of the stored file: the print logo announces the one of the file it gives
        $format = new \ReflectionProperty(\Galette\Core\PrintLogo::class, 'format');

        //the given logo is the one used...
        $print_logo = new \Galette\Core\PrintLogo($logo);
        $this->assertSame($logo, $property->getValue($print_logo));
        $this->assertSame($logo->getFormat(), $format->getValue($print_logo));

        //...otherwise, one is built when needed
        $print_logo = new \Galette\Core\PrintLogo();
        $this->assertNull($property->getValue($print_logo));
        $this->assertSame($logo->getFormat(), $format->getValue($print_logo));
    }

    /**
     * Test a missing logo is only reported when the print logo is used.
     *
     * Print logos build upon Logo, whose path cannot be asked for while
     * constructing them without reintroducing a failure from the container.
     */
    public function testMissingDefaultLogo(): void
    {
        //building it must not throw...
        $logo = new class extends \Galette\Core\PrintLogo {
            /**
             * Get logo
             */
            protected function getLogo(): \Galette\Core\Logo
            {
                return new class extends \Galette\Core\Logo {
                    /**
                     * Get default picture
                     */
                    protected function getDefaultPicture(): void
                    {
                        $this->format = 'webp';
                        $this->mime = 'image/webp';
                        $this->setDefaultPath('/nonexistent/images/galette.webp');
                    }
                };
            }
        };

        //...using it must
        $this->expectException(\Galette\Exception\MissingAssetException::class);
        $this->expectExceptionMessage('assets may not have been built');
        $logo->getPath();
    }
}
