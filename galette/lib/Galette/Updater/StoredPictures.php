<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Updater;

use Galette\Core\Db;
use Galette\Core\Db\Migrations\Report;
use Galette\Core\Logs;
use Throwable;

use function Safe\file_put_contents;
use function Safe\mkdir;
use function Safe\rename;
use function Safe\stream_get_contents;
use function Safe\unlink;

/**
 * Pictures stored in a database table, to write to disk before the table is dropped
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class StoredPictures
{
    /**
     * Constructor
     *
     * @param Db     $zdb    Database instance
     * @param Report $report Report to write to
     */
    public function __construct(private Db $zdb, private Report $report)
    {
    }

    /**
     * Write pictures stored in a database table to disk, before the table is dropped
     *
     * A picture is written only when no file exists yet for it, whatever its
     * extension: files on disk have always been the reference. A missing table
     * is not an error, it has already been dropped.
     *
     * @param string    $table      Table name, without the Galette prefix
     * @param string    $pk         Name of the id column
     * @param string    $store_path Directory to write files to, with a trailing slash
     * @param ?callable $filename   Builds the file name (without extension) from the id;
     *                              the id itself when null
     *
     * @return bool false if a picture could not be written
     */
    public function restore(
        string $table,
        string $pk,
        string $store_path,
        ?callable $filename = null
    ): bool {
        //no query on a missing table: pgsql would abort a running transaction
        $full_table = PREFIX_DB . $table;
        if (!in_array($full_table, $this->zdb->getTables($full_table), strict: true)) {
            return true;
        }

        $extensions = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        $select = $this->zdb->select($table);
        $select->columns([$pk, 'picture', 'format']);

        $restored = 0;
        //row by row: pictures are heavy
        foreach ($this->zdb->execute($select) as $row) {
            $id = $row->$pk;
            $name = $filename !== null ? (string)$filename($id) : (string)$id;
            $format = strtolower((string)$row->format);
            if ($format === 'jpeg') {
                $format = 'jpg';
            }
            if (!in_array($format, $extensions, strict: true)) {
                $this->report->warning(
                    sprintf(
                        //TRANS: %1$s is the picture identifier, %2$s its format
                        _T('Picture %1$s has an unknown format (%2$s), it has not been restored.'),
                        $name,
                        $format
                    )
                );
                continue;
            }

            if ($this->hasPictureFile($store_path, $name, $extensions)) {
                continue;
            }

            if (
                !$this->writePicture(
                    store_path: $store_path,
                    name: $name,
                    format: $format,
                    picture: $row->picture,
                    full_table: $full_table
                )
            ) {
                return false;
            }
            ++$restored;
        }

        if ($restored > 0) {
            $this->report->success(
                sprintf(
                    //TRANS: %1$d is a number of files, %2$s a directory
                    _Tn('%1$d picture has been written to %2$s.', '%1$d pictures have been written to %2$s.', $restored),
                    $restored,
                    $store_path
                )
            );
        }

        return true;
    }

    /**
     * Is there already a picture file, whatever its format?
     *
     * @param string        $store_path Pictures directory
     * @param string        $name       Picture file name, without extension
     * @param array<string> $extensions Known extensions
     */
    private function hasPictureFile(string $store_path, string $name, array $extensions): bool
    {
        foreach ($extensions as $ext) {
            if (file_exists($store_path . $name . '.' . $ext)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Write a picture from database to disk
     *
     * @param string $store_path Pictures directory
     * @param string $name       Picture file name, without extension
     * @param string $format     Picture format
     * @param mixed  $picture    Picture contents, or a stream on them
     * @param string $full_table Table pictures are restored from
     */
    private function writePicture(string $store_path, string $name, string $format, mixed $picture, string $full_table): bool
    {
        //written aside then renamed: an interrupted write must not look like a restored picture
        $tmp_file = $store_path . $name . '.' . $format . '.tmp';
        try {
            if (!is_dir($store_path)) {
                mkdir($store_path, 0o755, recursive: true);
            }
            if (is_resource($picture)) {
                //pgsql returns bytea as a stream
                $picture = stream_get_contents($picture);
            }
            file_put_contents($tmp_file, $picture);
            rename($tmp_file, $store_path . $name . '.' . $format);
            return true;
        } catch (Throwable $e) {
            if (file_exists($tmp_file)) {
                try {
                    unlink($tmp_file);
                } catch (Throwable) {
                    // no log: the write failure is logged below; a leftover temporary file is never taken for a picture
                }
            }
            Logs::exception($e, 'Unable to restore picture ' . $name . ' from ' . $full_table);
            $this->report->error(
                sprintf(
                    //TRANS: %1$s is the picture file path
                    _T('Unable to write picture %1$s.'),
                    $store_path . $name . '.' . $format
                ),
                $e->getMessage()
            );
            return false;
        }
    }
}
