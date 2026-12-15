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
 * History lists filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string $start_date_filter
 * @property ?string $raw_start_date_filter
 * @property ?string $end_date_filter
 * @property ?string $raw_end_date_filter
 * @property ?string $user_filter
 * @property ?string $action_filter
 */

class HistoryList extends Pagination
{
    use DatesFilterHelper;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_IP = 1;
    public const int ORDERBY_USER = 2;
    public const int ORDERBY_ACTION = 3;

    //filters
    protected ?string $start_date_filter = null;
    protected ?string $end_date_filter = null;
    private ?string $user_filter = null;
    private ?string $action_filter = null;

    /** @var array<string>  */
    protected array $list_fields = [
        'start_date_filter',
        'raw_start_date_filter',
        'end_date_filter',
        'raw_end_date_filter',
        'user_filter',
        'action_filter'
    ];

    /** @var array<string> */
    protected array $virtuals_list_fields = [];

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
        $this->user_filter = null;
        $this->action_filter = null;
    }
}
