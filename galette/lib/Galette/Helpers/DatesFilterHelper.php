<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use Analog\Analog;

/**
 * Magic accessors of lists filters on a period
 *
 * Filters using it extend Pagination, and list their own fields in
 * $list_fields, and the computed ones in $virtuals_list_fields. The period
 * is read localized from start_date_filter and end_date_filter, and in ISO
 * format from either rstart_date_filter and rend_date_filter, or
 * raw_start_date_filter and raw_end_date_filter: both names are used by
 * templates.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @internal
 */
trait DatesFilterHelper
{
    use DatesHelper;

    /**
     * Fields stored as integers
     *
     * @return array<string>
     */
    protected function getIntFilterFields(): array
    {
        return [];
    }

    /**
     * Names of the fields the list can be filtered on
     *
     * @return array<string>
     */
    protected function getFilterFields(): array
    {
        return array_diff($this->list_fields, ['selected']);
    }

    /**
     * Is a field one of the filter's own, or a computed one
     *
     * @param string $name Field name
     */
    private function isFilterField(string $name): bool
    {
        return in_array($name, $this->list_fields)
            || in_array($name, $this->virtuals_list_fields);
    }

    /**
     * Global getter method
     *
     * @param string $name name of the property we want to retrieve
     *
     * @return mixed the called property
     */
    public function __get(string $name): mixed
    {
        if (in_array($name, $this->pagination_fields)) {
            return parent::__get($name);
        }

        if ($this->isFilterField($name)) {
            return match ($name) {
                'start_date_filter', 'end_date_filter' => $this->getDate($name),
                'rstart_date_filter', 'raw_start_date_filter' => $this->getDate(
                    'start_date_filter',
                    formatted: true,
                    translated: false
                ),
                'rend_date_filter', 'raw_end_date_filter' => $this->getDate(
                    'end_date_filter',
                    formatted: true,
                    translated: false
                ),
                default => $this->$name,
            };
        }

        throw new \RuntimeException(
            sprintf(
                'Unable to get property "%s::%s"!',
                static::class,
                $name
            )
        );
    }

    /**
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __isset(string $name): bool
    {
        return in_array($name, $this->pagination_fields) || $this->isFilterField($name);
    }

    /**
     * Global setter method
     *
     * @param string $name  name of the property we want to assign a value to
     * @param mixed  $value a relevant value for the property
     */
    public function __set(string $name, mixed $value): void
    {
        if (in_array($name, $this->pagination_fields)) {
            parent::__set($name, $value);
            return;
        }

        Analog::log(
            '[' . static::class . '] Setting property `' . $name . '`',
            Analog::DEBUG
        );

        if ($name === 'selected') {
            //a posted selection must never reach a query as anything
            //but a list of positive integers
            $value = is_array($value) ? array_values(array_unique(array_filter(
                array_map(intval(...), array_filter($value, is_scalar(...))),
                static fn(int $id): bool => $id > 0
            ))) : [];
        }

        if ($name === 'start_date_filter' || $name === 'end_date_filter') {
            $this->setFilterDate($name, $value, $name === 'start_date_filter');
        } elseif (in_array($name, $this->getIntFilterFields())) {
            $this->$name = (int)$value;
        } else {
            $this->$name = $value;
        }
    }
}
