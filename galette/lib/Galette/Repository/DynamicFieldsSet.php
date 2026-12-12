<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use ArrayObject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\RowsCache;
use Galette\DynamicFields\Choice;
use Galette\DynamicFields\DynamicField;
use Galette\DynamicFields\Text;
use Galette\Entity\DynamicFieldsHandle;
use Galette\Entity\FieldsConfig;

/**
 * Dynamic field descriptors set
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class DynamicFieldsSet
{
    /**
     * Main constructor
     *
     * @param Db    $zdb   Database instance
     * @param Login $login Login instance
     */
    public function __construct(private readonly Db $zdb, private readonly Login $login)
    {
    }

    /**
     * Get form names and associated classes
     *
     * @return array<string, class-string<\Galette\Entity\Adherent|\Galette\Entity\Contribution|\Galette\Entity\Transaction|\Galette\Core\Preferences>>
     */
    public static function getClasses(): array
    {
        return [
            'adh' => \Galette\Entity\Adherent::class,
            'contrib' => \Galette\Entity\Contribution::class,
            'trans' => \Galette\Entity\Transaction::class,
            'prefs' => \Galette\Core\Preferences::class
        ];
    }

    /**
     * Get fields list for one form
     *
     * @param string $form_name    Form name
     * @param bool   $inaccessible Include fields nobody can see, for configuration
     *
     * @return DynamicField[]
     */
    public function getList(string $form_name, bool $inaccessible = false): array
    {
        //every form of a list item looks its fields up: read them once
        $results = array_filter(
            RowsCache::all($this->zdb, DynamicField::TABLE, DynamicField::PK),
            fn(ArrayObject $r): bool => $r['field_form'] === $form_name
        );
        //rows come by primary key, keep it for fields at the same index
        uasort($results, fn(ArrayObject $a, ArrayObject $b): int => (int)$a['field_index'] <=> (int)$b['field_index']);
        $access_level = $this->login->getAccessLevel();

        $fields = [];
        if (count($results) > 0) {
            foreach ($results as $r) {
                /** @var ArrayObject<string, int|string> $r */
                $df = DynamicField::getFieldType($this->zdb, (int)$r['field_type']);
                $df->loadFromRS($r);
                if (
                    !$df->isAccessible($access_level)
                    && !($inaccessible && $df->getPermission() === FieldsConfig::NOBODY)
                ) {
                    continue;
                }
                $fields[$r[DynamicField::PK]] = $df;
            }
        }
        return $fields;
    }

    /**
     * Get dynamic fields values of several items, occurrences in their order
     *
     * @param string     $form_name Form name
     * @param array<int> $ids       Items ids
     * @param array<int> $fields    Dynamic fields ids
     *
     * @return array<int, array<int, array<int, string>>> values per field and item id
     */
    public function getValuesFor(string $form_name, array $ids, array $fields): array
    {
        $values = [];
        if (count($ids) === 0 || count($fields) === 0) {
            return $values;
        }

        $select = $this->zdb->select(DynamicFieldsHandle::TABLE);
        $select->columns([DynamicFieldsHandle::PK, DynamicField::PK, 'field_val']);
        $select->where(['field_form' => $form_name]);
        $select->where->in(DynamicField::PK, $fields);
        $select->where->in(DynamicFieldsHandle::PK, $ids);
        $select->order([DynamicFieldsHandle::PK, DynamicField::PK, 'val_index']);

        foreach ($this->zdb->execute($select) as $row) {
            $values[(int)$row->{DynamicField::PK}][(int)$row->{DynamicFieldsHandle::PK}][]
                = (string)$row->field_val;
        }

        return $values;
    }

    /**
     * Get the text value of a dynamic field, as exported
     *
     * @param DynamicField $field Dynamic field
     * @param string       $value Stored value
     */
    public static function getTextValue(DynamicField $field, string $value): string
    {
        if ($field instanceof Text) {
            //raw text, display value is HTML
            return $value;
        }

        if ($field instanceof Choice) {
            //imported values may have been stored as text instead of an index
            $choices = $field->getValues();
            return is_array($choices) && isset($choices[$value]) ? (string)$choices[$value] : $value;
        }

        return $field->getDisplayValue($value);
    }
}
