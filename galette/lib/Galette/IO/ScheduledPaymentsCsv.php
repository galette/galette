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
use Galette\Entity\ScheduledPayment;
use Galette\Filters\ScheduledPaymentsList;
use Galette\Repository\PaymentTypes;
use Galette\Repository\ScheduledPayments;

/**
 * Scheduled payments CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ScheduledPaymentsCsv extends CsvOut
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
        $this->setExportFileName('filtered_scheduledpaymentslist.csv');
    }

    /**
     * Export scheduled payments CSV
     *
     * @param ScheduledPaymentsList $filters Current filters
     */
    public function exportScheduledPayments(ScheduledPaymentsList $filters): void
    {
        $scheduled = $this->factory->make(ScheduledPayment::class, ['login' => $this->login]);
        $fields = $scheduled->getFields();
        $labels = [];

        foreach ($fields as $f) {
            $labels[] = $f['label'] ?? '';
        }

        $scheduleds = $this->factory->make(
            ScheduledPayments::class,
            ['login' => $this->login, 'filters' => $filters]
        );
        $scheduled_list = $scheduleds->getArrayList($filters->selected);
        $ptypes = $this->factory->make(PaymentTypes::class, ['login' => $this->login])->getList(schedulable: false);

        foreach ($scheduled_list as &$scheduled) {
            /** @var ArrayObject<string, int|string> $scheduled */
            if (isset($scheduled->id_paymenttype)) {
                //add textual payment type
                $scheduled->id_paymenttype = $ptypes[$scheduled->id_paymenttype];
            }

            //handle dates
            if (isset($scheduled->date)) {
                $scheduled->date = $this->getExportedDate($scheduled->date);
            }

            if (isset($scheduled->scheduled_date)) {
                $scheduled->scheduled_date = $this->getExportedDate($scheduled->scheduled_date);
            }

            //member name
            if (isset($scheduled->{Adherent::PK})) {
                $scheduled->{Adherent::PK} = Adherent::getSName($this->zdb, $scheduled->{Adherent::PK});
            }
        }

        $this->writeExport($scheduled_list, $labels, 'scheduled payments');
    }
}
