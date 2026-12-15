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
 * Checks of posted values shared by entities
 *
 * Using classes store errors in an $errors property.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property array<string> $errors
 */
trait ChecksHelper
{
    /**
     * Get errors
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get a posted value, trimmed
     *
     * @param string              $key    Field name
     * @param array<string,mixed> $values Posted values
     */
    protected function getPostedValue(string $key, array $values): mixed
    {
        if (!isset($values[$key])) {
            return null;
        }
        $value = $values[$key];
        if (is_string($value)) {
            $value = trim($value);
        }
        return $value;
    }

    /**
     * Posted amount, with a dot as decimal separator
     *
     * @param mixed $value Posted value
     */
    protected function getPostedAmount(mixed $value): string
    {
        //FIXME: this is a hack to allow comma as decimal separator
        return strtr((string)$value, ',', '.');
    }

    /**
     * Whether a posted value is a number greater than zero
     *
     * @param mixed $value Posted value
     */
    protected function isPositiveNumber(mixed $value): bool
    {
        return is_numeric($value) && $value > 0;
    }

    /**
     * Error for a mandatory field left empty
     *
     * @param string $label  Field label
     * @param string $anchor Anchor of the field in the form
     */
    protected function mandatoryFieldError(string $label, string $anchor): string
    {
        return sprintf(
            //TRANS: parameter is an HTML link to the field with its name
            _T('- Mandatory field %1$s empty.'),
            '<a href="#' . $anchor . '">' . $label . '</a>',
        );
    }

    /**
     * Log and return check result
     *
     * @param bool   $quiet       Log errors as information, for values checked again
     * @param string $errors_log  Message logged before errors list
     * @param string $success_log Message logged without errors
     *
     * @return true|array<string>
     */
    protected function getCheckResult(bool $quiet, string $errors_log, string $success_log): bool|array
    {
        if (count($this->errors) > 0) {
            Analog::log(
                $errors_log . print_r($this->errors, return: true),
                $quiet ? Analog::INFO : Analog::ERROR
            );
            return $this->errors;
        }

        Analog::log($success_log, Analog::DEBUG);
        return true;
    }
}
