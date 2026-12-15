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
 * Documents list filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string $start_date_filter
 * @property ?string $end_date_filter
 * @property string  $raw_start_date_filter
 * @property string  $raw_end_date_filter
 * @property ?string $filename_filter
 * @property ?string $type_filter
 * @property ?string $visibility_filter
 */

class DocumentsList extends Pagination
{
    use DatesFilterHelper;

    public const int ORDERBY_DATE = 0;
    public const int ORDERBY_TYPE = 1;
    public const int ORDERBY_NAME = 2;
    public const int ORDERBY_ID = 3;

    //filters
    private ?string $start_date_filter = null;
    private ?string $end_date_filter = null;
    private ?string $filename_filter = null;
    private ?string $type_filter = null;
    private ?string $visibility_filter = null;

    /** @var array<string>  */
    protected array $list_fields = [
        'start_date_filter',
        'end_date_filter',
        'filename_filter',
        'type_filter',
        'visibility_filter',
    ];

    /** @var array<string>  */
    protected array $virtuals_list_fields = [
        'raw_start_date_filter',
        'raw_end_date_filter'
    ];

    /**
     * Returns the field we want to default set order to
     */
    protected function getDefaultOrder(): int|string
    {
        return self::ORDERBY_DATE;
    }

    /**
     * Reinit default parameters
     */
    public function reinit(): void
    {
        parent::reinit();
        $this->start_date_filter = null;
        $this->end_date_filter = null;
        $this->filename_filter = null;
        $this->type_filter = null;
        $this->visibility_filter = null;
    }
}
