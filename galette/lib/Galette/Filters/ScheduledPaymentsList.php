<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Filters;

use Galette\Helpers\DatesFilterHelper;
use Galette\Core\Pagination;

/**
 * Contributions lists filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string   $start_date_filter
 * @property ?string   $end_date_filter
 * @property int       $date_field
 * @property ?int      $payment_type_filter
 * @property int|false $from_contribution
 * @property string    $rstart_date_filter
 * @property string    $rend_date_filter
 * @property int[]     $selected
 * @property ?int      $member_filter
 * @property int       $paid
 */

class ScheduledPaymentsList extends Pagination
{
    use DatesFilterHelper;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_MEMBER = 1;
    public const int ORDERBY_SCHEDULED_DATE = 2;
    public const int ORDERBY_CONTRIBUTION = 3;
    public const int ORDERBY_AMOUNT = 5;
    public const int ORDERBY_PAYMENT_TYPE = 7;
    public const int ORDERBY_ID = 8;
    public const int ORDERBY_PAID = 9;

    public const int PAID_DC = 2;
    public const int PAID_YES = 1;
    public const int PAID_NO = 0;

    public const int DATE_RECORD = 0;

    public const int DATE_SCHEDULED = 1;

    //filters
    private ?int $date_field = null;
    private ?string $start_date_filter = null;
    private ?string $end_date_filter = null;
    private ?int $payment_type_filter = null;
    private int|false $from_contribution = false;
    private ?int $member_filter = null;
    private int $paid = self::PAID_DC;


    /** @var array<int> */
    private array $selected = [];

    /** @var array<string> */
    protected array $list_fields = [
        'start_date_filter',
        'end_date_filter',
        'date_field',
        'payment_type_filter',
        'from_contribution',
        'selected',
        'member_filter',
        'paid'
    ];

    /** @var array<string>  */
    protected array $virtuals_list_fields = [
        'rstart_date_filter',
        'rend_date_filter'
    ];

    /**
     * Returns the field we want to default set order to
     */
    protected function getDefaultOrder(): int|string
    {
        return self::ORDERBY_SCHEDULED_DATE;
    }

    /**
     * Reinit default parameters
     *
     * @param bool $ajax Called form an ajax query
     */
    public function reinit(bool $ajax = false): void
    {
        parent::reinit();
        $this->date_field = self::DATE_SCHEDULED;
        $this->start_date_filter = null;
        $this->end_date_filter = null;
        $this->payment_type_filter = null;
        $this->selected = [];
        $this->member_filter = null;
        $this->paid = self::PAID_DC;

        if ($ajax === false) {
            $this->from_contribution = false;
        }
    }

    /**
     * Fields stored as integers
     *
     * @return array<string>
     */
    protected function getIntFilterFields(): array
    {
        return ['member_filter'];
    }
}
