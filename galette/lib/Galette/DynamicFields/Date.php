<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\DynamicFields;

use Analog\Analog;
use Galette\Core\Logs;
use Safe\DateTime;
use Galette\Core\Db;
use Galette\Entity\DynamicFieldsHandle;
use Throwable;

/**
 * Date field type
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class Date extends DynamicField
{
    /**
     * Default constructor
     *
     * @param Db   $zdb Database instance
     * @param ?int $id  Optional field id to load data
     */
    public function __construct(Db $zdb, ?int $id = null)
    {
        parent::__construct($zdb, $id);
        $this->has_data = true;
        $this->multi_valued = true;
    }

    /**
     * Get field type
     */
    public function getType(): int
    {
        return self::DATE;
    }

    /**
     * Prior to Galette 1.2.0, dynamic date fields were stored in their localized format
     * This method *tries* to fix that.
     *
     * @param Db $zdb Database instance
     */
    public static function resetLocalizedFormats(Db $zdb): bool
    {
        //get all date dynamic fields
        $select = $zdb->select(DynamicFieldsHandle::TABLE, 'fields');
        $select->join(
            ['def' => PREFIX_DB . DynamicField::TABLE],
            'fields.' . DynamicField::PK . '=def.' . DynamicField::PK,
            []
        );
        $select->where(['def.field_type' => self::DATE]);
        $results = $zdb->execute($select);
        $debug_dates = [];
        $updates = [];
        foreach ($results as $result) {
            $date = $result->field_val;
            $unique_key = sprintf(
                '%1$s-%2$s-%3$s-%4$s',
                $result->{DynamicFieldsHandle::PK},
                $result->{DynamicField::PK},
                $result->field_form,
                $result->val_index
            );
            $debug_dates[$unique_key] = [
                'id' => $unique_key,
                'original' => $date
            ];
            $d = \DateTime::createFromFormat('Y-m-d', $date);
            if ($d !== false) {
                $derrors = \DateTime::getLastErrors();
                if (!empty($derrors['warning_count'])) {
                    continue;
                }
                continue;
            }

            $d = self::parseLocalizedDate($date);
            if ($d !== null) {
                $updates[$unique_key] = [
                    'item' => $result,
                    'new_date' => $d->format('Y-m-d')
                ];
                $debug_dates[$unique_key]['replacement'] = $d->format('Y-m-d');
            }
        }

        if (!count($updates)) {
            //no dates found
            return true;
        }

        $zdb->beginTransaction();
        $update = $zdb->update(DynamicFieldsHandle::TABLE);
        $update->set(
            [
                'field_val'  => ':field_val'
            ]
        )->where
            ->equalTo(DynamicFieldsHandle::PK, ':' . DynamicFieldsHandle::PK)
            ->equalTo(DynamicField::PK, ':' . DynamicField::PK)
            ->equalTo('field_form', ':field_form')
            ->equalTo('val_index', ':val_index');
        $stmt = $zdb->sql->prepareStatementForSqlObject($update);
        foreach ($updates as $update) {
            $stmt->execute(
                [
                    'field_val'  => $update['new_date'],
                    DynamicFieldsHandle::PK => $update['item']->{DynamicFieldsHandle::PK},
                    DynamicField::PK => $update['item']->{DynamicField::PK},
                    'field_form' => $update['item']->field_form,
                    'val_index' => $update['item']->val_index
                ]
            );
        }
        $zdb->commit();
        Analog::log(
            sprintf(
                "Dynamic dates updated, %1\$s row(s) affected on %2\$s found.\n%3\$s",
                count($updates),
                $results->count(),
                print_r($debug_dates, return: true)
            ),
            Analog::INFO
        );

        return true;
    }

    /**
     * Parse a date stored in one of the possible localized formats
     *
     * @param string $date Stored date
     *
     * @return ?\DateTime Parsed date, null if no format matches
     */
    private static function parseLocalizedDate(string $date): ?\DateTime
    {
        $possible_formats = [
            'd/m/Y',
            'd-m-Y',
            'd.m.Y',
            'Y/m/d',
            'Y.m.d',
            'm/d/Y',
            'm.d.Y'
        ];

        foreach ($possible_formats as $format) {
            $d = \DateTime::createFromFormat($format, $date);
            if ($d !== false) {
                $derrors = \DateTime::getLastErrors();
                if (empty($derrors['warning_count'])) {
                    return $d;
                }
            }
        }

        return null;
    }

    /**
     * Get value to display for a field
     *
     * @param mixed $value Raw value to get displayed
     */
    public function getDisplayValue(mixed $value): string
    {
        if (empty($value)) {
            return '';
        }
        try {
            $date = new DateTime($value);
            return $date->format(__('Y-m-d'));
        } catch (Throwable $e) {
            //oops, we've got a bad date :/
            Logs::exception(
                $e,
                'Bad date (' . $value . ')',
                Analog::INFO
            );
            return $value;
        }
    }
}
