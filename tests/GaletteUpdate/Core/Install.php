<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\BaseGaletteTestCase;

/**
 * Update tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Install extends BaseGaletteTestCase
{
    protected bool $db_transactions = false;
    protected string $app_mode = 'NEED_UPDATE';
    private string $latest_prefix = 'latest_galette_';
    /**
     * Set up tests
     */
    public function setUp(): void
    {
        global $galette_log_var;
        setlocale(LC_ALL, 'en_US');
        parent::setUp();
        $galette_log_var = null; //reset error messages after dependencies have been loaded - errors are specific to tests and can be ignored
    }

    /**
     * Test if current database version is supported
     */
    public function testDbSupport(): void
    {
        $this->assertTrue($this->zdb->isEngineSUpported());
    }

    /**
     * Test updates
     */
    public function testUpdates(): void
    {
        //update scripts run under installer context (see webroot/installer.php)
        global $installer;
        $installer = true; //phpcs:ignore SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable -- used in _T()

        $install = new \Galette\Core\Install();
        $update_scripts = \Galette\Core\Install::getUpdateScripts(
            GALETTE_BASE_PATH . '/install',
            $this->zdb->type_db,
            '0.6'
        );
        $this->assertGreaterThan(5, count($update_scripts));

        $install->setMode(\Galette\Core\Install::UPDATE);
        $errors = [];
        $install->setDbType($this->zdb->type_db, $errors);
        $this->assertSame([], $errors);

        $install->setInstalledVersion('0.60');
        $install->setTablesPrefix(PREFIX_DB);
        $exec = $install->executeScripts($this->zdb, GALETTE_BASE_PATH . '/install');

        $report = $install->getInitializationReport();
        foreach ($report as $entry) {
            $this->assertTrue(
                $entry['res'],
                ($entry['debug'] ?? '') . "\n" . ($entry['query'] ?? '')
            );
        }

        $this->assertTrue($exec);
        $this->assertSame(GALETTE_DB_VERSION, $this->zdb->getDbVersion());

        //on a properly versioned database, the installed version is detectable,
        //which lets the installer auto-skip the manual version selection step
        $this->assertNotFalse($install->getCurrentVersion($this->zdb));

        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Upgrading from 0.6 will soon be discontinued.'
        );
    }

    /**
     * Test updated database schema against fresh installed one
     */
    public function testUpdatedDatabase(): void
    {
        // Last database version is installed with `latest_galette_` prefix
        // Update database uses `galette_` prefix. Let's compare those two.

        $latest_prefix = $this->latest_prefix;
        $latest_db = new \Galette\Core\Db();
        $latest_metadata = \Laminas\Db\Metadata\Source\Factory::createSourceFromAdapter($latest_db->db);
        $latest_tables = $latest_db->getTables($latest_prefix);

        $db = new \Galette\Core\Db();
        $metadata = \Laminas\Db\Metadata\Source\Factory::createSourceFromAdapter($db->db);
        $tables = $db->getTables();

        //tables order does not matter
        sort($latest_tables);
        sort($tables);

        //make sure all tables are present
        $this->assertEquals(
            array_map(
                fn($table)
                    //table prefix differs
                    => str_replace($latest_prefix, PREFIX_DB, $table),
                $latest_tables
            ),
            $tables
        );

        foreach ($latest_tables as $latest_table_name) {
            $latest_table = $latest_metadata->getTable($latest_table_name);
            $latest_columns = $latest_table->getColumns();

            //table prefix differs
            $table_name = str_replace($latest_prefix, PREFIX_DB, $latest_table_name);

            foreach ($latest_columns as $latest_column) {
                try {
                    $column = $metadata->getColumn($latest_column->getName(), $table_name);
                } catch (\Exception $e) {
                    $this->fail($latest_column->getName() . ' | ' . $e->getMessage());
                }

                //table name differs
                $latest_column->setTableName($table_name);
                if ($default = $column->getColumnDefault()) {
                    $latest_column->setColumnDefault(str_replace($latest_prefix, PREFIX_DB, $default));
                }
                //position does not matter
                $column->setOrdinalPosition($latest_column->getOrdinalPosition());

                //Q&D fixes... :'(
                if (
                    !$db->isPostgres()
                    && $table_name === 'galette_cotisations'
                    && (
                        $latest_column->getName() === 'id_type_cotis'
                        || $latest_column->getName() === 'type_paiement_cotis'
                    )
                ) {
                    //dunno why default is not correct, 1.15-mysql upgrade does contain the correct statement.
                    $column->setColumnDefault(columnDefault: null);
                }

                $this->assertEquals(
                    $latest_column,
                    $column,
                    sprintf(
                        'Column %s.%s differs from latest version',
                        $table_name,
                        $latest_column->getName()
                    )
                );
            }

            //check constraints
            $latest_constraints = $this->getConstraints($latest_metadata, $latest_table_name);
            $constraints = $this->getConstraints($metadata, $table_name);

            $this->assertSame(
                count($latest_constraints),
                count($constraints),
                sprintf('Constraints count differs on %s!', $table_name) . print_r($constraints, return: true) . print_r($latest_constraints, return: true)
            );

            //constraint naming in mysql is not explicit, so we can't rely on it
            $install_constraints = [];
            foreach ($latest_constraints as $latest_constraint) {
                //not null postgresql constraints name may change - nullable is checked from DB column anyway.
                if ($this->zdb->isPostgres() && str_ends_with($latest_constraint->getName(), '_not_null')) {
                    continue;
                }

                $key = $this->buildConstraintKey($latest_constraint);
                $this->assertArrayNotHasKey(
                    $key,
                    $install_constraints,
                    sprintf(
                        'Constraint %s already exists :/',
                        $key
                    )
                );
                $install_constraints[$key] = $latest_constraint;
            }

            $fail_mapping = [];
            if ($this->zdb->isPostgres()) {
                //query to retrieve FKEY from information schema fails on updated database (while everything is OK looking at "\d table" command... :/
                $fail_mapping = [
                    'FOREIGN KEY-galette_adherents-id_statut--' => 'FOREIGN KEY-galette_adherents-id_statut-galette_statuts-id_statut',
                    'FOREIGN KEY-galette_adherents-parent_id--' => 'FOREIGN KEY-galette_adherents-parent_id-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_cotisations-id_adh--' => 'FOREIGN KEY-galette_cotisations-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_cotisations-id_type_cotis--' => 'FOREIGN KEY-galette_cotisations-id_type_cotis-galette_types_cotisation-id_type_cotis',
                    'FOREIGN KEY-galette_cotisations-trans_id--' => 'FOREIGN KEY-galette_cotisations-trans_id-galette_transactions-trans_id',
                    'FOREIGN KEY-galette_dynamic_fields-field_id--' => 'FOREIGN KEY-galette_dynamic_fields-field_id-galette_field_types-field_id',
                    'FOREIGN KEY-galette_groups_managers-id_adh--' => 'FOREIGN KEY-galette_groups_managers-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_groups_members-id_adh--' => 'FOREIGN KEY-galette_groups_members-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_mailing_history-mailing_sender--' => 'FOREIGN KEY-galette_mailing_history-mailing_sender-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_payments_schedules-id_cotis--' => 'FOREIGN KEY-galette_payments_schedules-id_cotis-galette_cotisations-id_cotis',
                    'FOREIGN KEY-galette_reminders-reminder_dest--' => 'FOREIGN KEY-galette_reminders-reminder_dest-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_searches-id_adh--' => 'FOREIGN KEY-galette_searches-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_socials-id_adh--' => 'FOREIGN KEY-galette_socials-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_tmppasswds-id_adh--' => 'FOREIGN KEY-galette_tmppasswds-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_transactions-id_adh--' => 'FOREIGN KEY-galette_transactions-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_twofactor-id_adh--' => 'FOREIGN KEY-galette_twofactor-id_adh-galette_adherents-id_adh',
                    'FOREIGN KEY-galette_twofactor_codes-id_adh--' => 'FOREIGN KEY-galette_twofactor_codes-id_adh-galette_adherents-id_adh'
                ];
            }
            $rules_fails = [];
            if (!$this->zdb->isPostgres()) {
                $rules_fails = [
                    'FOREIGN KEY-galette_fields_config-id_field_category-galette_fields_categories-id_field_category', // galette_fields_config_ibfk_1
                    'FOREIGN KEY-galette_groups-parent_group-galette_groups-id_group', // galette_groups_ibfk_1
                    'FOREIGN KEY-galette_groups_managers-id_group-galette_groups-id_group', // galette_groups_managers_ibfk_2
                    'FOREIGN KEY-galette_groups_members-id_group-galette_groups-id_group' // galette_groups_members_ibfk_2
                ];
            }
            foreach ($constraints as $constraint) {
                if ($this->zdb->isPostgres() && str_ends_with($constraint->getName(), '_not_null')) {
                    continue;
                }
                $key = $this->buildConstraintKey($constraint);
                if (isset($fail_mapping[$key])) {
                    $key = $fail_mapping[$key];
                }
                $this->assertArrayHasKey(
                    $key,
                    $install_constraints,
                    sprintf(
                        'Constraint %s not found :/',
                        $key
                    )
                );
                $latest_constraint = $install_constraints[$key];
                unset($install_constraints[$key]);

                $this->assertSame($constraint->getType(), $latest_constraint->getType());
                $this->assertSame($constraint->getColumns(), $latest_constraint->getColumns());

                if (!in_array($key, $fail_mapping)) {
                    $this->assertSame(
                        $constraint->getReferencedTableName() ?? '', //@phpstan-ignore nullCoalesce.expr (Laminas docs lies)
                        str_replace($latest_prefix, PREFIX_DB, $latest_constraint->getReferencedTableName() ?? ''), //@phpstan-ignore nullCoalesce.expr (Laminas docs lies)
                        sprintf(
                            'Constraint %1$s incorrect',
                            $key
                        )
                    );
                    $this->assertSame($constraint->getReferencedColumns(), $latest_constraint->getReferencedColumns());
                }

                if (in_array($key, $rules_fails)) {
                    //with mysql, some constraints created in the same update process are not yet available
                    //(not only in information_schema) when upgrading to 1.20... Key would be created twice.
                    //see commented lines in upgrade-to-1.20-mysql.sql
                    continue;
                }

                $this->checkFkeysRules($latest_constraint, $constraint, 'delete');
                $this->checkFkeysRules($latest_constraint, $constraint, 'update');
            }
        }
    }

    /**
     * Test data integrity after the 0.70 latin1 -> UTF-8 conversion.
     *
     * The 0.6 fixtures (tests/mysql_06.sql, tests/pgsql_06.sql) store accented
     * labels in latin1 (byte 0xe9 for "é") and MUST be loaded with a latin1
     * client (`mysql --default-character-set=latin1` / `PGCLIENTENCODING=LATIN1`),
     * as the CI does (see .github/workflows/ci-linux.yml). After the upgrade those
     * labels must read back as valid UTF-8 — neither mojibake nor double-encoded.
     */
    public function testUpdatedDatabaseContent(): void
    {
        // Read back over a dedicated connection (same pattern as
        // testUpdatedDatabase()) to be independent from the upgrade session.
        $db = new \Galette\Core\Db();

        $select = $db->select('statuts');
        $select->columns(['id_statut', 'libelle_statut']);
        $statuts = [];
        foreach ($db->execute($select) as $row) {
            $statuts[(int)$row->id_statut] = $row->libelle_statut;
        }

        $this->assertSame('Président', $statuts[1]);
        $this->assertSame('Trésorier', $statuts[2]);
        $this->assertSame('Secrétaire', $statuts[3]);
        $this->assertSame('Vice-président', $statuts[10]);

        $select = $db->select('types_cotisation');
        $select->columns(['id_type_cotis', 'libelle_type_cotis']);
        $types = [];
        foreach ($db->execute($select) as $row) {
            $types[(int)$row->id_type_cotis] = $row->libelle_type_cotis;
        }

        $this->assertSame('Cotisation annuelle réduite', $types[2]);
        $this->assertSame('Donation pécuniaire', $types[5]);

        // Byte-level guards: make double-encoding / mojibake failures unambiguous.
        $this->assertTrue(mb_check_encoding($statuts[1], 'UTF-8'));
        $this->assertSame(9, mb_strlen($statuts[1], 'UTF-8')); // "Président" = 9 chars
        $this->assertSame(10, strlen($statuts[1])); // one "é" = 2 bytes => 10 bytes
    }

    /**
     * Get table constraints
     *
     * MariaDB 12 uses the same foreign keys names ("1", "2", ...) in every table. Laminas does not check the table
     * when retrieving rules: columns are repeated, and rules may be those of another table.
     *
     * @param \Laminas\Db\Metadata\MetadataInterface $metadata Metadata source
     * @param string                                 $table    Table name
     *
     * @return array<\Laminas\Db\Metadata\Object\ConstraintObject>
     */
    private function getConstraints(\Laminas\Db\Metadata\MetadataInterface $metadata, string $table): array
    {
        $constraints = $metadata->getConstraints($table);
        if ($this->zdb->isPostgres()) {
            return $constraints;
        }

        $results = $this->zdb->db->query(
            'SELECT CONSTRAINT_NAME AS name, DELETE_RULE AS delete_rule, UPDATE_RULE AS update_rule'
            . ' FROM information_schema.REFERENTIAL_CONSTRAINTS'
            . ' WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table]
        );
        $rules = array_column($results->toArray(), column_key: null, index_key: 'name');

        foreach ($constraints as $constraint) {
            if ($constraint->isForeignKey()) {
                $constraint->setColumns(array_values(array_unique($constraint->getColumns())));
                $constraint->setReferencedColumns(array_values(array_unique($constraint->getReferencedColumns())));
                $constraint->setDeleteRule($rules[$constraint->getName()]['delete_rule']);
                $constraint->setUpdateRule($rules[$constraint->getName()]['update_rule']);
            }
        }
        return $constraints;
    }

    /**
     * Build constraint key since we can not rely on mysql ones
     *
     * @param \Laminas\Db\Metadata\Object\ConstraintObject $constraint Constraint from which key must be built
     */
    private function buildConstraintKey(\Laminas\Db\Metadata\Object\ConstraintObject $constraint): string
    {
        if ($constraint->isPrimaryKey() || $constraint->isUnique()) {
            return sprintf(
                '%s-%s-%s',
                $constraint->getType(),
                str_replace($this->latest_prefix, PREFIX_DB, $constraint->getTableName()),
                implode('|', $constraint->getColumns())
            );
        }
        if ($constraint->isForeignKey()) {
            return sprintf(
                '%s-%s-%s-%s-%s',
                $constraint->getType(),
                str_replace($this->latest_prefix, PREFIX_DB, $constraint->getTableName()),
                implode('|', $constraint->getColumns()),
                str_replace($this->latest_prefix, PREFIX_DB, $constraint->getReferencedTableName() ?? ''), //@phpstan-ignore nullCoalesce.expr (Laminas docs lies)
                implode('|', $constraint->getReferencedColumns())
            );
        }
        if ($constraint->isCheck()) {
            return sprintf(
                '%s-%s-%s',
                $constraint->getType(),
                str_replace($this->latest_prefix, PREFIX_DB, $constraint->getTableName()),
                $constraint->getCheckClause()
            );
        }

        throw new \RuntimeException('Unsupported constraint type ' . $constraint->getType());
    }

    /**
     * Check foreign keys rules
     *
     * @param \Laminas\Db\Metadata\Object\ConstraintObject $latest_constraint Constraint from installed database
     * @param \Laminas\Db\Metadata\Object\ConstraintObject $constraint        Constraint from updated database
     * @param string                                       $rule_type         Rule type (either 'update' or 'delete')
     */
    private function checkFkeysRules(
        \Laminas\Db\Metadata\Object\ConstraintObject $latest_constraint,
        \Laminas\Db\Metadata\Object\ConstraintObject $constraint,
        string $rule_type
    ): void {
        $method = 'get' . ucfirst($rule_type) . 'Rule';
        $rule = $constraint->$method();
        $latest_rule = $latest_constraint->$method();

        if (!$this->zdb->isPostgres() && $rule === \Laminas\Db\Metadata\Object\ConstraintKeyObject::FK_RESTRICT) {
            $rule = \Laminas\Db\Metadata\Object\ConstraintKeyObject::FK_NO_ACTION;
        }
        if (!$this->zdb->isPostgres() && $latest_rule === \Laminas\Db\Metadata\Object\ConstraintKeyObject::FK_RESTRICT) {
            $latest_rule = \Laminas\Db\Metadata\Object\ConstraintKeyObject::FK_NO_ACTION;
        }

        $this->assertSame(
            $rule,
            $latest_rule,
            sprintf(
                '%s constraint %s differs: %s - %s',
                $rule_type,
                $this->buildConstraintKey($constraint),
                $constraint->$method(),
                $latest_constraint->$method()
            )
        );
        $this->assertSame($constraint->getMatchOption(), $latest_constraint->getMatchOption());
        $this->assertSame($constraint->getCheckClause(), $latest_constraint->getCheckClause());
    }
}
