<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Fixtures;

use Galette\IO\CsvOut;

/**
 * CSV export exposing its protected helpers.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ExposedCsvOut extends CsvOut
{
    /**
     * Expose setExportFileName()
     *
     * @param string $filename File name
     */
    public function publicSetExportFileName(string $filename): void
    {
        $this->setExportFileName($filename);
    }

    /**
     * Expose getExportedDate()
     *
     * @param mixed $date Stored date
     */
    public function publicGetExportedDate(mixed $date): string
    {
        return $this->getExportedDate($date);
    }

    /**
     * Expose writeExport()
     *
     * @param array<int,mixed> $rows   Exported rows
     * @param array<string>    $labels Columns labels
     * @param string           $what   What is exported, for the log
     */
    public function publicWriteExport(array $rows, array $labels, string $what): void
    {
        $this->writeExport($rows, $labels, $what);
    }
}
