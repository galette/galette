<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use Galette\Core\Pagination;
use Galette\Filters\ContributionsList;
use Galette\Filters\DocumentsList;
use Galette\Filters\HistoryList;
use Galette\Filters\ScheduledPaymentsList;
use Galette\Filters\TransactionsList;
use Galette\Repository\PaymentTypes;

/**
 * Lists filters posted to controllers
 *
 * Controllers using it must have $zdb, $preferences and $login properties.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @internal
 */
trait ListFiltersHelper
{
    /**
     * Set the number of rows shown per page, when a number is posted
     *
     * @param Pagination           $filters Filters
     * @param array<string, mixed> $post    Posted data
     */
    private function setShownRows(Pagination $filters, array $post): void
    {
        if (isset($post['nbshow']) && is_numeric($post['nbshow'])) {
            $filters->show = (int)$post['nbshow'];
        }
    }

    /**
     * Set the posted ends of the period
     *
     * @param ContributionsList|TransactionsList|ScheduledPaymentsList|DocumentsList|HistoryList $filters Filters
     * @param array<string, mixed>                                                               $post    Posted data
     */
    private function setPeriod(ContributionsList|TransactionsList|ScheduledPaymentsList|DocumentsList|HistoryList $filters, array $post): void
    {
        if (isset($post['start_date_filter'])) {
            $filters->start_date_filter = $post['start_date_filter'];
        }
        if (isset($post['end_date_filter'])) {
            $filters->end_date_filter = $post['end_date_filter'];
        }
    }

    /**
     * Set payment type filter
     *
     * @param ContributionsList|ScheduledPaymentsList $filters     Filters
     * @param int                                     $ptf         Posted payment type, -1 for any
     * @param bool                                    $schedulable Whether the scheduled payment type can be chosen
     *
     * @return array<string> Errors
     */
    private function setPaymentTypeFilter(ContributionsList|ScheduledPaymentsList $filters, int $ptf, bool $schedulable = true): array
    {
        $ptypes = new PaymentTypes(
            $this->zdb,
            $this->preferences,
            $this->login
        );
        $ptlist = $ptypes->getList(schedulable: $schedulable);
        if (isset($ptlist[$ptf])) {
            $filters->payment_type_filter = $ptf;
        } elseif ($ptf == -1) {
            $filters->payment_type_filter = null;
        } else {
            return [_T("- Unknown payment type!")];
        }
        return [];
    }
}
