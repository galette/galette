<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use ArrayObject;
use Safe\DateTime;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Repository\Contributions;
use Galette\Filters\ContributionsList;
use Galette\Repository\PaymentTypes;
use Safe\Exceptions\FilesystemException;
use Analog\Analog;
use Galette\Core\Logs;

use function Safe\fclose;
use function Safe\fopen;

/**
 * Contributions CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ContributionsCsv extends CsvOut
{
    private readonly string $filename;
    private readonly string $path;

    /**
     * Default constructor
     *
     * @param Db            $zdb     Db instance
     * @param Login         $login   Login instance
     * @param ObjectFactory $factory Objects factory
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly ObjectFactory $factory
    ) {
        $this->filename = 'filtered_contributionslist.csv';
        $this->path = self::DEFAULT_DIRECTORY . $this->filename;
        parent::__construct();
    }

    /**
     * Export members CSV
     *
     * @param ContributionsList $filters Current filters
     */
    public function exportContributions(ContributionsList $filters): void
    {
        $contrib = $this->factory->make(Contribution::class, ['login' => $this->login]);

        $fields = $contrib->fields;
        //not a real data
        unset($fields['duree_mois_cotis']);
        $labels = [];

        foreach ($fields as $f) {
            $label = $f['label'];
            if (isset($f['cotlabel'])) {
                $label = $f['cotlabel'] . ' / ' . $label;
            }
            $labels[] = $label;
        }

        $contributions = $this->factory->make(
            Contributions::class,
            ['login' => $this->login, 'filters' => $filters]
        );
        //export may be granted on some groups only
        $contributions->restrictTo('contribution:export');
        $contributions_list = $contributions->getArrayList($filters->selected);

        $ptypes = $this->factory->make(PaymentTypes::class, ['login' => $this->login])->getList();
        $ctype = new ContributionsTypes($this->zdb);

        foreach ($contributions_list as &$contribution) {
            /** @var ArrayObject<string, int|string> $contribution */
            if (isset($contribution->type_paiement_cotis)) {
                //add textual payment type
                $contribution->type_paiement_cotis = $ptypes[$contribution->type_paiement_cotis];
            }

            //add textual type
            $contribution->id_type_cotis = $ctype->getLabel((int)$contribution->id_type_cotis);

            //handle dates
            if (isset($contribution->date)) {
                if (
                    $contribution->date != ''
                    && $contribution->date != '1901-01-01'
                ) {
                    $date = new DateTime($contribution->date);
                    $contribution->date = $date->format(__("Y-m-d"));
                } else {
                    $contribution->date = '';
                }
            }

            if (isset($contribution->date_debut_cotis)) {
                if (
                    $contribution->date_debut_cotis != ''
                    && $contribution->date_debut_cotis != '1901-01-01'
                ) {
                    $date = new DateTime($contribution->date_debut_cotis);
                    $contribution->date_debut_cotis = $date->format(__("Y-m-d"));
                } else {
                    $contribution->date_debut_cotis = '';
                }
            }

            if (isset($contribution->date_fin_cotis)) {
                if (
                    $contribution->date_fin_cotis != ''
                    && $contribution->date_fin_cotis != '1901-01-01'
                ) {
                    $date = new DateTime($contribution->date_fin_cotis);
                    $contribution->date_fin_cotis = $date->format(__("Y-m-d"));
                } else {
                    $contribution->date_fin_cotis = '';
                }
            }

            //member name
            if (isset($contribution->{Adherent::PK})) {
                $contribution->{Adherent::PK} = Adherent::getSName($this->zdb, (int)$contribution->{Adherent::PK});
            }
        }

        try {
            $fp = fopen($this->path, 'w');
            $this->export(
                rs: $contributions_list,
                separator: self::DEFAULT_SEPARATOR,
                quote: self::DEFAULT_QUOTE,
                titles: $labels,
                file: $fp
            );
            fclose($fp);
        } catch (FilesystemException $e) {
            Logs::exception($e, 'Unable to write contributions CSV export to ' . $this->path, Analog::ERROR);
        }
    }

    /**
     * Get file path on disk
     */
    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Get file name
     */
    public function getFileName(): string
    {
        return $this->filename;
    }
}
