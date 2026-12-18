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
 * Transactions lists filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string   $start_date_filter
 * @property ?string   $end_date_filter
 * @property ?int      $filtre_cotis_adh
 * @property int|false $filtre_cotis_children
 * @property string    $rstart_date_filter
 * @property string    $rend_date_filter
 * @property ?float    $max_amount
 */
class TransactionsList extends Pagination
{
    use DatesFilterHelper;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_MEMBER = 3;
    public const int ORDERBY_AMOUNT = 5;
    public const int ORDERBY_PAYMENT_TYPE = 7;
    public const int ORDERBY_ID = 8;

    //filters
    private ?string $start_date_filter = null;
    private ?string $end_date_filter = null;
    private ?int $filtre_cotis_adh = null;
    private int|false $filtre_cotis_children = false;
    private ?float $max_amount = null;

    /** @var array<string> */
    protected array $list_fields = [
        'start_date_filter',
        'end_date_filter',
        'filtre_cotis_adh',
        'filtre_cotis_children'
    ];

    /** @var array<string> */
    protected array $virtuals_list_fields = [
        'rstart_date_filter',
        'rend_date_filter'
    ];

    /**
     * Returns the field we want to default set order to
     */
    protected function getDefaultOrder(): int|string
    {
        return self::ORDERBY_DATE;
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
     */
    public function reinit(): void
    {
        parent::reinit();
        $this->start_date_filter = null;
        $this->end_date_filter = null;
        $this->filtre_cotis_adh = null;
        $this->filtre_cotis_children = false;
    }

    /**
     * Fields stored as integers
     *
     * @return array<string>
     */
    protected function getIntFilterFields(): array
    {
        return ['filtre_cotis_adh'];
    }
}
