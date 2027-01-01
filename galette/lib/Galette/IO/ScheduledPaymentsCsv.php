<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use ArrayObject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Entity\Adherent;
use Galette\Entity\ScheduledPayment;
use Galette\Filters\ScheduledPaymentsList;
use Galette\Repository\PaymentTypes;
use Galette\Repository\ScheduledPayments;
use Safe\DateTime;

/**
 * Contributions CSV exports
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ScheduledPaymentsCsv extends CsvOut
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
        $this->setExportFileName('filtered_scheduledpaymentslist.csv');
    }

    /**
     * Export members CSV
     *
     * @param ScheduledPaymentsList $filters Current filters
     */
    public function exportScheduledPayments(ScheduledPaymentsList $filters): void
    {
        $scheduled = new ScheduledPayment($this->zdb);
        $fields = $scheduled->getFields();
        $labels = [];

        foreach ($fields as $f) {
            $label = $f['label'];
            $labels[] = $label;
        }

        $scheduleds = new ScheduledPayments($this->zdb, $this->login, $filters);
        $scheduled_list = $scheduleds->getArrayList($filters->selected);
        $ptypes = PaymentTypes::getAll(schedulable: false);

        foreach ($scheduled_list as &$scheduled) {
            /** @var ArrayObject<string, int|string> $scheduled */
            if (isset($scheduled->id_paymenttype)) {
                //add textual payment type
                $scheduled->id_paymenttype = $ptypes[$scheduled->id_paymenttype];
            }

            //handle dates
            if (isset($scheduled->date)) {
                if (
                    $scheduled->date != ''
                    && $scheduled->date != '1901-01-01'
                ) {
                    $date = new DateTime($scheduled->date);
                    $scheduled->date = $date->format(__("Y-m-d"));
                } else {
                    $scheduled->date = '';
                }
            }

            if (isset($scheduled->scheduled_date)) {
                if (
                    $scheduled->scheduled_date != ''
                    && $scheduled->scheduled_date != '1901-01-01'
                ) {
                    $date = new DateTime($scheduled->scheduled_date);
                    $scheduled->scheduled_date = $date->format(__("Y-m-d"));
                } else {
                    $scheduled->scheduled_date = '';
                }
            }

            //member name
            if (isset($scheduled->{Adherent::PK})) {
                $scheduled->{Adherent::PK} = Adherent::getSName($this->zdb, $scheduled->{Adherent::PK});
            }
        }

        $this->writeExport($scheduled_list, $labels);
    }
}
