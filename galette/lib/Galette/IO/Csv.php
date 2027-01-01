<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Analog\Analog;
use Galette\Core\Logs;
use Galette\Util\Filesize;
use Safe\Exceptions\FilesystemException;

use function Safe\filemtime;
use function Safe\filesize;
use function Safe\fopen;
use function Safe\fread;
use function Safe\ftell;
use function Safe\glob;
use function Safe\preg_match;
use function Safe\rewind;
use function Safe\stream_get_contents;

/**
 * CSV files
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

abstract class Csv
{
    public const string NEWLINE = "\r\n";
    public const int BUFLINES = 100;

    public const string DEFAULT_SEPARATOR = ';';
    public const string DEFAULT_QUOTE = '"';
    public const string DEFAULT_ESCAPE = '\\';

    public const int FILE_NOT_WRITABLE = -1;
    public const int DB_ERROR = -2;

    protected string $separator;
    protected string $quote;
    protected string $escaped;
    protected mixed $file;
    protected string $result;
    protected int $current_line;

    /** @var array<string>  */
    protected array $extensions = ['csv'];

    /** @var array<string>  */
    protected array $accepted_separators = [
        ',',
        ';',
        '\t'
    ];

    /** @var array<string>  */
    protected array $accepted_quotes = [
        '"',
        "'"
    ];

    /** @var array<string> */
    private array $errors = [];

    /**
     * Default constructor
     *
     * @param string $default_directory Default directory
     */
    public function __construct(private readonly string $default_directory)
    {
    }

    /**
     * Retrieve a list of already existing CSV files
     *
     * @return array<int, array<string,string>>
     */
    public function getExisting(): array
    {
        $csv_files = [];
        $files = glob(
            $this->default_directory . '*.{'
            . implode(',', $this->extensions) . '}',
            GLOB_BRACE
        );
        foreach ($files as $file) {
            if ($file === $this->default_directory . 'readme.txt') {
                continue;
            }
            $mdate = date(__("Y-m-d H:i:s"), filemtime($file));

            $size = Filesize::fromBytes(filesize($file));

            $csv_files[] = [
                'name'  => str_replace($this->default_directory, '', $file),
                'size'  => $size,
                'date'  => $mdate
            ];
        }
        return $csv_files;
    }

    /**
     * Remove existing CSV file
     *
     * @param string $name File name
     */
    public function remove(string $name): bool
    {
        //let's ensure we do not have a path here
        $name = basename($name);
        $filename = $this->default_directory . $name;

        if (file_exists($filename)) {
            //@phpstan-ignore theCodingMachineSafe.function
            return unlink($filename);
        } else {
            Analog::log(
                'CSV file ' . $filename
                . ' does not exists, no way to remove it!',
                Analog::ERROR
            );
            return false;
        }
    }

    /**
     * Prefix a value a spreadsheet would read as a formula with a single quote
     *
     * Numbers, amounts and phone numbers are kept as they are. A value that
     * already looks prefixed is prefixed again, so unprotectValue() always
     * gives the original value back.
     *
     * @param string $value Value to export
     */
    protected static function protectValue(string $value): string
    {
        if (
            preg_match('/^\'*[=+\-@\t\r\n]/', $value) === 0
            || preg_match('/^[+\-][\d\s.,()\/\-]*$/D', $value) === 1
        ) {
            return $value;
        }
        return "'" . $value;
    }

    /**
     * Remove the prefix set by protectValue()
     *
     * @param string $value Imported value
     */
    protected static function unprotectValue(string $value): string
    {
        return preg_match('/^\'+[=+\-@\t\r\n]/', $value) === 1 ? substr($value, 1) : $value;
    }

    /**
     * Is file a readable one from the default directory?
     *
     * @param string $filename File name; a path is always refused
     */
    protected function isReadableFile(string $filename): bool
    {
        return $filename === basename($filename)
            && is_file($this->default_directory . '/' . $filename)
            && is_readable($this->default_directory . '/' . $filename);
    }

    /**
     * Open a file to import, from the default directory
     *
     * @param string $filename File name; a path is always refused
     *
     * @return resource|null File handle at its first record, null if it cannot be read (an error is added)
     */
    protected function openImportFile(string $filename)
    {
        if ($this->isReadableFile($filename)) {
            try {
                $handle = fopen($this->default_directory . '/' . $filename, 'r');
                $this->rewindImportFile($handle);
                return $handle;
            } catch (FilesystemException $e) {
                Logs::exception($e, 'File ' . $filename . ' cannot be open!', Analog::ERROR);
            }
        }

        $this->addError(
            sprintf(
                //TRANS: parameter is the name of the file to import
                _T('File %1$s cannot be open!'),
                htmlspecialchars($filename)
            )
        );
        return null;
    }

    /**
     * Go back to the first record of a file to import
     *
     * @param resource $handle File handle
     */
    protected function rewindImportFile($handle): void
    {
        rewind($handle);
        //spreadsheets, and Galette exports, begin UTF-8 files with a byte order mark
        if (fread($handle, strlen(CsvOut::UTF8_BOM)) !== CsvOut::UTF8_BOM) {
            rewind($handle);
        }
    }

    /**
     * Read next record of a file to import
     *
     * @param resource $handle File handle
     *
     * @return array<int, ?string>|false Record values, false at end of file
     */
    protected function readRecord($handle): array|false
    {
        //no length: a record is never split, however long it is
        return fgetcsv( //@phpstan-ignore theCodingMachineSafe.function
            stream: $handle,
            length: null,
            separator: self::DEFAULT_SEPARATOR,
            enclosure: self::DEFAULT_QUOTE,
            escape: self::DEFAULT_ESCAPE
        );
    }

    /**
     * Add an error
     *
     * @param string $msg Error message
     */
    public function addError(string $msg): void
    {
        $class = static::class;
        Analog::log(
            '[' . $class . '] ' . $msg,
            Analog::ERROR
        );
        $this->errors[] = $msg;
    }

    /**
     * Get errors
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Reset errors
     */
    protected function resetErrors(): void
    {
        $this->errors = [];
    }

    /**
     * Is a quoted value left open in the last record of a file
     *
     * fgetcsv() reads an unclosed quoted value up to the end of file, with
     * the following lines in it: only the last record read can be concerned.
     *
     * @param resource $handle   File handle, at the end of file
     * @param int      $position Position the last record begins at
     */
    protected function hasUnclosedQuote($handle, int $position): bool
    {
        $end = ftell($handle);
        fseek($handle, $position);
        $record = stream_get_contents($handle);
        fseek($handle, $end);

        //as fgetcsv() does, a quote opens a value only at the beginning of a field
        $field_start = true;
        $length = strlen($record);
        for ($i = 0; $i < $length; $i++) {
            $char = $record[$i];
            if ($char === self::DEFAULT_SEPARATOR || $char === "\n" || $char === "\r") {
                $field_start = true;
            } elseif ($field_start && $char === self::DEFAULT_QUOTE) {
                $closing = $this->findClosingQuote($record, $i + 1);
                if ($closing === null) {
                    return true;
                }
                $i = $closing;
                $field_start = false;
            } elseif ($char !== ' ' && $char !== "\t") {
                //leading spaces are ignored
                $field_start = false;
            }
        }

        return false;
    }

    /**
     * Find the quote closing a quoted value
     *
     * @param string $record Record contents
     * @param int    $start  Position following the opening quote
     *
     * @return int|null Position of the closing quote, null if the value is left open
     */
    private function findClosingQuote(string $record, int $start): ?int
    {
        $length = strlen($record);
        for ($i = $start; $i < $length; $i++) {
            $char = $record[$i];
            if ($char === self::DEFAULT_ESCAPE) {
                //an escaped character never closes a value
                $i++;
            } elseif ($char === self::DEFAULT_QUOTE) {
                if (($record[$i + 1] ?? '') !== self::DEFAULT_QUOTE) {
                    return $i;
                }
                //a quote within a value is doubled
                $i++;
            }
        }

        return null;
    }
}
