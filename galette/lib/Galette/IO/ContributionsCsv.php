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
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\PaymentType;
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
     * @param Db            $zdb     Db instance
     * @param Login         $login   Login instance
     * @param ObjectFactory $factory Objects factory
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly ObjectFactory $factory
    ) {
        parent::__construct();
        $this->setExportFileName('filtered_contributionslist.csv');
    }

    /**
     * Export contributions CSV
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
            $this->setReadableValues($contribution, $ptypes, $ctype);
        }

        $this->writeExport($contributions_list, $labels, 'contributions');
    }

    /**
     * Replace contribution values with readable ones
     *
     * @param ArrayObject<string, int|string> $contribution Contribution
     * @param array<int, PaymentType>         $ptypes       Payment types
     * @param ContributionsTypes              $ctype        Contributions types
     */
    private function setReadableValues(ArrayObject $contribution, array $ptypes, ContributionsTypes $ctype): void
    {
        if (isset($contribution->type_paiement_cotis)) {
            //add textual payment type
            $contribution->type_paiement_cotis = $ptypes[$contribution->type_paiement_cotis];
        }

        //add textual type
        $contribution->id_type_cotis = $ctype->getLabel((int)$contribution->id_type_cotis);

        //handle dates
        foreach (['date', 'date_debut_cotis', 'date_fin_cotis'] as $date_field) {
            if (isset($contribution->$date_field)) {
                $contribution->$date_field = $this->getExportedDate($contribution->$date_field);
            }
        }

        //member name
        if (isset($contribution->{Adherent::PK})) {
            $contribution->{Adherent::PK} = Adherent::getSName($this->zdb, (int)$contribution->{Adherent::PK});
        }
    }
}
