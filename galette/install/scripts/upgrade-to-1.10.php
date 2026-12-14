<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Updates;

use Galette\DynamicFields\DynamicField;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\PaymentType;
use Galette\Updater\AbstractUpdater;
use Galette\Updater\PaymentTypesIdsFix;
use GalettePaypal\Paypal;

/**
 * Galette 1.1.0 upgrade script
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo110 extends AbstractUpdater
{
    use PaymentTypesIdsFix;

    protected ?string $db_version = '1.10';

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts('1.10');
    }

    /**
     * Update instructions
     */
    protected function update(): bool
    {
        //a user defined payment type may already use the id reserved for the new "Payment schedule" system type
        if (!$this->freeSystemPaymentTypesIds([PaymentType::SCHEDULED => 'payment schedule'])) {
            return false;
        }

        $this->zdb->beginTransaction();

        $results = $this->zdb->selectAll(DynamicField::TABLE);
        $results = $results->toArray();

        $mapping = [
            0 => 1, //DynamicField::PERM_USER_WRITE / 0 => FieldsConfig::USER_WRITE / 1
            2 => 3, //DynamicField::PERM_STAFF      / 2 => FieldsConfig::STAFF      / 3
            1 => 2, //DynamicField::PERM_ADMIN      / 1 => FieldsConfig::ADMIN      / 2
            3 => 4, //DynamicField::PERM_MANAGER    / 3 => FieldsConfig::MANAGER    / 4
            4 => 5 //DynamicField::PERM_USER_READ   / 4 => FieldsConfig::USER_READ  / 5
        ];

        $stmt = null;
        foreach ($results as $result) {
            if ($stmt === null) {
                $update = $this->zdb->update(DynamicField::TABLE);
                $update->set(['field_perm' => ':perm']);
                $update->where([DynamicField::PK => ':' . DynamicField::PK]);
                $stmt = $this->zdb->sql->prepareStatementForSqlObject($update);
            }

            $stmt->execute(
                [
                    'perm' => $mapping[$result['field_perm']],
                    DynamicField::PK => $result[DynamicField::PK]
                ]
            );
        }

        $this->zdb->commit();
        return true;
    }

    /**
     * Post stuff, if any.
     * Will be executed at the end.
     */
    protected function postUpdate(): bool
    {
        //migrate paypal plugin amounts - if plugin table is present
        if (!class_exists('\GalettePaypal\Paypal')) {
            return true;
        }

        $queries = $this->getPaypalAmounts('paypal_' . Paypal::TABLE);
        if (count($queries) > 0) {
            $this->storeContributionTypesAmounts($queries);
        }
        return true;
    }

    /**
     * Get paypal plugin amounts of each core contribution type
     *
     * @param string $table Paypal plugin amounts table
     *
     * @return array<int, array{id: int, amount: float}>
     */
    private function getPaypalAmounts(string $table): array
    {
        //get core contribution types
        $ct = new ContributionsTypes($this->zdb);
        $ctypes = $ct->getCompleteList();

        //get paypal amounts
        $results = $this->zdb->selectAll($table);
        $results = $results->toArray();

        $queries = [];
        foreach (array_keys($ctypes) as $k) {
            //for each entry in types, we want to get the associated amount
            foreach ($results as $paypal) {
                if ($paypal[ContributionsTypes::PK] == $k) {
                    $queries[] = [
                        'id'   => $k,
                        'amount' => (float)$paypal['amount']
                    ];
                }
            }
        }
        return $queries;
    }

    /**
     * Store contribution types amounts
     *
     * @param array<int, array{id: int, amount: float}> $queries amounts to store
     */
    private function storeContributionTypesAmounts(array $queries): void
    {
        $update = $this->zdb->update(ContributionsTypes::TABLE);
        $update->set(['amount' => ':amount']);
        $update->where([ContributionsTypes::PK => ':' . ContributionsTypes::PK]);
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($update);

        foreach ($queries as $q) {
            $stmt->execute(
                [
                    ContributionsTypes::PK => $q['id'],
                    'amount' => $q['amount']
                ]
            );
        }
    }
}
