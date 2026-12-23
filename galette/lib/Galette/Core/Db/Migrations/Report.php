<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Db\Migrations;

use Galette\Updater\AbstractUpdater;

/**
 * What migrations have done, in the format of the installation report
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-type ReportEntry array{message: string, res: bool, type: int, debug?: string}
 */
class Report
{
    /** @var list<ReportEntry> */
    private array $entries = [];

    /**
     * Add a success
     *
     * @param string $message Message
     */
    public function success(string $message): void
    {
        $this->entries[] = ['message' => $message, 'res' => true, 'type' => AbstractUpdater::REPORT_SUCCESS];
    }

    /**
     * Add a warning, for something the administrator has to do
     *
     * @param string $message Message
     */
    public function warning(string $message): void
    {
        $this->entries[] = ['message' => $message, 'res' => true, 'type' => AbstractUpdater::REPORT_WARNING];
    }

    /**
     * Add an error
     *
     * @param string $message Message
     * @param string $debug   Details
     */
    public function error(string $message, string $debug): void
    {
        $this->entries[] = [
            'message' => $message,
            'res'     => false,
            'type'    => AbstractUpdater::REPORT_ERROR,
            'debug'   => $debug
        ];
    }

    /**
     * Get entries
     *
     * @return list<ReportEntry>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }
}
