<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use ArrayObject;
use Galette\Core\Db;
use Galette\Entity\Adherent;
use Laminas\Db\ResultSet\ResultSet;
use RuntimeException;
use Safe\DateTime;
use Safe\Exceptions\FilesystemException;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;

use function Safe\fclose;
use function Safe\fopen;
use function Safe\fwrite;
use function Safe\simplexml_load_file;
use function Safe\tempnam;
use function Safe\unlink;

/**
 * CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class CsvOut extends Csv
{
    public const string DEFAULT_DIRECTORY = GALETTE_EXPORTS_PATH;
    //UTF-8 byte order mark, so spreadsheets like Excel detect the encoding
    public const string UTF8_BOM = "\xEF\xBB\xBF";
    //End of the names of tables exports files, up to Galette 1.3.5
    private const string FORMER_TABLE_SUFFIX = '_full.csv';

    private string $legacy_parameted_file = 'exports.xml';
    private string $parameted_file = 'exports.yaml';
    private string $export_filename = '';
    private string $export_path = '';

    /**
     * Default constructor
     */
    public function __construct()
    {
        parent::__construct(self::DEFAULT_DIRECTORY);
        if (file_exists(GALETTE_CONFIG_PATH . $this->parameted_file)) {
            $this->parameted_file = GALETTE_CONFIG_PATH . $this->parameted_file;
        } else {
            $this->parameted_file = GALETTE_SYSCONFIG_PATH . $this->parameted_file;
        }
        $this->legacy_parameted_file = GALETTE_CONFIG_PATH . $this->legacy_parameted_file;
    }

    /**
     * Set the name a list export is sent with
     *
     * @param string $filename File name
     */
    protected function setExportFileName(string $filename): void
    {
        $this->export_filename = $filename;
    }

    /**
     * Get the name a list export is sent with
     */
    public function getFileName(): string
    {
        return $this->export_filename;
    }

    /**
     * Get path on disk of the last list export; empty when there is none
     */
    public function getPath(): string
    {
        return $this->export_path;
    }

    /**
     * Get exported date; empty when not set
     *
     * @param mixed $date Stored date
     */
    protected function getExportedDate(mixed $date): string
    {
        if ($date != '' && $date != Db::UNSET_DATE) {
            return (new DateTime((string)$date))->format(__("Y-m-d"));
        }
        return '';
    }

    /**
     * Replace members identifiers of exported rows with their names, read at once
     *
     * @param Db                                     $zdb  Database instance
     * @param array<int, ArrayObject<string, mixed>> $rows Exported rows
     */
    protected function setMembersNames(Db $zdb, array $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            if (isset($row->{Adherent::PK})) {
                $ids[] = (int)$row->{Adherent::PK};
            }
        }

        $names = Adherent::getSNames($zdb, $ids);
        foreach ($rows as $row) {
            if (isset($row->{Adherent::PK})) {
                $row->{Adherent::PK} = $names[(int)$row->{Adherent::PK}] ?? '';
            }
        }
    }

    /**
     * Write a list export, with default separator and quote
     *
     * Each export has a file of its own, several users may run the same one at
     * the same time. It has to be removed with removeExport() once sent.
     *
     * @param ResultSet|array<int,mixed> $rows   Exported rows
     * @param array<string>              $labels Columns labels
     */
    protected function writeExport(ResultSet|array $rows, array $labels): void
    {
        $this->removeExport();
        $this->export_path = tempnam(self::DEFAULT_DIRECTORY, 'list');
        try {
            $fp = fopen($this->export_path, 'w');
            $this->export(
                rs: $rows,
                separator: self::DEFAULT_SEPARATOR,
                quote: self::DEFAULT_QUOTE,
                titles: $labels,
                file: $fp
            );
            fclose($fp);
        } catch (Throwable $e) {
            //never leave, nor send, an incomplete export
            $this->removeExport();
            throw $e;
        }
    }

    /**
     * Remove the file of the last list export
     */
    public function removeExport(): void
    {
        if ($this->export_path !== '' && file_exists($this->export_path)) {
            unlink($this->export_path);
        }
        $this->export_path = '';
    }

    /**
     * Is a file a table export from Galette 1.3.5 or older? Those are no longer available.
     *
     * @param string $name File name
     */
    public static function isFormerTableExport(string $name): bool
    {
        //some filesystems are not case-sensitive
        $name = strtolower($name);
        return str_starts_with($name, strtolower(PREFIX_DB)) && str_ends_with($name, self::FORMER_TABLE_SUFFIX);
    }

    /**
     * Retrieve a list of already existing CSV files
     *
     * @return array<int, array<string,string>>
     */
    public function getExisting(): array
    {
        return array_values(array_filter(
            parent::getExisting(),
            static fn(array $file): bool => !self::isFormerTableExport($file['name'])
        ));
    }

    /**
     * Export Array result set to CSV
     *
     * @param ResultSet|array<int,mixed> $rs        Results as an array
     * @param string                     $separator The CSV separator (either '\t', ';' or ','
     *                                              are accepted)
     * @param string                     $quote     how does fields should be quoted
     * @param array<string>|bool         $titles    does export shows column titles or not.
     *                                              Defaults to false.
     * @param resource|false             $file      export to a file on disk. A file pointer
     *                                              should be passed here. Defaults to false.
     *
     * @return string CSV result
     */
    public function export(
        ResultSet|array $rs,
        string $separator,
        string $quote,
        array|bool $titles = false,
        mixed $file = false //FIXME: replace resource from fopen() with SplFileObject
    ): string {
        //switch back to the default separator if not in accepted_separators array
        if (!in_array($separator, $this->accepted_separators)) {
            $separator = self::DEFAULT_SEPARATOR;
        }
        //switch back to the default quote if not in accepted_quotes array
        if (!in_array($quote, $this->accepted_quotes)) {
            $quote = self::DEFAULT_QUOTE;
        }

        $this->result = self::UTF8_BOM;
        $results = [];
        if (count($rs) > 0) {
            foreach ($rs as $row) {
                $results[] = $row;
            }
        }
        $this->separator = $separator;
        $this->quote = $quote;
        //dubbing quote for escaping
        $this->escaped = $quote . $quote;
        $this->file = $file;
        $this->current_line = 0;

        $this->writeTitles($results, $titles);

        foreach ($results as $row) {
            $this->writeRow($row);
        }
        $this->write(last: true);
        return $this->result;
    }

    /**
     * Add column titles line, if requested
     *
     * @param array<int,mixed>   $results Results
     * @param array<string>|bool $titles  does export shows column titles or not.
     */
    private function writeTitles(array $results, array|bool $titles): void
    {
        $fields = [];
        if ($titles === true) {
            $row = $results[0];
            foreach (array_keys((array)$row) as $field) {
                $fields[] = $this->quoteValue((string)$field);
            }
        } elseif (is_array($titles) && count($titles) > 1) {
            foreach ($titles as $field) {
                $field = str_replace(
                    [':', '&nbsp;'],
                    '',
                    $field
                );
                $fields[] = $this->quoteValue($field);
            }
        } else {
            return;
        }
        $this->result .= implode($this->separator, $fields) . self::NEWLINE;
    }

    /**
     * Add a result line, if row is a row
     *
     * @param mixed $row Result row
     */
    private function writeRow(mixed $row): void
    {
        $values = $this->getRowValues($row);
        if ($values === null) {
            return;
        }

        $elts = [];
        foreach ($values as $v) {
            //PostgreSQL booleans are read as such: false would be exported empty
            $elts[] = $this->quoteValue(self::protectValue(is_bool($v) ? (string)(int)$v : (string)($v ?? '')));
        }

        $this->result .= implode($this->separator, $elts) . self::NEWLINE;

        $this->current_line += 1;

        $this->write();
    }

    /**
     * Quote a value, dubbing quotes it contains
     *
     * @param string $value Value to quote
     */
    private function quoteValue(string $value): string
    {
        return $this->quote . str_replace(
            $this->quote,
            $this->escaped,
            $value
        ) . $this->quote;
    }

    /**
     * Get values of a row: arrays and result rows as they are,
     * public properties of other objects
     *
     * @return ?iterable<mixed> null when the row is not a row
     */
    private function getRowValues(mixed $row): ?iterable
    {
        if (is_iterable($row)) {
            return $row;
        }
        return is_object($row) ? get_object_vars($row) : null;
    }

    /**
     * Write export.
     * If a file is defined, export will be outputted into it.
     *   If not, it will be returned
     *
     * @param bool $last true if we write the latest line
     */
    private function write(bool $last = false): void
    {
        if (
            $last && $this->file
            || !$last && $this->file
            && ($this->current_line % self::BUFLINES) == 0
        ) {
            if ($this->file === true) {
                echo $this->result;
            } else {
                fwrite($this->file, $this->result);
            }
            $this->result = '';
        }
    }

    /**
     * Retrieve parameted export name
     *
     * @param string $id Parameted export identifier
     */
    public function getParamedtedExportName(string $id): ?string
    {
        //check first in YAML configuration file
        $data = Yaml::parseFile($this->parameted_file);
        foreach ($data as $export) {
            if (!($export['inactive'] ?? false)) {
                $keys = array_keys($export);
                $anid = array_shift($keys);
                if ($anid == $id) {
                    return $export['name'];
                }
            }
        }

        //if id has not been found, look for it in legacy XML configuration file
        if (file_exists($this->legacy_parameted_file)) {
            $xml = simplexml_load_file($this->legacy_parameted_file);
            $xpath = $xml->xpath(
                '/exports/export[@id=\'' . $id . '\'][1]/@name'
            );
            return isset($xpath[0]) ? (string)$xpath[0] : null;
        }

        return null;
    }

    /**
     * Get al list of all parameted exports
     *
     * @return array<int|string, array<string, mixed>>
     */
    public function getParametedExports(): array
    {
        $parameted = [];

        //first, load legacy config; if exists
        if (file_exists($this->legacy_parameted_file)) {
            $xml = simplexml_load_file($this->legacy_parameted_file);

            foreach ($xml->export as $export) {
                if ($export['inactive'] != 'inactive') {
                    $id = (string)$export['id'];
                    $parameted[$id] = [
                        'id' => $id,
                        'name' => (string)$export['name'],
                        'description' => (string)$export['description']
                    ];
                }
            }
        }

        //then, load config from YAML file
        $data = Yaml::parseFile($this->parameted_file);
        foreach ($data as $export) {
            if (!($export['inactive'] ?? false)) {
                $keys = array_keys($export);
                $id = array_shift($keys);
                $parameted[$id] = [
                    'id'    => $id,
                    'name' => $export['name'],
                    'description' => $export['description']
                ];
            }
        }

        return $parameted;
    }

    /**
     * Run selected export parameted as XML
     *
     * @param Db     $zdb Database instance
     * @param string $id  export's id to run
     *
     * @return string|int filename used or error code
     */
    private function runXmlParametedExport(Db $zdb, string $id): string|int
    {
        $xml = simplexml_load_file($this->legacy_parameted_file);

        $xpath = $xml->xpath(
            '/exports/export[@id=\'' . $id . '\'][not(@inactive)][1]'
        );
        $export = $xpath[0] ?? throw new RuntimeException('Unknown parameted export ' . $id);

        $results = $zdb->queryRows(
            str_replace('galette_', PREFIX_DB, (string)$export->query)
        );

        $filename = self::DEFAULT_DIRECTORY . $export['filename'];

        try {
            $fp = fopen($filename, 'w');
        } catch (FilesystemException $e) {
            Logs::exception($e, 'File ' . $filename . ' seems not writeable.', Analog::ERROR);
            return self::FILE_NOT_WRITABLE;
        }

        //show titles
        $title = true;

        $separator = ($export->separator)
            ? (string)$export->separator
            : self::DEFAULT_SEPARATOR;
        $quote = ($export->quote) ? (string)$export->quote : self::DEFAULT_QUOTE;
        if ($export->headers->none) {
            //No title
            $title = false;
        } else {
            $xpath = $export->xpath('headers/header') ?? [];
            if (count($xpath) > 0) {
                //titles from array
                foreach ($xpath as $header) {
                    $title[] = (string)$header;
                }
            }
        }

        $this->export(rs: $results, separator: $separator, quote: $quote, titles: $title, file: $fp);
        fclose($fp);

        return (string)$export['filename'];
    }

    /**
     * Run selected export parameted as YAML
     *
     * @param Db     $zdb Database instance
     * @param string $id  export's id to run
     *
     * @return string|int|null filename used, error code or failure
     */
    private function runYamlParametedExport(Db $zdb, string $id): string|int|null
    {
        $export = [];
        $data = Yaml::parseFile($this->parameted_file);
        foreach ($data as $anexport) {
            if (!($anexport['inactive'] ?? false)) {
                $keys = array_keys($anexport);
                $anid = array_shift($keys);
                if ($anid == $id) {
                    $export = $anexport;
                }
            }
        }

        if (!count($export)) {
            return null;
        }

        $results = $zdb->queryRows(
            str_replace('galette_', PREFIX_DB, $export['query'])
        );

        $filename = self::DEFAULT_DIRECTORY . $export['filename'];

        try {
            $fp = fopen($filename, 'w');
        } catch (FilesystemException $e) {
            Logs::exception($e, 'File ' . $filename . ' seems not writeable.', Analog::ERROR);
            return self::FILE_NOT_WRITABLE;
        }

        $separator = $export['separator'] ?? self::DEFAULT_SEPARATOR;
        $quote = $export['quote'] ?? self::DEFAULT_QUOTE;
        $title = [];
        if (isset($export['headers'])) {
            if ($export['headers'] === false) {
                //No title
                $title = false;
            } else {
                foreach ($export['headers'] as $header) {
                    $title[] = (string)$header;
                }
            }
        }

        $this->export(rs: $results, separator: $separator, quote: $quote, titles: $title, file: $fp);
        fclose($fp);

        return $export['filename'];
    }

    /**
     * Run selected export
     *
     * @param Db     $zdb Database instance
     * @param string $id  export's id to run
     *
     * @return string|int|null filename used
     */
    public function runParametedExport(Db $zdb, string $id): string|int|null
    {
        try {
            //try first to run from YAML configuration file
            $run = $this->runYamlParametedExport($zdb, $id);
            if ($run !== null) {
                return $run;
            }

            //if nothing has been run yet, look into legacy XML configuration file
            if (file_exists($this->legacy_parameted_file)) {
                return $this->runXmlParametedExport($zdb, $id);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred while exporting', Analog::ERROR);
            return self::DB_ERROR;
        }

        return null;
    }
}
