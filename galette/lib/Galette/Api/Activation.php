<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api;

use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Preferences;

/**
 * Turning the REST API on and off, kept in the history
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Activation
{
    /**
     * Constructor
     *
     * @param Db      $zdb     Database
     * @param History $history History
     */
    public function __construct(private readonly Db $zdb, private readonly History $history)
    {
    }

    /**
     * Keep a change in the history
     *
     * What is stored is what counts: saving preferences may fail before the
     * setting is written, or once it is.
     *
     * @param bool $previous Whether the API was enabled before the preferences were stored
     */
    public function log(bool $previous): void
    {
        $stored = (string)$this->zdb->qb()
            ->select('val_pref')
            ->from(PREFIX_DB . Preferences::TABLE)
            ->where('nom_pref = :name')
            ->setParameter('name', 'pref_api_enabled')
            ->executeQuery()
            ->fetchOne();
        //PostgreSQL stores a false boolean as "f"
        $current = !in_array($stored, ['', '0', 'f'], strict: true);
        if ($current !== $previous) {
            $this->history->add($current ? _T('REST API enabled') : _T('REST API disabled'));
        }
    }
}
