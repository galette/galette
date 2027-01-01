<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\Tests\BaseGaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\filesize;
use function Safe\getimagesize;
use function Safe\imagecreatetruecolor;
use function Safe\imagepng;

/**
 * PDF tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Pdf extends BaseGaletteTestCase
{
    /**
     * HTML normalization provider
     *
     * @return array<string, array<int, string>>
     */
    public static function normalizeHtmlProvider(): array
    {
        return [
            'indented after line break' => [
                "Name<br/>\n            Address<br/>\n            Zipcode Town",
                'Name<br/>Address<br/>Zipcode Town'
            ],
            'indented after cell opening' => [
                "<table><tr><td>\n            Name<br/>Address\n        </td></tr></table>",
                "<table><tr><td>Name<br/>Address\n        </td></tr></table>"
            ],
            'various block tags' => [
                "<div>\n  a</div><p>\n  b</p><ul>\n  <li>\n  c</li>\n</ul><h3>\n  d</h3>",
                "<div>a</div><p>b</p><ul><li>c</li>\n</ul><h3>d</h3>"
            ],
            'inline tags untouched' => [
                "<strong>\n  Name</strong> <em> x</em>",
                "<strong>\n  Name</strong> <em> x</em>"
            ],
            'preformatted content preserved' => [
                "<div>\n  x</div><pre>\n  keep  me\n</pre><p>\n  y</p>",
                "<div>x</div><pre>\n  keep  me\n</pre><p>y</p>"
            ],
            'nothing to do' => [
                'Name<br/>Address',
                'Name<br/>Address'
            ],
        ];
    }

    /**
     * Test insignificant whitespace removal
     *
     * @param string $html     HTML to normalize
     * @param string $expected Expected result
     */
    #[DataProvider('normalizeHtmlProvider')]
    public function testNormalizeHtml(string $html, string $expected): void
    {
        $this->assertSame($expected, \Galette\IO\Pdf::normalizeHtml($html));
    }

    /**
     * Test standard page header reuses the logo
     */
    public function testStandardPageHeaderReusesLogo(): void
    {
        //logo is already built when a PDF is generated
        $logo = new class extends \Galette\Core\Logo {
            public int $calls = 0;

            /**
             * Count print logo lookups of the default path
             */
            protected function getDefaultPath(): ?string
            {
                ++$this->calls;
                return parent::getDefaultPath();
            }
        };
        $pdf = new class (
            $this->container->get(\Galette\Core\Preferences::class),
            $this->container->get(\Galette\Core\I18n::class),
            $logo
        ) extends \Galette\IO\Pdf {
        };
        $pdf->newPage();
        $pdf->PageHeader('Header test');

        //print logo has been built upon the existing logo
        $this->assertSame(1, $logo->calls);
    }

    /**
     * Test an image whose path goes through a parent directory, as pictures and logos ones do
     */
    public function testImageFromParentDirectory(): void
    {
        $pdf = new class (
            $this->container->get(\Galette\Core\Preferences::class),
            $this->container->get(\Galette\Core\I18n::class),
            $this->container->get(\Galette\Core\Logo::class)
        ) extends \Galette\IO\Pdf {
        };
        $pdf->newPage();
        $pdf->image(
            file: GALETTE_ROOT . 'webroot/../webroot/themes/classic/images/default.png',
            x: 10,
            y: 10,
            w: 30
        );

        $this->assertStringContainsString('/Subtype /Image', $pdf->getOutPDFString());
    }

    /**
     * Logos, as they are sent
     *
     * @return array<string, array{int, int}>
     */
    public static function logoSizesProvider(): array
    {
        return [
            'twice the displayed size' => [400, 200],
            'wide' => [300, 120],
            'tall' => [240, 600],
            'ratio lost once reduced' => [1000, 333],
            'very wide' => [1000, 19],
            'small' => [100, 50],
            'tiny' => [16, 16],
        ];
    }

    /**
     * Test a logo that is stored larger than it is displayed takes the same
     * room in PDF documents as when it was reduced once sent, with a larger file
     *
     * @param int $width  Width of the logo
     * @param int $height Height of the logo
     */
    #[DataProvider('logoSizesProvider')]
    public function testLogoKeepsPrintedSize(int $width, int $height): void
    {
        //as previous versions stored it: it fits in 200 pixels
        $reduced = $this->fitIn($width, $height, 200);

        $before = $this->getPrintedLogo($reduced[0], $reduced[1]);
        $after = $this->getPrintedLogo($width, $height);

        $this->assertSame($before['header'], $after['header']);
        $this->assertSame($before['cards'], $after['cards']);

        //printed from a file up to twice as large as it is displayed
        $this->assertSame($reduced, $before['file']);
        $this->assertSame($this->fitIn($width, $height, 400), $after['file']);
    }

    /**
     * Get the size of a picture once it fits in a square, keeping its proportions
     *
     * @param int $width  Picture width
     * @param int $height Picture height
     * @param int $box    Side of the square
     *
     * @return array{int, int}
     */
    private function fitIn(int $width, int $height, int $box): array
    {
        if (max($width, $height) <= $box) {
            return [$width, $height];
        }
        return $width > $height
            ? [$box, (int)round($box * $height / $width)]
            : [(int)round($box * $width / $height), $box];
    }

    /**
     * Get the room a print logo takes in PDF documents
     *
     * @param int $width  Width of the logo that is sent
     * @param int $height Height of the logo that is sent
     *
     * @return array{header: array{float, float}, cards: array{float, float}, file: array{int, int}}
     */
    private function getPrintedLogo(int $width, int $height): array
    {
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng(imagecreatetruecolor($width, $height), $source);
        $print_logo = new \Galette\Core\PrintLogo();
        $this->assertTrue($print_logo->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));

        try {
            $pdf = new class (
                $this->container->get(\Galette\Core\Preferences::class),
                $this->container->get(\Galette\Core\I18n::class),
                $this->container->get(\Galette\Core\Logo::class)
            ) extends \Galette\IO\Pdf {
                /** @var list<array{string, float, float}> */
                public array $drawn = [];

                /**
                 * Record drawn image
                 *
                 * @param string $file Image path
                 * @param float  $x    Horizontal position
                 * @param float  $y    Vertical position
                 * @param float  $w    Width
                 * @param float  $h    Height
                 */
                public function image(string $file, float $x, float $y, float $w = 0, float $h = 0): void
                {
                    $this->drawn[] = [$file, $w, $h];
                    parent::image($file, $x, $y, $w, $h);
                }
            };
            $pdf->newPage();
            $pdf->PageHeader('Header test');
            $this->assertCount(1, $pdf->drawn);
            [$file, $header_width, $header_height] = $pdf->drawn[0];
            [$file_width, $file_height] = getimagesize($file);

            $cards = new class (
                prefs: $this->container->get(\Galette\Core\Preferences::class),
                i18n: $this->container->get(\Galette\Core\I18n::class),
                logo: $this->container->get(\Galette\Core\Logo::class),
                zdb: $this->container->get(\Galette\Core\Db::class)
            ) extends \Galette\IO\PdfMembersCards {
                /**
                 * Get the size of the logo, in millimeters
                 *
                 * @return array{float, float}
                 */
                public function getLogoSize(): array
                {
                    return [$this->wlogo, $this->hlogo];
                }
            };
            $cards->init();

            return [
                'header' => [$header_width, $header_height],
                'cards' => $cards->getLogoSize(),
                'file' => [$file_width, $file_height],
            ];
        } finally {
            $this->assertTrue((new \Galette\Core\PrintLogo())->delete());
        }
    }
}
