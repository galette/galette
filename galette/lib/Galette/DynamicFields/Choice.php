<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\DynamicFields;

use Galette\Core\Db;

/**
 * Choice dynamic field
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class Choice extends DynamicField
{
    /** Suffix of the form field posting every picked value of a multiple choice */
    public const string MULTIPLE_VALUES = 'values';

    /**
     * Default constructor
     *
     * @param Db   $zdb Database instance
     * @param ?int $id  Optional field id to load data
     */
    public function __construct(Db $zdb, ?int $id = null)
    {
        $this->specifications = new ChoiceSpecifications();
        $this->has_data = true;
        $this->fixed_values = true;
        $this->multi_valued = true;
        parent::__construct($zdb, $id);
    }

    /**
     * Get field type
     */
    public function getType(): int
    {
        return self::CHOICE;
    }

    /**
     * Get value to display for a field
     *
     * @param mixed $value Raw value to get displayed
     */
    public function getDisplayValue(mixed $value): string
    {
        return $this->values[$value ?? ''] ?? '';
    }

    /**
     * Whether several values can be picked at once
     *
     * A repeatable choice field is shown as a single multiple selection list,
     * each picked value being stored as an occurrence.
     */
    public function isMultiple(): bool
    {
        return $this->isRepeatable();
    }
}
