<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Updates;

use Analog\Analog;
use Galette\Core\L10n;
use Galette\Core\Preferences;
use Galette\Updater\AbstractUpdater;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Metadata\Source\Factory;

/**
 * Galette 1.2.0 upgrade script
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo120 extends AbstractUpdater
{
    protected ?string $db_version = '1.20';
    /**
     * Foreign keys dropped, then created again once columns types have been changed
     *
     * @var array<array<string, string>>
     */
    protected array $reworked_fkeys = [];
    /**
     * Foreign keys dropped, then created again from SQL script
     *
     * @var array<array<string, string>>
     */
    private array $dropped_fkeys = [];
    /**
     * Columns whose foreign keys are created from SQL script
     *
     * @var array<string, array<string>>
     */
    private array $script_fkeys = [
        'adherents' => ['id_statut', 'titre_adh', 'parent_id'],
        'cotisations' => ['id_type_cotis', 'id_adh', 'trans_id', 'type_paiement_cotis'],
        'dynamic_fields' => ['field_id'],
        'groups_managers' => ['id_adh'],
        'groups_members' => ['id_adh'],
        'mailing_history' => ['mailing_sender'],
        'reminders' => ['reminder_dest'],
        'tmppasswds' => ['id_adh'],
        'transactions' => ['id_adh', 'type_paiement_trans'],
    ];

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts($this->db_version);
    }

    /**
     * Pre stuff, if any.
     * Will be executed first.
     */
    protected function preUpdate(): bool
    {
        if ($this->zdb->isPostgres()) {
            return true;
        }
        $tables = $this->zdb->getTables();
        $fkeys_tables = [
            PREFIX_DB . 'groups',
            PREFIX_DB . 'fields_categories'
        ];
        foreach ($this->getMysqlFkeys() as $fkey) {
            if (!in_array($fkey['table_name'], $tables, strict: true)) {
                continue;
            }
            $table = substr($fkey['table_name'], strlen(PREFIX_DB));
            if (in_array($fkey['referenced_table'], $fkeys_tables, strict: true)) {
                $this->reworked_fkeys[] = $fkey;
            } elseif (in_array($fkey['column_name'], $this->script_fkeys[$table] ?? [], strict: true)) {
                $this->dropped_fkeys[] = $fkey;
            }
        }

        return true;
    }

    /**
     * Get existing foreign keys on MySQL/MariaDB
     *
     * Names are chosen by the server, and MariaDB 12 uses the same ones ("1", "2", ...) in every table.
     * Laminas metadata do not check the table when retrieving rules, and would mix them up.
     *
     * @return array<array<string, string>>
     */
    private function getMysqlFkeys(): array
    {
        $results = $this->zdb->db->query(
            'SELECT kcu.TABLE_NAME AS table_name, kcu.CONSTRAINT_NAME AS constraint_name,'
            . ' kcu.COLUMN_NAME AS column_name, kcu.REFERENCED_TABLE_NAME AS referenced_table,'
            . ' kcu.REFERENCED_COLUMN_NAME AS referenced_column,'
            . ' rc.DELETE_RULE AS delete_rule, rc.UPDATE_RULE AS update_rule'
            . ' FROM information_schema.KEY_COLUMN_USAGE kcu'
            . ' INNER JOIN information_schema.REFERENTIAL_CONSTRAINTS rc'
            . ' ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA'
            . ' AND rc.TABLE_NAME = kcu.TABLE_NAME'
            . ' AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME'
            . ' WHERE kcu.TABLE_SCHEMA = DATABASE() AND kcu.ORDINAL_POSITION = 1'
            . ' ORDER BY kcu.TABLE_NAME, kcu.CONSTRAINT_NAME',
            Adapter::QUERY_MODE_EXECUTE
        );
        return $results->toArray();
    }

    /**
     * Update instructions
     */
    protected function update(): bool
    {
        foreach (array_merge($this->reworked_fkeys, $this->dropped_fkeys) as $fkey) {
            $this->zdb->db->query(
                sprintf(
                    'ALTER TABLE %s DROP FOREIGN KEY `%s`;',
                    $fkey['table_name'],
                    $fkey['constraint_name']
                ),
                Adapter::QUERY_MODE_EXECUTE
            );
        }

        if ($this->zdb->isPostgres()) {
            //some FKEY are missing on CI, but seem present on standard updated databases.
            //I've not been able to find why, and already spent too much time on this - this is a workaround
            $this->deletePsqlFkeys();
            $this->createMissingPsqlFkeys();
        } else {
            $this->addMysqlL10nSums();
        }

        return true;
    }

    /**
     * Add and fill translations checksums on MySQL/MariaDB
     *
     * Done from PHP since MySQL 9.6 removed the MD5() function.
     */
    private function addMysqlL10nSums(): void
    {
        $this->zdb->db->query(
            sprintf(
                'ALTER TABLE %s ADD text_orig_sum varchar(40) NOT NULL',
                PREFIX_DB . L10n::TABLE
            ),
            Adapter::QUERY_MODE_EXECUTE
        );

        $select = $this->zdb->select(L10n::TABLE);
        $select->columns(['text_orig', 'text_locale']);
        $translations = $this->zdb->execute($select)->toArray();

        foreach ($translations as $translation) {
            $update = $this->zdb->update(L10n::TABLE);
            $update
                ->set(['text_orig_sum' => md5((string)$translation['text_orig'])])
                ->where([
                    'text_orig' => $translation['text_orig'],
                    'text_locale' => $translation['text_locale']
                ]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Handle PostgreSQL possible missing foreign keys
     */
    private function deletePsqlFkeys(): void
    {
        try {
            $query = sprintf(
                'ALTER TABLE %s DROP CONSTRAINT IF EXISTS type_paiement_trans_fkey',
                PREFIX_DB . \Galette\Entity\Transaction::TABLE
            );
            $this->zdb->db->query($query, Adapter::QUERY_MODE_EXECUTE);
        } catch (\PDOException $e) { // @phpstan-ignore catch.neverThrown (false positive with PHP < 8.4)
            Analog::log(
                $e->getMessage(),
                Analog::INFO
            );
        }
    }

    /**
     * Handle PostgreSQL possible missing foreign keys
     */
    private function createMissingPsqlFkeys(): void
    {
        $fkeys = [
            'cotisations_id_adh_fkey' => [
                'table' => \Galette\Entity\Contribution::TABLE,
                'fktable' => \Galette\Entity\Adherent::TABLE,
                'fkcolumn' => \Galette\Entity\Adherent::PK,
            ],
            'cotisations_id_type_cotis_fkey' => [
                'table' => \Galette\Entity\Contribution::TABLE,
                'fktable' => \Galette\Entity\ContributionsTypes::TABLE,
                'fkcolumn' => \Galette\Entity\ContributionsTypes::PK,
            ],
            'cotisations_trans_id_fkey' => [
                'table' => \Galette\Entity\Contribution::TABLE,
                'fktable' => \Galette\Entity\Transaction::TABLE,
                'fkcolumn' => \Galette\Entity\Transaction::PK,
            ],
            'dynamic_fields_field_id_fkey' => [
                'table' => \Galette\Entity\DynamicFieldsHandle::TABLE,
                'fktable' => \Galette\DynamicFields\DynamicField::TABLE,
                'fkcolumn' => \Galette\DynamicFields\DynamicField::PK,
            ],
            'transactions_id_adh_fkey' => [
                'table' => \Galette\Entity\Transaction::TABLE,
                'fktable' => \Galette\Entity\Adherent::TABLE,
                'fkcolumn' => \Galette\Entity\Adherent::PK,
            ],
            'transactions_type_paiement_trans_fkey' => [
                'table' => \Galette\Entity\Transaction::TABLE,
                'fktable' => \Galette\Entity\PaymentType::TABLE,
                'tablefkcolumn' => 'type_paiement_trans',
                'fkcolumn' => \Galette\Entity\PaymentType::PK,
            ]
        ];
        foreach ($fkeys as $fkey => $params) {
            $query = sprintf(
                'ALTER TABLE %1$s ADD CONSTRAINT %2$s FOREIGN KEY (%3$s) REFERENCES %4$s(%5$s)  ON DELETE RESTRICT ON UPDATE CASCADE;',
                PREFIX_DB . $params['table'],
                PREFIX_DB . $fkey,
                $params['tablefkcolumn'] ?? $params['fkcolumn'],
                PREFIX_DB . $params['fktable'],
                $params['fkcolumn']
            );
            try {
                $this->zdb->db->query($query, Adapter::QUERY_MODE_EXECUTE);
            } catch (\PDOException $e) { // @phpstan-ignore catch.neverThrown (false positive with PHP < 8.4)
                if ($e->getCode() == 42710) { // duplicate object: constraint already exists; ignore.
                    Analog::log(
                        $e->getMessage(),
                        Analog::INFO
                    );
                } else {
                    throw $e;
                }
            }
        }
    }

    /**
     * Post stuff, if any.
     * Will be executed at the end.
     */
    protected function postUpdate(): bool
    {
        $metadata = Factory::createSourceFromAdapter($this->zdb->db);
        foreach ($this->reworked_fkeys as $reworked_fkey) {
            //core tables should be OK at this point, but plugin ones may have references with old datatype, they must be updated.
            $column = $metadata->getColumn($reworked_fkey['column_name'], $reworked_fkey['table_name']);
            if (!$column->isNumericUnsigned()) {
                $query = sprintf(
                    'ALTER TABLE %1$s CHANGE %2$s %2$s INT UNSIGNED',
                    $reworked_fkey['table_name'],
                    $column->getName()
                );
                if (!$column->isNullable()) {
                    $query .= ' NOT NULL';
                }
                if ($column->getColumnDefault()) {
                    $query .= ' DEFAULT ' . $column->getColumnDefault();
                }
                Analog::log(
                    'Updating column ' . $column->getName() . ' in table ' . $reworked_fkey['table_name'],
                    Analog::WARNING
                );
                $this->zdb->db->query($query, Adapter::QUERY_MODE_EXECUTE);
            }
            $this->zdb->db->query(
                sprintf(
                    'ALTER TABLE %s ADD FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s;',
                    $reworked_fkey['table_name'],
                    $reworked_fkey['column_name'],
                    $reworked_fkey['referenced_table'],
                    $reworked_fkey['referenced_column'],
                    $reworked_fkey['delete_rule'],
                    $reworked_fkey['update_rule']
                ),
                Adapter::QUERY_MODE_EXECUTE
            );
        }

        //handle preferences
        $preferences = new Preferences($this->zdb);

        $delete_prefs = [];
        if ($preferences->pref_log) { //@phpstan-ignore property.notFound
            $delete_prefs[] = 'pref_log';
        }
        if ($preferences->pref_show_id) { //@phpstan-ignore property.notFound
            $delete_prefs[] = 'pref_show_id';
        }

        if ($preferences->pref_publicpages_visibility) { //@phpstan-ignore property.notFound
            $pref_publicpages_visibility = $preferences->pref_publicpages_visibility;
            $update = $this->zdb->update(Preferences::TABLE);
            $update
                ->set(['val_pref' => $pref_publicpages_visibility])
                ->where->in(
                    'nom_pref',
                    [
                        'pref_publicpages_visibility_generic',
                        'pref_publicpages_visibility_memberslist',
                        'pref_publicpages_visibility_membersgallery',
                        'pref_publicpages_visibility_documents'
                    ]
                );
            $this->zdb->execute($update);
            $delete_prefs[] = 'pref_publicpages_visibility';
        }

        if ($delete_prefs) {
            $delete = $this->zdb->delete(Preferences::TABLE);
            $delete->where->in('nom_pref', $delete_prefs);
            $this->zdb->execute($delete);
        }

        return true;
    }
}
