<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Entity\PaymentType;
use Galette\Helpers\RepositoryDefaultsHelper;

/**
 * Payment types
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PaymentTypes extends Repository
{
    use RepositoryDefaultsHelper;

    /**
     * Get list
     *
     * @param bool $schedulable Types that can be used in schedules only
     *
     * @return array<int, PaymentType>
     */
    public function getList(bool $schedulable = true): array
    {
        try {
            $select = $this->zdb->select(PaymentType::TABLE, 'a');
            $select->order(PaymentType::PK);

            if ($schedulable === false || !$this->login->isAdmin() && !$this->login->isStaff()) {
                $select->where->notEqualTo('a.' . PaymentType::PK, PaymentType::SCHEDULED);
            }

            $types = [];
            $results = $this->zdb->execute($select);
            foreach ($results as $row) {
                $types[$row->type_id] = new PaymentType($this->zdb, $row);
            }
            return $types;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list payment types', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Add default payment types in database
     *
     * @param bool $check_first Check first if it seems initialized
     */
    public function installInit(bool $check_first = true): bool
    {
        return $this->initDefaults($check_first);
    }

    /**
     * Checks for missing payment types in the database
     */
    public function checkUpdate(): bool
    {
        return $this->addMissingDefaults();
    }

    /**
     * Insert default payment types
     *
     * @param array<int|string,mixed> $values Payment types names, by identifier
     */
    protected function insertDefaults(array $values): void
    {
        $insert = $this->zdb->insert(PaymentType::TABLE);
        $insert->values(
            [
                'type_id'   => ':type_id',
                'type_name' => ':type_name'
            ]
        );
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

        foreach ($values as $k => $v) {
            $value = [
                ':type_id'      => $k,
                ':type_name'    => $v
            ];
            $stmt->execute($value);
        }
    }

    /**
     * Identifier of a default payment type
     *
     * @param int|string $key     Key of the payment type in $defaults
     * @param mixed      $default Payment type name
     */
    protected function getDefaultId(int|string $key, mixed $default): int|string
    {
        return $key;
    }

    /**
     * Get defaults values
     *
     * @return array<int|string,mixed>
     */
    protected function loadDefaults(): array
    {
        if (!count($this->defaults)) {
            $paytype = new PaymentType($this->zdb);
            $this->defaults = $paytype->getSystemTypes(translated: false);
        }
        return parent::loadDefaults();
    }
}
