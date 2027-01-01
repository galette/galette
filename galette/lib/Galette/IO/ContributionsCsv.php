<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use ArrayObject;
use Safe\DateTime;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Repository\Contributions;
use Galette\Filters\ContributionsList;
use Galette\Repository\PaymentTypes;

/**
 * Contributions CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ContributionsCsv extends CsvOut
{
    /**
     * Default constructor
     *
     * @param Db    $zdb   Db instance
     * @param Login $login Login instance
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login
    ) {
        parent::__construct();
        $this->setExportFileName('filtered_contributionslist.csv');
    }

    /**
     * Export members CSV
     *
     * @param ContributionsList $filters Current filters
     */
    public function exportContributions(ContributionsList $filters): void
    {
        $contrib = new Contribution($this->zdb, $this->login);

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

        $contributions = new Contributions($this->zdb, $this->login, $filters);
        $contributions_list = $contributions->getArrayList($filters->selected);

        $ptypes = PaymentTypes::getAll();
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

        $this->writeExport($contributions_list, $labels);
    }
}
