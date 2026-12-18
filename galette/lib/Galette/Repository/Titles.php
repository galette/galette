<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Galette\Core\Db;
use Throwable;
use Galette\Entity\Title;
use Analog\Analog;
use Galette\Core\Logs;

/**
 * Titles repository management
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class Titles
{
    public const string TABLE = 'titles';
    public const string PK = 'id_title';


    /** @var array<array<string,mixed>> */
    private static array $defaults = [
        [
            'id_title'      => 1,
            'short_label'   => 'Mr.',
            'long_label'    => null
        ],
        [
            'id_title'      => 2,
            'short_label'   => 'Mrs.',
            'long_label'    => null
        ]
    ];

    /**
     * Default constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private readonly Db $zdb)
    {
    }

    /**
     * Get the list of all titles
     *
     * @return Title[]
     */
    public function getList(): array
    {
        $query = $this->zdb->qb()
            ->select('*')
            ->from(PREFIX_DB . self::TABLE)
            ->orderBy(self::PK);

        $results = $this->zdb->rows($query);

        $pols = [];
        foreach ($results as $r) {
            $pk = self::PK;
            $pols[$r->$pk] = new Title($this->zdb, $r);
        }
        return $pols;
    }


    /**
     * Set default titles at install time
     *
     * @throws Throwable
     */
    public function installInit(): bool
    {
        try {
            //first, we drop all values
            $this->zdb->dbal->delete(PREFIX_DB . self::TABLE);

            $this->zdb->handleSequence(
                self::TABLE,
                self::PK,
                count(self::$defaults)
            );

            foreach (self::$defaults as $d) {
                $short = _T($d['short_label']);
                $long = null;
                if ($d['long_label'] !== null) {
                    $long = _T($d['long_label']);
                }
                $this->zdb->dbal->insert(
                    PREFIX_DB . self::TABLE,
                    [
                        'id_title'      => $d['id_title'],
                        'short_label'   => $short,
                        'long_label'    => $long
                    ]
                );
            }

            Analog::log(
                'Default titles were successfully stored into database.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to initialize default titles.', Analog::WARNING);
            throw $e;
        }
    }
}
