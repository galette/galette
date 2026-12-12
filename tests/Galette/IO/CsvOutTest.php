<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\IO\Csv;
use Galette\IO\CsvOut;
use PHPUnit\Framework\TestCase;

use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\fopen;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * CsvOut tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvOutTest extends TestCase
{
    /**
     * Test exported string starts with a UTF-8 BOM, once
     */
    public function testExportStartsWithBom(): void
    {
        $csv = new CsvOut();
        $result = $csv->export(
            rs: [['name' => 'Ahčin', 'first_name' => 'Jože']],
            separator: Csv::DEFAULT_SEPARATOR,
            quote: Csv::DEFAULT_QUOTE,
            titles: ['Član', 'Name']
        );

        $this->assertSame(
            CsvOut::UTF8_BOM . '"Član";"Name"' . Csv::NEWLINE . '"Ahčin";"Jože"' . Csv::NEWLINE,
            $result
        );
    }

    /**
     * Test exported file starts with a UTF-8 BOM, once
     */
    public function testExportToFileStartsWithBom(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'galette-csv');
        $rows = [];
        //more rows than a buffer, so the file is written in several times
        for ($i = 0; $i < Csv::BUFLINES + 10; $i++) {
            $rows[] = ['name' => 'Ahčin ' . $i];
        }

        try {
            $fp = fopen($path, 'w');
            $csv = new CsvOut();
            $csv->export(
                rs: $rows,
                separator: Csv::DEFAULT_SEPARATOR,
                quote: Csv::DEFAULT_QUOTE,
                titles: true,
                file: $fp
            );
            fclose($fp);

            $contents = file_get_contents($path);
            $this->assertStringStartsWith(CsvOut::UTF8_BOM . '"name"' . Csv::NEWLINE, $contents);
            $this->assertSame(1, substr_count($contents, CsvOut::UTF8_BOM));
            $this->assertSame(Csv::BUFLINES + 11, substr_count($contents, Csv::NEWLINE));
        } finally {
            unlink($path);
        }
    }
}
