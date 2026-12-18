<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Filters;

use Galette\Enums\SQLOrder;
use Galette\Helpers\DatesFilterHelper;
use Galette\Core\Pagination;

/**
 * Contributions lists filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string   $start_date_filter
 * @property ?string   $end_date_filter
 * @property ?int      $filtre_cotis_adh
 * @property int|false $filtre_cotis_children
 * @property int       $date_field
 * @property ?int      $payment_type_filter
 * @property ?int      $contrib_type_filter
 * @property ?string   $contrib_kind_filter
 * @property bool      $filtre_transactions
 * @property int|false $from_transaction
 * @property ?float    $max_amount
 * @property string    $rstart_date_filter
 * @property string    $rend_date_filter
 * @property int[]     $selected
 */

class ContributionsList extends Pagination
{
    use DatesFilterHelper;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_BEGIN_DATE = 1;
    public const int ORDERBY_END_DATE = 2;
    public const int ORDERBY_MEMBER = 3;
    public const int ORDERBY_TYPE = 4;
    public const int ORDERBY_AMOUNT = 5;
    public const int ORDERBY_PAYMENT_TYPE = 6;
    public const int ORDERBY_ID = 7;

    public const int DATE_BEGIN = 0;
    public const int DATE_END = 1;
    public const int DATE_RECORD = 2;

    //filters
    private ?int $date_field = null;
    private ?string $start_date_filter = null;
    private ?string $end_date_filter = null;
    private ?int $payment_type_filter = null;
    private ?int $contrib_type_filter = null;
    private ?string $contrib_kind_filter = null;

    private ?int $filtre_cotis_adh = null;
    private int|false $filtre_cotis_children = false;
    private bool $filtre_transactions = false;
    private int|false $from_transaction = false;
    private ?float $max_amount = null;

    /** @var array<int> */
    private array $selected = [];

    /** @var array<string> */
    protected array $list_fields = [
        'start_date_filter',
        'end_date_filter',
        'filtre_cotis_adh',
        'filtre_cotis_children',
        'date_field',
        'payment_type_filter',
        'contrib_type_filter',
        'contrib_kind_filter',
        'filtre_transactions',
        'from_transaction',
        'max_amount',
        'selected'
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
        return self::ORDERBY_BEGIN_DATE;
    }

    /**
     * Return the default direction for ordering
     */
    protected function getDefaultDirection(): SQLOrder
    {
        return SQLOrder::DESC;
    }

    /**
     * Reinit default parameters
     *
     * @param bool $ajax Called form an ajax query
     */
    public function reinit(bool $ajax = false): void
    {
        parent::reinit();
        $this->date_field = self::DATE_BEGIN;
        $this->start_date_filter = null;
        $this->end_date_filter = null;
        $this->payment_type_filter = null;
        $this->contrib_type_filter = null;
        $this->contrib_kind_filter = null;
        $this->filtre_cotis_adh = null;
        $this->filtre_cotis_children = false;
        $this->from_transaction = false;
        $this->selected = [];

        if ($ajax === false) {
            $this->max_amount = null;
            $this->filtre_transactions = false;
        }
    }

    /**
     * Fields stored as integers
     *
     * @return array<string>
     */
    protected function getIntFilterFields(): array
    {
        return ['filtre_cotis_adh', 'date_field'];
    }
}
