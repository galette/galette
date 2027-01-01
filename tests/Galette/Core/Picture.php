<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\PictureSize;
use Galette\Tests\Fixtures\ExposedPicture;
use Galette\Tests\GaletteTestCase;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\filesize;
use function Safe\getimagesize;
use function Safe\glob;
use function Safe\imagealphablending;
use function Safe\imagecolorallocatealpha;
use function Safe\imagecolorat;
use function Safe\imagecreatefromjpeg;
use function Safe\imagecreatefrompng;
use function Safe\imagecreatetruecolor;
use function Safe\imagefill;
use function Safe\imagegif;
use function Safe\imagejpeg;
use function Safe\imagepng;
use function Safe\imagesavealpha;
use function Safe\imagesetpixel;
use function Safe\mkdir;
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\pack;
use function Safe\realpath;
use function Safe\rmdir;
use function Safe\touch;
use function Safe\unlink;

/**
 * Picture tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Picture extends GaletteTestCase
{
    private \Galette\Core\Picture $picture;
    private string $tmp_dir;
    /** @var string[] */
    private array $expected_badchars = [
        '.',
        '\\',
        "'",
        ' ',
        '/',
        ':',
        '*',
        '?',
        '"',
        '<',
        '>',
        '|'
    ];

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->picture = new \Galette\Core\Picture();
        $this->tmp_dir = sys_get_temp_dir() . '/galette-picture-' . uniqid() . '/';
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        foreach (['sub/dir/thumbs/', 'sub/dir/', 'sub/', 'thumbs/', ''] as $dir) {
            $path = $this->tmp_dir . $dir;
            if (is_dir($path)) {
                foreach (glob($path . '*') as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
                rmdir($path);
            }
        }
        parent::tearDown();
    }

    /**
     * Test storage directory creation
     */
    public function testEnsureStorePath(): void
    {
        $path = $this->tmp_dir . 'sub/dir/';
        $picture = new ExposedPicture($path);

        $this->assertFalse(is_dir($path));
        $this->assertTrue($picture->publicEnsureStorePath());
        $this->assertTrue(is_dir($path));
        $this->expectLogEntry(\Analog\Analog::INFO, 'Pictures directory `' . $path . '` has been created');

        //already existing
        $this->assertTrue($picture->publicEnsureStorePath());

        //a file is in the way
        $file = $this->tmp_dir . 'sub/dir/afile';
        file_put_contents($file, 'content');
        $picture = new ExposedPicture($file);
        $this->assertFalse($picture->publicEnsureStorePath());
        $this->expectLogEntry(\Analog\Analog::ERROR, '`' . $file . '` is not a directory.');
    }

    /**
     * Test storage directory is created when writing a picture
     */
    public function testStoreDirectoryCreated(): void
    {
        $id = 999999;
        $path = $this->tmp_dir . 'sub/dir/';
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.jpg';
        copy(GALETTE_ROOT . '../tests/fake_image.jpg', $source);

        $picture = new ExposedPicture($path, $id);
        $this->assertFalse($picture->hasPicture());
        $this->assertFalse(is_dir($path));

        $uploaded_file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'fake_image.jpg',
            type: 'image/jpeg',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        );
        //pictures are stored on disk only
        $this->assertSame(
            0,
            $this->countQueries(
                fn() => $this->assertTrue($picture->storeFile($uploaded_file)),
                'pictures'
            )
        );
        $this->assertTrue($picture->hasPicture());
        $this->assertTrue(is_file($path . $id . '.jpg'));
        $this->expectLogEntry(\Analog\Analog::INFO, 'Pictures directory `' . $path . '` has been created');

        $picture = new ExposedPicture($path, $id);
        $this->assertTrue($picture->hasPicture());
        //stored at its own size, displayed at a smaller one
        $this->assertSame([800, 400], [$picture->getWidth(), $picture->getHeight()]);
        $this->assertSame([200, 100], [$picture->getOptimalWidth(), $picture->getOptimalHeight()]);
    }

    /**
     * Test a picture removed from disk is gone
     */
    public function testRemovedFileIsGone(): void
    {
        $id = 999999;
        $path = $this->tmp_dir;
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.jpg';
        copy(GALETTE_ROOT . '../tests/fake_image.jpg', $source);

        $picture = new ExposedPicture($path, $id);
        $uploaded_file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'fake_image.jpg',
            type: 'image/jpeg',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        );
        $this->assertTrue($picture->storeFile($uploaded_file));
        $this->expectLogEntry(\Analog\Analog::INFO, 'Pictures directory `' . $path . '` has been created');

        unlink($path . $id . '.jpg');
        $picture = new ExposedPicture($path, $id);
        $this->assertFalse($picture->hasPicture());
        $this->assertFalse(is_file($path . $id . '.jpg'));
    }

    /**
     * Test resizing to another path, with custom sizes
     */
    public function testResizeImage(): void
    {
        $picture = new ExposedPicture($this->tmp_dir);
        $this->assertTrue($picture->publicEnsureStorePath());
        $this->expectLogEntry(\Analog\Analog::INFO, 'has been created');

        $sources = [
            //landscape, 800x400
            'jpg' => [GALETTE_ROOT . '../tests/fake_image.jpg', 100, 50],
            //portrait, 350x450
            'png' => [GALETTE_ROOT . '../galette/webroot/themes/classic/images/default.png', 78, 100],
            //landscape, 2208x1024
            'webp' => [GALETTE_ROOT . '../galette/webroot/themes/classic/images/galette.webp', 100, 46],
        ];

        foreach ($sources as $ext => [$source, $expected_width, $expected_height]) {
            $source_size = getimagesize($source);
            $dest = $this->tmp_dir . 'resized.' . $ext;
            $this->assertTrue($picture->publicResizeImage(
                source: $source,
                ext: $ext,
                dest: $dest,
                max_width: 100,
                max_height: 100
            ));

            [$width, $height] = getimagesize($dest);
            $this->assertSame($expected_width, $width, $ext);
            $this->assertSame($expected_height, $height, $ext);

            //source is kept as is
            $this->assertSame($source_size, getimagesize($source));
        }

        //picture's own sizes are used by default
        $picture->withMaxSize(200);
        $dest = $this->tmp_dir . 'default.jpg';
        $this->assertTrue($picture->publicResizeImage($sources['jpg'][0], 'jpg', $dest));
        [$width, $height] = getimagesize($dest);
        $this->assertSame(200, $width);
        $this->assertSame(100, $height);

        $this->assertFalse($picture->publicResizeImage(
            source: $sources['jpg'][0],
            ext: 'bmp',
            dest: $dest,
            max_width: 100,
            max_height: 100
        ));
    }

    /**
     * Write a JPEG file with EXIF metadata. Displayed, its top left corner is
     * red, the top right one is green, and the bottom ones are blue.
     *
     * @param int $orientation EXIF orientation
     * @param int $width       Displayed width
     * @param int $height      Displayed height
     */
    private function getJpegWithExif(int $orientation, int $width, int $height): string
    {
        $swap = $orientation >= 5;
        $stored_width = $swap ? $height : $width;
        $stored_height = $swap ? $width : $height;
        $image = imagecreatetruecolor($stored_width, $stored_height);
        for ($x = 0; $x < $stored_width; ++$x) {
            for ($y = 0; $y < $stored_height; ++$y) {
                //displayed position of a stored pixel, from EXIF specification
                $mirror_x = $stored_width - 1 - $x;
                $mirror_y = $stored_height - 1 - $y;
                [$shown_x, $shown_y] = match ($orientation) {
                    1 => [$x, $y],
                    2 => [$mirror_x, $y],
                    3 => [$mirror_x, $mirror_y],
                    4 => [$x, $mirror_y],
                    5 => [$y, $x],
                    6 => [$mirror_y, $x],
                    7 => [$mirror_y, $mirror_x],
                    default => [$y, $mirror_x],
                };
                $color = $shown_y >= $height / 2 ? 0x0000ff : ($shown_x < $width / 2 ? 0xff0000 : 0x00ff00);
                imagesetpixel(image: $image, x: $x, y: $y, color: $color);
            }
        }
        ob_start();
        imagejpeg($image, file: null, quality: 95);
        $jpeg = ob_get_clean();

        $exif = "Exif\0\0II*\0" . pack('Vv', 8, 2)
            . pack('vvVV', 0x010e, 2, 14, 38) //description
            . pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            . pack('V', 0) . "SECRET-PLACE!\0";

        $path = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.jpg';
        file_put_contents(
            $path,
            substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2)
        );
        return $path;
    }

    /**
     * Store a picture
     *
     * @param ExposedPicture         $picture  Picture
     * @param string                 $source   File path
     * @param ?array<string, string> $cropping Cropping properties
     *
     * @return string Stored file path
     */
    private function store(ExposedPicture $picture, string $source, ?array $cropping = null): string
    {
        $name = 'photo.' . pathinfo($source, PATHINFO_EXTENSION);
        $file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: $name,
            size: filesize($source),
            error: UPLOAD_ERR_OK
        );
        $this->assertTrue($picture->storeFile($file, $cropping));
        return $this->tmp_dir . '999999.' . pathinfo($source, PATHINFO_EXTENSION);
    }

    /**
     * Get a picture that can be stored
     */
    private function getStorablePicture(): ExposedPicture
    {
        $picture = new ExposedPicture($this->tmp_dir, 999999);
        $this->assertTrue($picture->publicEnsureStorePath());
        $this->expectLogEntry(\Analog\Analog::INFO, 'has been created');
        return $picture;
    }

    /**
     * Orientations and sizes provider
     *
     * @return iterable<string, array{int, int, int, int, int, ?int}>
     */
    public static function orientationProvider(): iterable
    {
        for ($orientation = 1; $orientation <= 8; ++$orientation) {
            yield 'small, orientation ' . $orientation => [$orientation, 64, 128, 64, 128, null];
            yield 'kept at its size, orientation ' . $orientation => [$orientation, 320, 640, 320, 640, null];
            yield 'reduced, orientation ' . $orientation => [$orientation, 320, 640, 100, 200, 200];
        }
    }

    /**
     * Test metadata are removed, once orientation has been applied
     *
     * @param int  $orientation     EXIF orientation
     * @param int  $width           Displayed width
     * @param int  $height          Displayed height
     * @param int  $expected_width  Stored width
     * @param int  $expected_height Stored height
     * @param ?int $max_size        Largest side of stored pictures, default one when null
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orientationProvider')]
    public function testMetadataRemoved(
        int $orientation,
        int $width,
        int $height,
        int $expected_width,
        int $expected_height,
        ?int $max_size
    ): void {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF extension is missing');
        }

        $source = $this->getJpegWithExif($orientation, $width, $height);
        $this->assertStringContainsString('SECRET-PLACE!', file_get_contents($source));
        $picture = $this->getStorablePicture();
        if ($max_size !== null) {
            $picture->withMaxSize($max_size);
        }
        $stored = $this->store($picture, $source);

        $this->assertStringNotContainsString('SECRET-PLACE!', file_get_contents($stored));
        [$stored_width, $stored_height] = getimagesize($stored);
        $this->assertSame([$expected_width, $expected_height], [$stored_width, $stored_height]);

        $image = imagecreatefromjpeg($stored);
        $corners = [
            'red' => [10, 10],
            'green' => [$stored_width - 10, 10],
            'blue' => [10, $stored_height - 10],
        ];
        foreach ($corners as $expected => [$x, $y]) {
            $colors = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            unset($colors['alpha']);
            $this->assertSame($expected, array_search(max($colors), $colors, strict: true));
        }
    }

    /**
     * Cropping provider
     *
     * @return iterable<string, array{string, string, int, int}>
     */
    public static function croppingProvider(): iterable
    {
        foreach (['portrait_ratio', 'landscape_ratio', 'square_ratio'] as $ratio) {
            foreach (['center', 'top', 'bottom'] as $focus) {
                yield $ratio . ', ' . $focus => [$ratio, $focus, 300, 600];
            }
            foreach (['center', 'left', 'right'] as $focus) {
                yield $ratio . ', wide, ' . $focus => [$ratio, $focus, 600, 300];
            }
        }
    }

    /**
     * Test the same part of a picture is kept, whatever its orientation
     *
     * @param string $ratio  Cropping ratio
     * @param string $focus  Cropping focus
     * @param int    $width  Displayed width
     * @param int    $height Displayed height
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('croppingProvider')]
    public function testCroppingWithOrientation(string $ratio, string $focus, int $width, int $height): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF extension is missing');
        }

        $picture = $this->getStorablePicture();
        $cropping = ['ratio' => $ratio, 'focus' => $focus];
        $expected = null;
        for ($orientation = 1; $orientation <= 8; ++$orientation) {
            $stored = $this->store($picture, $this->getJpegWithExif($orientation, $width, $height), $cropping);
            $image = imagecreatefromjpeg($stored);
            //upright picture is the reference
            $expected ??= $image;
            $size = [imagesx($expected), imagesy($expected)];
            $this->assertSame($size, [imagesx($image), imagesy($image)], 'Orientation ' . $orientation);

            for ($x = 5; $x < $size[0]; $x += 10) {
                for ($y = 5; $y < $size[1]; $y += 10) {
                    $wanted = imagecolorsforindex($expected, imagecolorat($expected, $x, $y));
                    $actual = imagecolorsforindex($image, imagecolorat($image, $x, $y));
                    foreach ($wanted as $channel => $value) {
                        $this->assertEqualsWithDelta(
                            $value,
                            $actual[$channel],
                            40,
                            sprintf('Orientation %d, %s at %d,%d', $orientation, $channel, $x, $y)
                        );
                    }
                }
            }
        }
    }

    /**
     * Nearly square pictures provider
     *
     * @return iterable<string, array{string, string, int, int, int, int}>
     */
    public static function nearlySquareProvider(): iterable
    {
        foreach (['center', 'top', 'bottom', 'left', 'right'] as $focus) {
            yield 'landscape_ratio, ' . $focus => ['landscape_ratio', $focus, 420, 400, 420, 315];
            yield 'portrait_ratio, ' . $focus => ['portrait_ratio', $focus, 400, 420, 315, 420];
        }
    }

    /**
     * Test the kept part of a picture fits in it, when it is closer to a square than the requested ratio
     *
     * @param string $ratio           Cropping ratio
     * @param string $focus           Cropping focus
     * @param int    $width           Source width
     * @param int    $height          Source height
     * @param int    $expected_width  Stored width
     * @param int    $expected_height Stored height
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nearlySquareProvider')]
    public function testCroppingNearlySquare(
        string $ratio,
        string $focus,
        int $width,
        int $height,
        int $expected_width,
        int $expected_height
    ): void {
        $stored = $this->store(
            $this->getStorablePicture(),
            $this->getJpegWithExif(1, $width, $height),
            ['ratio' => $ratio, 'focus' => $focus]
        );

        $image = imagecreatefromjpeg($stored);
        $this->assertSame([$expected_width, $expected_height], [imagesx($image), imagesy($image)]);

        //source has no dark pixel: one on a side was taken out of it
        $sides = [];
        for ($x = 2; $x < $expected_width; $x += 10) {
            $sides[] = [$x, 2];
            $sides[] = [$x, $expected_height - 3];
        }
        for ($y = 2; $y < $expected_height; $y += 10) {
            $sides[] = [2, $y];
            $sides[] = [$expected_width - 3, $y];
        }
        foreach ($sides as [$x, $y]) {
            $colors = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            unset($colors['alpha']);
            $this->assertGreaterThan(100, max($colors), sprintf('Dark pixel at %d,%d', $x, $y));
        }
    }

    /**
     * Get the size of an image file
     *
     * @param string $path File path
     *
     * @return array{int, int} Width and height
     */
    private function getSizeOf(string $path): array
    {
        [$width, $height] = getimagesize($path);
        return [$width, $height];
    }

    /**
     * Get a copy of the 800x400 test picture, that can be sent
     */
    private function getSampleJpeg(): string
    {
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.jpg';
        copy(GALETTE_ROOT . '../tests/fake_image.jpg', $source);
        return $source;
    }

    /**
     * Test smaller versions of a picture are made when they are asked for
     */
    public function testSmallerVersions(): void
    {
        $picture = $this->getStorablePicture();
        $stored = $this->store($picture, $this->getSampleJpeg());
        $thumbs = $this->tmp_dir . 'thumbs/';

        //picture is stored at its own size, nothing else is made yet
        $this->assertSame([800, 400], $this->getSizeOf($stored));
        $this->assertSame(realpath($stored), $picture->getPath(PictureSize::Full));
        //stored picture is the one that is given by default
        $this->assertSame(realpath($stored), $picture->getPath());
        $this->assertFalse(is_dir($thumbs));

        $this->assertSame($thumbs . '999999_200.jpg', $picture->getPath(PictureSize::Thumb));
        $this->expectLogEntry(\Analog\Analog::INFO, 'Pictures directory `' . $thumbs . '` has been created');
        $this->assertSame([200, 100], $this->getSizeOf($thumbs . '999999_200.jpg'));
        $this->assertSame([200, 100], [$picture->getOptimalWidth(), $picture->getOptimalHeight()]);

        $this->assertSame($thumbs . '999999_400.jpg', $picture->getPath(PictureSize::Thumb2x));
        $this->assertSame([400, 200], $this->getSizeOf($thumbs . '999999_400.jpg'));

        //stored picture is left as it is, and nothing else is left behind
        $this->assertSame([800, 400], $this->getSizeOf($stored));
        $this->assertSame([800, 400], [$picture->getWidth(), $picture->getHeight()]);
        $this->assertSame(['999999_200.jpg', '999999_400.jpg'], array_map(basename(...), glob($thumbs . '*')));

        //a smaller version is made once
        file_put_contents($thumbs . '999999_200.jpg', 'kept');
        $this->assertSame($thumbs . '999999_200.jpg', $picture->getPath(PictureSize::Thumb));
        $this->assertSame('kept', file_get_contents($thumbs . '999999_200.jpg'));

        //and again when the stored picture is newer
        touch($thumbs . '999999_200.jpg', filemtime($stored) - 10);
        $this->assertSame($thumbs . '999999_200.jpg', $picture->getPath(PictureSize::Thumb));
        $this->assertSame([200, 100], $this->getSizeOf($thumbs . '999999_200.jpg'));

        //found by another instance
        $picture = new ExposedPicture($this->tmp_dir, 999999);
        file_put_contents($thumbs . '999999_400.jpg', 'kept');
        $this->assertSame($thumbs . '999999_400.jpg', $picture->getPath(PictureSize::Thumb2x));
        $this->assertSame('kept', file_get_contents($thumbs . '999999_400.jpg'));
    }

    /**
     * Test smaller versions go with the picture they were made from
     */
    public function testSmallerVersionsFollowPicture(): void
    {
        $picture = $this->getStorablePicture();
        $jpeg = $this->store($picture, $this->getSampleJpeg());
        $thumbs = $this->tmp_dir . 'thumbs/';
        $picture->getPath(PictureSize::Thumb);
        $picture->getPath(PictureSize::Thumb2x);
        $this->assertCount(2, glob($thumbs . '*'));

        //another picture, of another format
        $image = imagecreatetruecolor(300, 600);
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng($image, $source);
        $png = $this->store($picture, $source);
        $this->assertFalse(is_file($jpeg));
        $this->assertSame([], glob($thumbs . '*'));
        $this->assertSame([300, 600], [$picture->getWidth(), $picture->getHeight()]);
        $this->assertSame([100, 200], [$picture->getOptimalWidth(), $picture->getOptimalHeight()]);

        $this->assertSame($thumbs . '999999_200.png', $picture->getPath(PictureSize::Thumb));
        $this->assertSame([100, 200], $this->getSizeOf($thumbs . '999999_200.png'));
        $this->assertSame($thumbs . '999999_400.png', $picture->getPath(PictureSize::Thumb2x));
        $this->assertSame([200, 400], $this->getSizeOf($thumbs . '999999_400.png'));

        $this->assertTrue($picture->delete());
        $this->assertFalse($picture->hasPicture());
        $this->assertFalse(is_file($png));
        $this->assertSame([], glob($thumbs . '*'));
    }

    /**
     * Test a picture is never enlarged: it is used itself when it is not larger than what is asked for
     */
    public function testSmallPictureIsUsedAsIs(): void
    {
        $picture = $this->getStorablePicture();
        $thumbs = $this->tmp_dir . 'thumbs/';

        //as pictures stored by previous versions are
        $stored = $this->store($picture, $this->getJpegWithExif(1, 200, 150));
        foreach (PictureSize::cases() as $size) {
            $this->assertSame(realpath($stored), $picture->getPath($size), $size->value);
        }
        $this->assertSame([200, 150], [$picture->getOptimalWidth(), $picture->getOptimalHeight()]);
        $this->assertFalse(is_dir($thumbs));

        $stored = $this->store($picture, $this->getJpegWithExif(1, 300, 150));
        $this->assertSame($thumbs . '999999_200.jpg', $picture->getPath(PictureSize::Thumb));
        $this->assertSame([200, 100], $this->getSizeOf($thumbs . '999999_200.jpg'));
        $this->assertSame(realpath($stored), $picture->getPath(PictureSize::Thumb2x));
        $this->assertSame(['999999_200.jpg'], array_map(basename(...), glob($thumbs . '*')));
    }

    /**
     * Test the stored picture is used when its smaller version cannot be made
     */
    public function testSmallerVersionCannotBeMade(): void
    {
        $picture = $this->getStorablePicture();
        $stored = $this->store($picture, $this->getSampleJpeg());

        //a file is in the way
        file_put_contents($this->tmp_dir . 'thumbs', 'content');
        $this->assertSame(realpath($stored), $picture->getPath(PictureSize::Thumb));
        $this->expectLogEntry(\Analog\Analog::ERROR, '`' . $this->tmp_dir . 'thumbs/` is not a directory.');
        $this->assertSame(['999999.jpg', 'thumbs'], array_map(basename(...), glob($this->tmp_dir . '*')));
    }

    /**
     * Test a picture larger than the maximum size is reduced when it is stored
     */
    public function testStoredSizeLimit(): void
    {
        $picture = $this->getStorablePicture();

        //1600 pixels by default
        $this->assertSame([1600, 800], $this->getSizeOf($this->store($picture, $this->getJpegWithExif(1, 1700, 850))));
        if (function_exists('exif_read_data')) {
            //turned before it is measured
            $this->assertSame([800, 1600], $this->getSizeOf($this->store($picture, $this->getJpegWithExif(6, 850, 1700))));
        }
        $this->assertSame([1600, 800], $this->getSizeOf($this->store($picture, $this->getJpegWithExif(1, 1600, 800))));

        $picture->setMaxSize(1000);
        $this->assertSame([1000, 500], $this->getSizeOf($this->store($picture, $this->getJpegWithExif(1, 1700, 850))));
        $this->assertSame([900, 450], $this->getSizeOf($this->store($picture, $this->getJpegWithExif(1, 900, 450))));

        //smaller versions are made from the stored picture: it is never less than the largest of them
        $picture->setMaxSize(100);
        $this->assertSame([400, 200], $this->getSizeOf($this->store($picture, $this->getJpegWithExif(1, 1700, 850))));
    }

    /**
     * Test the maximum size comes from preferences when a picture is uploaded
     */
    public function testStoredSizeFollowsPreferences(): void
    {
        $this->assertSame(
            \Galette\Core\Picture::DEFAULT_MAX_SIZE,
            \Galette\Core\PreferencesSchema::getDefaults()['pref_picture_max_size']
        );
        $this->assertSame(\Galette\Core\Picture::DEFAULT_MAX_SIZE, $this->preferences->pref_picture_max_size);

        $picture = $this->getStorablePicture();
        $source = $this->getSampleJpeg();
        $file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'photo.jpg',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        );

        $previous = $this->preferences->pref_picture_max_size;
        $this->preferences->pref_picture_max_size = 500;
        try {
            $this->assertTrue($picture->upload(['photo' => $file], 'photo', $this->preferences));
        } finally {
            $this->preferences->pref_picture_max_size = $previous;
        }
        $this->assertSame([500, 250], $this->getSizeOf($this->tmp_dir . '999999.jpg'));
    }

    /**
     * Test a picture is replaced even when one of its smaller versions cannot be removed
     */
    public function testReplacedWithStuckSmallerVersion(): void
    {
        $picture = $this->getStorablePicture();
        $this->store($picture, $this->getSampleJpeg());
        $thumb = $picture->getPath(PictureSize::Thumb);
        $this->assertSame($this->tmp_dir . 'thumbs/999999_200.jpg', $thumb);

        //a directory cannot be removed as a file is
        unlink($thumb);
        mkdir($thumb);
        try {
            $stored = $this->store($picture, $this->getJpegWithExif(1, 900, 450));
            $this->expectLogEntry(\Analog\Analog::ERROR, 'was found on the disk but cannot be removed');
            $this->assertSame([900, 450], $this->getSizeOf($stored));
            $this->assertSame(900, $picture->getWidth());
        } finally {
            rmdir($thumb);
        }

        //made again from the new picture
        $this->assertSame([200, 100], $this->getSizeOf($picture->getPath(PictureSize::Thumb)));
    }

    /**
     * Test the previous picture is left as it was when the new one cannot be stored
     */
    public function testPreviousPictureSurvivesFailure(): void
    {
        $picture = $this->getStorablePicture();
        $stored = $this->store($picture, $this->getSampleJpeg());
        $thumbs = $this->tmp_dir . 'thumbs/';
        $contents = file_get_contents($stored);
        $thumb = file_get_contents($picture->getPath(PictureSize::Thumb));

        $image = imagecreatetruecolor(300, 600);
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng($image, $source);
        $file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'photo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        );

        //new picture cannot take its place
        mkdir($this->tmp_dir . '999999.png');
        try {
            $this->assertSame(\Galette\Core\Picture::CANT_WRITE, $picture->storeFile($file));
            $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to write file');
            $this->assertSame(
                ['999999.jpg', '999999.png', 'thumbs'],
                array_map(basename(...), glob($this->tmp_dir . '*'))
            );
            $this->assertSame([], glob($this->tmp_dir . '999999.png/*'));
        } finally {
            rmdir($this->tmp_dir . '999999.png');
            if (is_file($source)) {
                unlink($source);
            }
        }

        $this->assertTrue($picture->hasPicture());
        $this->assertSame($contents, file_get_contents($stored));
        $this->assertSame(realpath($stored), $picture->getPath(PictureSize::Full));
        $this->assertSame([800, 400], [$picture->getWidth(), $picture->getHeight()]);
        $this->assertSame($thumbs . '999999_200.jpg', $picture->getPath(PictureSize::Thumb));
        $this->assertSame($thumb, file_get_contents($thumbs . '999999_200.jpg'));
    }

    /**
     * Test a logo is kept as it was sent, and displayed smaller
     */
    public function testLargeLogo(): void
    {
        $logo = new class ($this->tmp_dir) extends \Galette\Core\Logo {
            /**
             * Constructor
             *
             * @param string $store_path Storage path
             */
            public function __construct(string $store_path)
            {
                $this->store_path = $store_path;
                parent::__construct();
            }
        };
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng(imagecreatetruecolor(500, 250), $source);
        $contents = file_get_contents($source);
        $this->assertTrue($logo->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));
        $this->expectLogEntry(\Analog\Analog::INFO, 'has been created');

        $this->assertSame($contents, file_get_contents($this->tmp_dir . 'custom_logo.png'));
        $this->assertSame([500, 250], [$logo->getWidth(), $logo->getHeight()]);
        $this->assertSame([200, 100], [$logo->getOptimalWidth(), $logo->getOptimalHeight()]);
        $thumb = $this->tmp_dir . 'thumbs/custom_logo_200.png';
        $this->assertSame($thumb, $logo->getPath(PictureSize::Thumb));
        $this->assertSame([200, 100], $this->getSizeOf($thumb));

        //larger than the largest stored size
        $logo->setMaxSize(400);
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng(imagecreatetruecolor(500, 250), $source);
        $this->assertTrue($logo->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));
        $this->assertSame([400, 200], $this->getSizeOf($this->tmp_dir . 'custom_logo.png'));
        $this->assertFalse(is_file($thumb));

        $this->assertTrue($logo->delete());
    }

    /**
     * Test a logo that would be displayed sideways is turned, even when it is small enough to be kept as is
     */
    public function testSmallLogoIsTurned(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF extension is missing');
        }

        $logo = new class ($this->tmp_dir) extends \Galette\Core\Logo {
            /**
             * Constructor
             *
             * @param string $store_path Storage path
             */
            public function __construct(string $store_path)
            {
                $this->store_path = $store_path;
                parent::__construct();
            }
        };
        $source = $this->getJpegWithExif(6, 64, 128);
        $this->assertTrue($logo->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.jpg',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));
        $this->expectLogEntry(\Analog\Analog::INFO, 'has been created');
        $stored = $this->tmp_dir . 'custom_logo.jpg';
        $this->assertSame([64, 128], $this->getSizeOf($stored));
        $this->assertSame([64, 128], [$logo->getWidth(), $logo->getHeight()]);
        $this->assertStringNotContainsString('SECRET-PLACE!', file_get_contents($stored));
        $this->assertTrue($logo->delete());
    }

    /**
     * Test a thumbnail has the proportions of its source: plugins rely on them
     */
    public function testThumbnailIsNotTurned(): void
    {
        $source = $this->getJpegWithExif(6, 48, 64);
        $thumb = $this->tmp_dir . 'thumb.jpg';
        $picture = $this->getStorablePicture();
        $this->assertTrue($picture->publicResizeImage(
            source: $source,
            ext: 'jpg',
            dest: $thumb,
            max_width: 32,
            max_height: 32
        ));
        [$width, $height] = getimagesize($thumb);
        unlink($source);
        $this->assertSame([32, 24], [$width, $height]);
    }

    /**
     * Test small JPEG is kept as is when its orientation cannot be read
     */
    public function testSmallPictureWithoutExifExtension(): void
    {
        $source = $this->getJpegWithExif(6, 64, 128);
        $contents = file_get_contents($source);
        $stored = $this->store($this->getStorablePicture()->withoutExif(), $source);
        $this->assertSame($contents, file_get_contents($stored));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'EXIF extension is missing');
    }

    /**
     * Test transparency of a small PNG survives, and a GIF is not rewritten
     */
    public function testSmallPngAndGif(): void
    {
        $image = imagecreatetruecolor(50, 40);
        imagealphablending($image, enable: false);
        imagesavealpha($image, enable: true);
        imagefill(image: $image, x: 0, y: 0, color: imagecolorallocatealpha(image: $image, red: 255, green: 0, blue: 0, alpha: 127));
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng($image, $source);
        //text chunk, right after the header
        $png = file_get_contents($source);
        $chunk = "tEXtComment\0SECRET-PLACE!";
        $chunk = pack('N', strlen($chunk) - 4) . $chunk . pack('N', crc32($chunk));
        file_put_contents($source, substr($png, 0, 33) . $chunk . substr($png, 33));

        $picture = $this->getStorablePicture();
        $stored = $this->store($picture, $source);
        $this->assertStringNotContainsString('SECRET-PLACE!', file_get_contents($stored));
        $image = imagecreatefrompng($stored);
        $this->assertSame([50, 40], [imagesx($image), imagesy($image)]);
        $this->assertSame(127, imagecolorsforindex($image, imagecolorat($image, 5, 5))['alpha']);

        $image = imagecreatetruecolor(20, 20);
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.gif';
        imagegif($image, $source);
        $gif = file_get_contents($source) . 'trailing data';
        file_put_contents($source, $gif);
        $this->assertSame($gif, file_get_contents($this->store($picture, $source)));
    }

    /**
     * Test a file that cannot be decoded is kept as is
     */
    public function testSmallUnreadablePicture(): void
    {
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        $image = imagecreatetruecolor(20, 20);
        imagepng($image, $source);
        //header is valid, but there is no image data
        $contents = substr(file_get_contents($source), 0, 40);
        file_put_contents($source, $contents);

        $stored = $this->store($this->getStorablePicture(), $source);
        $this->assertSame($contents, file_get_contents($stored));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to rewrite picture');
    }

    /**
     * Test small logo is kept as is
     */
    public function testSmallLogo(): void
    {
        $logo = new class ($this->tmp_dir) extends \Galette\Core\Logo {
            /**
             * Constructor
             *
             * @param string $store_path Storage path
             */
            public function __construct(string $store_path)
            {
                $this->store_path = $store_path;
                parent::__construct();
            }
        };
        $source = $this->getJpegWithExif(1, 64, 128);
        $contents = file_get_contents($source);
        $this->assertTrue($logo->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.jpg',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));
        $this->assertSame($contents, file_get_contents($this->tmp_dir . 'custom_logo.jpg'));
        $this->expectLogEntry(\Analog\Analog::INFO, 'has been created');
        $this->assertTrue($logo->delete());
    }

    /**
     * Test defaults after initialization
     */
    public function testDefaults(): void
    {
        $picture = new \Galette\Core\Picture();
        $this->assertNull($picture->getDestDir());
        $this->assertNull($picture->getFileName());

        $expected_exts = ['jpeg', 'jpg', 'png', 'gif', 'webp'];
        $this->assertSame(implode(', ', $expected_exts), $picture->getAllowedExts());

        $expected_mimes = [
            'jpg'    =>    'image/jpeg',
            'png'    =>    'image/png',
            'gif'    =>    'image/gif',
            'webp'   =>    'image/webp'
        ];
        $this->assertSame($expected_mimes, $picture->getAllowedMimeTypes());

        $this->assertSame(
            '`' . implode('`, `', $this->expected_badchars) . '`',
            $this->picture->getBadChars()
        );
    }

    /**
     * Test setters
     */
    public function testSetters(): void
    {
        $this->assertNull($this->picture->getDestDir());
        $this->assertNull($this->picture->getFileName());

        $this->picture->setDestDir(__DIR__);
        $this->assertSame(__DIR__, $this->picture->getDestDir());

        $this->picture->setFileName('myfile.png');
        $this->assertSame('myfile.png', $this->picture->getFileName());
    }

    /**
     * Test mimetype guess
     * FileInfo installed.
     */
    public function testFileInfoMimeType(): void
    {
        $url = realpath(GALETTE_ROOT . '../tests/fake_image.jpg');
        $this->assertSame('image/jpeg', $this->picture->getMimeType($url));

        $url = realpath(GALETTE_ROOT . '../galette/webroot/themes/classic/images/default.png');
        $this->assertSame('image/png', $this->picture->getMimeType($url));

        $url = realpath(GALETTE_ROOT . '../galette/webroot/themes/classic/images/galette.webp');
        $this->assertSame('image/webp', $this->picture->getMimeType($url));

        $url = realpath(GALETTE_ROOT . '../tests/test.gif');
        $this->assertSame('image/gif', $this->picture->getMimeType($url));

        $this->assertSame('text/x-php', $this->picture->getMimeType(__DIR__ . '/Picture.php'));
    }

    /**
     * Test storage
     */
    public function testStore(): void
    {
        foreach ($this->expected_badchars as $badchar) {
            $expected = \Galette\Core\Picture::INVALID_FILENAME;
            if ($badchar == '.') {
                //will give an invalid extension
                $expected = \Galette\Core\Picture::INVALID_EXTENSION;
            }
            $uploaded_file = new \Slim\Psr7\UploadedFile(
                'none',
                'file-with-' . $badchar . '-char.jpg'
            );
            $this->assertSame($expected, $this->picture->storeFile($uploaded_file));
            if ($badchar == '.') {
                // `.` badchar will fail on extension check
                $this->expectLogEntry(\Analog\Analog::ERROR, 'Invalid extension for file file-with-.-char.jpg');
            } else {
                $this->expectLogEntry(\Analog\Analog::ERROR, sprintf('Invalid filename `file-with-%s-char.jpg`', $badchar));
            }
        }

        $files = [
            'myfile.png',
            'another-file.jpg',
            'accentued-éè-file.gif',
            'a3.jpg',
            'a.jpg',
            '3.jpg'
        ];

        foreach ($files as $file) {
            $uploaded_file = new \Slim\Psr7\UploadedFile(
                fileNameOrStream: 'none',
                name: $file,
                type: 'image/jpeg',
                size: \Galette\Core\Picture::MAX_FILE_SIZE * 1024 * 100,
                error: UPLOAD_ERR_OK
            );
            //Will fail on filesize, but this is OK, filenames and extensions have been checked :)
            $this->assertSame(\Galette\Core\Picture::FILE_TOO_BIG, $this->picture->storeFile($uploaded_file));
            $this->expectLogEntry(\Analog\Analog::ERROR, 'File is too big ');
        }
    }

    /**
     * Test error messages
     */
    public function testErrorMessages(): void
    {
        $this->assertSame(
            'File name is invalid, it should not contain any special character or space.',
            $this->picture->getErrorMessage(\Galette\Core\Picture::INVALID_FILENAME)
        );
        $this->assertSame(
            'File extension is not allowed, only jpeg, jpg, png, gif, webp files are.',
            $this->picture->getErrorMessage(\Galette\Core\Picture::INVALID_EXTENSION)
        );
        $this->assertSame(
            'File is too big. Maximum allowed size is 2 MB',
            $this->picture->getErrorMessage(\Galette\Core\Picture::FILE_TOO_BIG)
        );
        $this->assertSame(
            'Mime-Type not allowed',
            $this->picture->getErrorMessage(\Galette\Core\Picture::MIME_NOT_ALLOWED)
        );
        $this->assertSame(
            'File does not comply with requirements.',
            $this->picture->getErrorMessage(\Galette\Core\Picture::INVALID_FILE)
        );
        $this->assertSame(
            'Unable to write file or temporary file',
            $this->picture->getErrorMessage(\Galette\Core\Picture::CANT_WRITE)
        );
    }
}
