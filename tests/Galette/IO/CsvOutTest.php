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
use Galette\Tests\Fixtures\ExposedCsvOut;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fopen;
use function Safe\realpath;
use function Safe\scandir;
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
     * Test every kind of row is exported: arrays, result rows and plain objects
     */
    public function testExportRows(): void
    {
        $csv = new CsvOut();
        $result = $csv->export(
            rs: [
                ['name' => 'Durand', 'first_name' => 'Marie'],
                new \ArrayObject(['name' => 'Martin', 'first_name' => 'Paul']),
                (object)['name' => 'Petit', 'first_name' => 'Anne'],
                'not a row'
            ],
            separator: Csv::DEFAULT_SEPARATOR,
            quote: Csv::DEFAULT_QUOTE
        );

        $this->assertSame(
            CsvOut::UTF8_BOM
                . '"Durand";"Marie"' . Csv::NEWLINE
                . '"Martin";"Paul"' . Csv::NEWLINE
                . '"Petit";"Anne"' . Csv::NEWLINE,
            $result
        );
    }

    /**
     * Test values a spreadsheet would read as formulas are exported as text
     */
    public function testFormulasAreExportedAsText(): void
    {
        $values = [
            //stored value => exported one
            '=1+1' => "'=1+1",
            '=HYPERLINK("https://example.org")' => "'=HYPERLINK(\"\"https://example.org\"\")",
            '+1+cmd' => "'+1+cmd",
            '-1+cmd' => "'-1+cmd",
            '- first item' => "'- first item",
            '@SUM(1,1)' => "'@SUM(1,1)",
            "\t=1+1" => "'\t=1+1",
            "\r=1+1" => "'\r=1+1",
            "\n=1+1" => "'\n=1+1",
            //already looks prefixed: must be read back as it is stored
            "'=1+1" => "''=1+1",
            //nothing to change
            '+33612345678' => '+33612345678',
            '+33 (0)6 12-34.56/78' => '+33 (0)6 12-34.56/78',
            '-12.50' => '-12.50',
            '-1 234,50' => '-1 234,50',
            '-' => '-',
            'Durand' => 'Durand',
            "'s-Hertogenbosch" => "'s-Hertogenbosch",
            'a=b' => 'a=b',
            '' => ''
        ];

        $csv = new CsvOut();
        foreach ($values as $value => $expected) {
            $this->assertSame(
                CsvOut::UTF8_BOM . '"' . $expected . '"' . Csv::NEWLINE,
                $csv->export(
                    rs: [['name' => (string)$value]],
                    separator: Csv::DEFAULT_SEPARATOR,
                    quote: Csv::DEFAULT_QUOTE
                )
            );
        }
    }

    /**
     * Test a list export that fails leaves no file
     */
    public function testFailedListExportLeavesNoFile(): void
    {
        $csv = new class extends CsvOut {
            /**
             * Export a list; the second row cannot be exported
             */
            public function exportList(): void
            {
                $this->writeExport([['name' => 'Durand'], ['name' => new \stdClass()]], ['Name', 'Other']);
            }
        };

        $existing = scandir(CsvOut::DEFAULT_DIRECTORY);
        try {
            $csv->exportList();
            $this->fail('Export should have failed');
        } catch (\Error $e) {
            $this->assertStringContainsString('could not be converted to string', $e->getMessage());
        }
        $this->assertSame('', $csv->getPath());
        $this->assertSame($existing, scandir(CsvOut::DEFAULT_DIRECTORY));
    }

    /**
     * Test inactive parameted exports are neither listed nor named
     */
    public function testInactiveParametedExports(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'galette-exports');
        file_put_contents(
            $path,
            "- active:\n  name: Active\n  description: Active export\n"
            . "- disabled:\n  name: Disabled\n  description: Disabled export\n  inactive: true\n"
            . "- enabled:\n  name: Enabled\n  description: Explicitly enabled export\n  inactive: false\n"
        );

        try {
            $csv = new CsvOut();
            (new \ReflectionProperty($csv, 'parameted_file'))->setValue($csv, $path);
            (new \ReflectionProperty($csv, 'legacy_parameted_file'))->setValue($csv, $path . '.xml');

            $this->assertSame(['active', 'enabled'], array_keys($csv->getParametedExports()));
            $this->assertSame('Active', $csv->getParamedtedExportName('active'));
            $this->assertSame('Enabled', $csv->getParamedtedExportName('enabled'));
            $this->assertNull($csv->getParamedtedExportName('disabled'));
        } finally {
            unlink($path);
        }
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

    /**
     * Exported dates provider
     *
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function exportedDatesProvider(): array
    {
        return [
            'empty' => ['', ''],
            'not set' => [\Galette\Core\Db::UNSET_DATE, ''],
            'date' => ['2026-12-16', '2026-12-16'],
            'datetime' => ['2026-12-16 10:42:00', '2026-12-16'],
        ];
    }

    /**
     * Test exported dates
     *
     * @param mixed  $date     Stored date
     * @param string $expected Exported date
     */
    #[DataProvider('exportedDatesProvider')]
    public function testExportedDate(mixed $date, string $expected): void
    {
        $this->assertSame($expected, (new ExposedCsvOut())->publicGetExportedDate($date));
    }

    /**
     * Test a list export is written to a file of its own in the exports directory
     */
    public function testWriteExport(): void
    {
        $csv = new ExposedCsvOut();
        $this->assertSame('', $csv->getFileName());
        $this->assertSame('', $csv->getPath());

        $csv->publicSetExportFileName('galette-test.csv');
        $this->assertSame('galette-test.csv', $csv->getFileName());

        try {
            $csv->publicWriteExport([['name' => 'Durand', 'first_name' => 'Marie']], ['Name', 'First name']);
            $path = $csv->getPath();
            $this->assertSame(realpath(CsvOut::DEFAULT_DIRECTORY), dirname(realpath($path)));
            $this->assertSame(
                CsvOut::UTF8_BOM . '"Name";"First name"' . Csv::NEWLINE . '"Durand";"Marie"' . Csv::NEWLINE,
                file_get_contents($path)
            );
        } finally {
            $csv->removeExport();
        }
        $this->assertFileDoesNotExist($path);
        $this->assertSame('', $csv->getPath());
    }
}
