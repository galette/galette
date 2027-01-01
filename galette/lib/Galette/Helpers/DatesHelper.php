<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use DateTime;
use Exception;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;

/**
 * Entity helper trait
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

trait DatesHelper
{
    /**
     * Builds a Date
     *
     * @param string $value Date to build
     */
    protected function buildDate(string $value): string
    {
        //first, try with localized date
        $date = DateTime::createFromFormat(__("Y-m-d"), $value);
        if ($date === false) {
            //try with non localized date
            $date = DateTime::createFromFormat("Y-m-d", $value);
            if ($date === false) {
                throw new Exception('Incorrect format');
            }
        }
        $derrors = DateTime::getLastErrors();
        if (!empty($derrors['warning_count'])) {
            throw new Exception('Incorrect date ' . implode("\n", $derrors['warnings']));
        }

        return $date->format('Y-m-d');
    }

    /**
     * Set a Date
     *
     * @param string $field Field to store date
     * @param string $value Date to store
     */
    protected function setDate(string $field, string $value): self
    {
        try {
            //@phpstan-ignore function.alreadyNarrowedType
            $fieldPropertyName = method_exists($this, 'getFieldPropertyName') ? $this->getFieldPropertyName($field) : $field;
            $this->$fieldPropertyName = $this->buildDate($value);
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Wrong date format. field: ' . $field
                . ', value: ' . $value . ', expected fmt: '
                . __("Y-m-d"),
                Analog::INFO
            );

            //@phpstan-ignore function.alreadyNarrowedType
            $fieldLabel = method_exists($this, 'getFieldLabel') ? $this->getFieldLabel($field) : $field;

            $this->errors[] = sprintf(
                //TRANS: %1$s is the date format, %2$s is the field name
                _T('- Wrong date format (%1$s) for %2$s!'),
                __("Y-m-d"),
                $fieldLabel
            );
        }

        return $this;
    }

    /**
     * Set a Date for filtering
     *
     * @param string $field Field to store date
     * @param string $value Date to store
     * @param bool   $start Is a start date (or is a end date))
     */
    protected function setFilterDate(string $field, string $value, bool $start): self
    {
        $formats = $this->getFilterDateFormats();

        try {
            if ($value === '') {
                $this->$field = null;
                return $this;
            }

            $date = $this->parseFilterDate($value, $start);
            if ($date !== null) {
                $this->$field = $date;
                return $this;
            }

            $label = $start === true ? _T("start date filter") : _T("end date filter");

            throw new Exception(
                sprintf(
                    //TRANS: %1$s is field name, %2$s is list of known date formats
                    _T('Unknown date format for %1$s.<br/>Know formats are: %2$s'),
                    $label,
                    implode(', ', $formats)
                )
            );
        } catch (Throwable $e) {
            Analog::log(
                'Wrong date format. field: ' . $field
                . ', value: ' . $value . ', known formats: '
                . implode(', ', $formats) . ' | ' . $e->getMessage(),
                Analog::INFO
            );

            $fieldLabel = $start === true ? _T("start date filter") : _T("end date filter");

            $this->errors[] = sprintf(
                //TRANS: %1$s is the date format, %2$s is the field name
                _T('- Wrong date format (%1$s) for %2$s!'),
                implode(', ', $formats),
                $fieldLabel
            );

            throw $e;
        }
    }

    /**
     * Parse a date used for filtering
     *
     * A year or a month is expanded to its first day for a start date,
     * to its last day for an end date.
     *
     * @param string $value Date to parse, ISO or in a localized format
     * @param bool   $start Is a start date (or is a end date)
     *
     * @return ?string Date as Y-m-d, null if the value matches no known format
     */
    private function parseFilterDate(string $value, bool $start): ?string
    {
        //ISO format first, as stored in saved searches whatever the language
        $iso = \DateTime::createFromFormat('!Y-m-d', $value);
        if ($iso !== false && $iso->format('Y-m-d') === $value) {
            return $value;
        }

        $y = \DateTime::createFromFormat(__("Y"), $value);
        if ($y !== false) {
            return $y->setDate(
                (int)$y->format('Y'),
                $start ? 1 : 12,
                $start ? 1 : 31
            )->format('Y-m-d');
        }

        //"!" to not use the current day, that may not exist in the wanted month
        $ym = $this->createValidFilterDate('!' . __("Y-m"), $value);
        if ($ym !== null) {
            return $ym->setDate(
                (int)$ym->format('Y'),
                (int)$ym->format('m'),
                $start ? 1 : (int)$ym->format('t')
            )->format('Y-m-d');
        }

        return $this->createValidFilterDate(__("Y-m-d"), $value)?->format('Y-m-d');
    }

    /**
     * Create a date from given format, rejecting (and logging) dates with warnings
     *
     * @param string $format Date format
     * @param string $value  Date to parse
     */
    private function createValidFilterDate(string $format, string $value): ?\DateTime
    {
        $date = \DateTime::createFromFormat($format, $value);
        if ($date === false) {
            return null;
        }

        $derrors = \DateTime::getLastErrors();
        if (!empty($derrors['warning_count'])) {
            Analog::log(
                'Invalid date: ' . implode("\n", $derrors['warnings']),
                Analog::ERROR
            );
            return null;
        }

        return $date;
    }

    /**
     * Localized date formats accepted for filtering
     *
     * @return string[]
     */
    private function getFilterDateFormats(): array
    {
        return [
            __("Y"),
            __("Y-m"),
            __("Y-m-d"),
        ];
    }

    /**
     * Get a date
     *
     * @param string $field      Field name to retrieve
     * @param bool   $formatted  Get formatted date, or DateTime object
     * @param bool   $translated Get translated or db value
     *
     * @return ($formatted is true ? ?string : ?\Safe\DateTime)
     */
    public function getDate(string $field, bool $formatted = true, bool $translated = true): string|\Safe\DateTime|null
    {
        //@phpstan-ignore-next-line function.alreadyNarrowedType
        $fieldPropertyName = method_exists($this, 'getFieldPropertyName') ? $this->getFieldPropertyName($field) : $field;

        if ($this->$fieldPropertyName !== null && $this->$fieldPropertyName != '') {
            try {
                $date = new \Safe\DateTime($this->$fieldPropertyName);
                if ($formatted === false) {
                    return $date;
                }
                if ($translated === false) {
                    return $date->format('Y-m-d');
                }
                return $date->format(__('Y-m-d'));
            } catch (Throwable $e) {
                //oops, we've got a bad date :/
                Logs::exception(
                    $e,
                    'Bad date (' . $this->$fieldPropertyName . ')',
                    Analog::INFO
                );
                return $formatted ? $this->$fieldPropertyName : null;
            }
        }

        return null;
    }
}
