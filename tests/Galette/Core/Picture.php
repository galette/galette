<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\Fixtures\ExposedPicture;
use Galette\Tests\GaletteTestCase;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filesize;
use function Safe\getimagesize;
use function Safe\glob;
use function Safe\imagealphablending;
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
use function Safe\ob_get_clean;
use function Safe\ob_start;
use function Safe\pack;
use function Safe\realpath;
use function Safe\rmdir;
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
        foreach (['sub/dir/', 'sub/', ''] as $dir) {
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
        $this->assertTrue($picture->storeFile($uploaded_file));
        $this->assertTrue(is_file($path . $id . '.jpg'));
        $this->expectLogEntry(\Analog\Analog::INFO, 'Pictures directory `' . $path . '` has been created');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for ' . $id);

        //picture is only in the database now: directory is created again to restore it
        unlink($path . $id . '.jpg');
        rmdir($path);
        $picture = new ExposedPicture($path, $id);
        $this->assertTrue($picture->hasPicture());
        $this->assertTrue(is_file($path . $id . '.jpg'));
        $this->assertSame(200, $picture->getWidth());
        $this->expectLogEntry(\Analog\Analog::INFO, 'Pictures directory `' . $path . '` has been created');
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
            'png' => [GALETTE_ROOT . '../galette/webroot/themes/default/images/default.png', 78, 100],
            //landscape, 2208x1024
            'webp' => [GALETTE_ROOT . '../galette/webroot/themes/default/images/galette.webp', 100, 46],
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
     * @return iterable<string, array{int, int, int, int, int}>
     */
    public static function orientationProvider(): iterable
    {
        for ($orientation = 1; $orientation <= 8; ++$orientation) {
            yield 'small, orientation ' . $orientation => [$orientation, 64, 128, 64, 128];
            yield 'large, orientation ' . $orientation => [$orientation, 320, 640, 100, 200];
        }
    }

    /**
     * Test metadata are removed, once orientation has been applied
     *
     * @param int $orientation     EXIF orientation
     * @param int $width           Displayed width
     * @param int $height          Displayed height
     * @param int $expected_width  Stored width
     * @param int $expected_height Stored height
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('orientationProvider')]
    public function testMetadataRemoved(
        int $orientation,
        int $width,
        int $height,
        int $expected_width,
        int $expected_height
    ): void {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('EXIF extension is missing');
        }

        $source = $this->getJpegWithExif($orientation, $width, $height);
        $this->assertStringContainsString('SECRET-PLACE!', file_get_contents($source));
        $stored = $this->store($this->getStorablePicture(), $source);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 999999');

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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 999999');
    }

    /**
     * Nearly square pictures provider
     *
     * @return iterable<string, array{string, string, int, int, int, int}>
     */
    public static function nearlySquareProvider(): iterable
    {
        foreach (['center', 'top', 'bottom', 'left', 'right'] as $focus) {
            yield 'landscape_ratio, ' . $focus => ['landscape_ratio', $focus, 420, 400, 200, 150];
            yield 'portrait_ratio, ' . $focus => ['portrait_ratio', $focus, 400, 420, 150, 200];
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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 999999');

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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 999999');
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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 999999');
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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 999999');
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
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to remove picture database entry for 0');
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
        $this->assertNotFalse($url);
        $this->assertSame('image/jpeg', $this->picture->getMimeType($url));

        $url = realpath(GALETTE_ROOT . '../galette/webroot/themes/default/images/default.png');
        $this->assertNotFalse($url);
        $this->assertSame('image/png', $this->picture->getMimeType($url));

        $url = realpath(GALETTE_ROOT . '../galette/webroot/themes/default/images/galette.webp');
        $this->assertNotFalse($url);
        $this->assertSame('image/webp', $this->picture->getMimeType($url));

        $url = realpath(GALETTE_ROOT . '../tests/test.gif');
        $this->assertNotFalse($url);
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
        $this->assertSame(
            'An SQL error has occurred.',
            $this->picture->getErrorMessage(\Galette\Core\Picture::SQL_ERROR)
        );
        $this->assertSame(
            'An SQL error has occurred.',
            $this->picture->getErrorMessage(\Galette\Core\Picture::SQL_BLOB_ERROR)
        );
    }
}
