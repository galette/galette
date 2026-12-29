<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\BaseGaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Database tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Db extends BaseGaletteTestCase
{
    /**
     * Test constructor
     */
    public function testConstructor(): void
    {
        $db = new \Galette\Core\Db();
        $type = $db->type_db;
        $this->assertSame(TYPE_DB, $type);

        $dsn = [
            'TYPE_DB'   => TYPE_DB,
            'USER_DB'   => USER_DB,
            'PWD_DB'    => PWD_DB,
            'HOST_DB'   => HOST_DB,
            'PORT_DB'   => PORT_DB,
            'NAME_DB'   => NAME_DB
        ];
        $db = new \Galette\Core\Db($dsn);

        $is_pg = $db->isPostgres();
        $type = $db->type_db;

        switch (TYPE_DB) {
            case 'pgsql':
                $this->assertTrue($is_pg);
                $this->assertSame(\Galette\Core\Db::PGSQL, $type);
                break;
            case \Galette\Core\Db::MYSQL:
                $this->assertFalse($is_pg);
                $this->assertSame(\Galette\Core\Db::MYSQL, $type);
                break;
        }

        $exception_thrown = false;
        try {
            $dsn['TYPE_DB'] = 'DOES_NOT_EXISTS';
            new \Galette\Core\Db($dsn);
        } catch (\Exception) {
            $exception_thrown = true;
        }
        $this->assertTrue($exception_thrown);
        $this->expectLogEntry(
            \Analog\Analog::ALERT,
            '[Db] Error (0) | Type DOES_NOT_EXISTS not known'
        );
    }

    /**
     * Test database connectivity
     */
    public function testConnectivity(): void
    {
        $res = $this->zdb->testConnectivity(
            type: TYPE_DB,
            user: USER_DB,
            pass: PWD_DB,
            host: HOST_DB,
            port: PORT_DB,
            db: NAME_DB
        );
        $this->assertTrue($res);
    }

    /**
     * Test database grants
     */
    public function testGrant(): void
    {
        $db = new \Galette\Core\Db();
        $db->dropTestTable();

        $expected = [
            'create' => true,
            'insert' => true,
            'select' => true,
            'update' => true,
            'delete' => true,
            'drop'   => true
        ];
        $result = $db->grantCheck();

        $this->assertSame($expected, $result);

        //in update mode, we need alter
        $result = $db->grantCheck('u');

        $expected['alter'] = true;
        $this->assertSame($result, $expected);
    }

    /**
     * Test a test table left by a previous grants check is dropped
     */
    public function testDropTestTable(): void
    {
        //own connection: DDL would commit the test transaction on MySQL
        $db = new \Galette\Core\Db();
        $db->db->query(
            'CREATE TABLE galette_test (test_id INTEGER NOT NULL, test_text VARCHAR(20))',
            \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE
        );
        $this->assertContains('galette_test', $db->getTables());

        $db->dropTestTable();
        $this->assertNotContains('galette_test', $db->getTables());
    }

    /**
     * Test database grants that throws an exception
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGrantWException(): void
    {
        //test insert failing
        $this->zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['execute'])
            ->getMock();

        $this->zdb->method('execute')
            ->willReturnCallback(
                function ($o): void {
                    if ($o instanceof \Laminas\Db\Sql\Insert) {
                        throw new \LogicException('Error executing query!', 123);
                    }
                }
            );

        $result = $this->zdb->grantCheck('u');

        $this->assertTrue($result['create']);
        $this->assertTrue($result['alter']);
        $this->assertInstanceOf(\LogicException::class, $result['insert']);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Cannot INSERT records | Error executing query!'
        );
        $this->assertFalse($result['update']);
        $this->assertFalse($result['select']);
        $this->assertFalse($result['delete']);
        $this->assertTrue($result['drop']);

        //test select failing
        $this->zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['execute'])
            ->getMock();

        $this->zdb->method('execute')
            ->willReturnCallback(
                function ($o) {
                    if ($o instanceof \Laminas\Db\Sql\Select) {
                        throw new \LogicException('Error executing query!', 123);
                    } else {
                        $rs = $this->getMockBuilder(\Laminas\Db\ResultSet\ResultSet::class)
                            ->onlyMethods(['count'])
                            ->getMock();
                        $rs->method('count')
                            ->willReturn(1);
                        return $rs;
                    }
                }
            );

        $result = $this->zdb->grantCheck('u');

        $this->assertTrue($result['create']);
        $this->assertTrue($result['alter']);
        $this->assertTrue($result['insert']);
        $this->assertTrue($result['update']);
        $this->assertInstanceOf(\LogicException::class, $result['select']);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Cannot SELECT records | Error executing query!'
        );
        $this->assertTrue($result['delete']);
        $this->assertTrue($result['drop']);

        //test update failing
        $this->zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['execute'])
            ->getMock();

        $this->zdb->method('execute')
            ->willReturnCallback(
                function ($o) {
                    if ($o instanceof \Laminas\Db\Sql\Update) {
                        throw new \LogicException('Error executing query!', 123);
                    } else {
                        $rs = $this->getMockBuilder(\Laminas\Db\ResultSet\ResultSet::class)
                            ->onlyMethods(['count'])
                            ->getMock();
                        $rs->method('count')
                            ->willReturn(1);
                        return $rs;
                    }
                }
            );

        $result = $this->zdb->grantCheck('u');

        $this->assertTrue($result['create']);
        $this->assertTrue($result['alter']);
        $this->assertTrue($result['insert']);
        $this->assertInstanceOf(\LogicException::class, $result['update']);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Cannot UPDATE records | Error executing query!'
        );
        $this->assertTrue($result['select']);
        $this->assertTrue($result['delete']);
        $this->assertTrue($result['drop']);

        //test delete failing
        $this->zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['execute'])
            ->getMock();

        $this->zdb->method('execute')
            ->willReturnCallback(
                function ($o) {
                    if ($o instanceof \Laminas\Db\Sql\Delete) {
                        throw new \LogicException('Error executing query!', 123);
                    } else {
                        $rs = $this->getMockBuilder(\Laminas\Db\ResultSet\ResultSet::class)
                            ->onlyMethods(['count'])
                            ->getMock();
                        $rs->method('count')
                            ->willReturn(1);
                        return $rs;
                    }
                }
            );

        $result = $this->zdb->grantCheck('u');

        $this->assertTrue($result['create']);
        $this->assertTrue($result['alter']);
        $this->assertTrue($result['insert']);
        $this->assertTrue($result['update']);
        $this->assertTrue($result['select']);
        $this->assertInstanceOf(\LogicException::class, $result['delete']);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Cannot DELETE records | Error executing query!'
        );
        $this->assertTrue($result['drop']);
    }

    /**
     * Is database Postgresql powered?
     */
    public function testIsPostgres(): void
    {
        $is_pg = $this->zdb->isPostgres();

        match (TYPE_DB) {
            'pgsql' => $this->assertTrue($is_pg),
            default => $this->assertFalse($is_pg),
        };
    }

    /**
     * Test booleans and texts as the database engine expects them
     */
    public function testEngineValues(): void
    {
        match (TYPE_DB) {
            'pgsql' => $this->assertSame(
                ['true', 'false', 'CAST(id_adh AS TEXT)'],
                [$this->zdb->boolValue(value: true), $this->zdb->boolValue(value: false), $this->zdb->castToText('id_adh')]
            ),
            default => $this->assertSame(
                [1, 0, 'id_adh'],
                [$this->zdb->boolValue(value: true), $this->zdb->boolValue(value: false), $this->zdb->castToText('id_adh')]
            ),
        };

        //both are accepted by the database engine, on a boolean and on an integer column
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns(['count' => new \Laminas\Db\Sql\Expression('COUNT(*)')]);
        $select->where([
            'bool_admin_adh' => $this->zdb->boolValue(value: false),
            new \Laminas\Db\Sql\Predicate\Expression($this->zdb->castToText('id_adh') . ' LIKE ?', ['%']),
        ]);
        $this->assertNotNull($this->zdb->execute($select)->current());
    }

    /**
     * Test getters
     */
    public function testGetters(): void
    {
        switch (TYPE_DB) {
            case 'pgsql':
                $type = $this->zdb->type_db;
                $this->assertSame('pgsql', $type);
                break;
            case 'mysql':
                $type = $this->zdb->type_db;
                $this->assertSame('mysql', $type);
                break;
        }

        $connection = $this->zdb->connection;
        $this->assertInstanceOf(\Laminas\Db\Adapter\Driver\Pdo\Connection::class, $connection);

        $driver = $this->zdb->driver;
        $this->assertInstanceOf(\Laminas\Db\Adapter\Driver\Pdo\Pdo::class, $driver);
    }

    /**
     * Test getters with exception
     */
    public function testGetterWException(): void
    {
        $this->expectExceptionMessage('Unknown property non_existing');
        $this->zdb->non_existing; //@phpstan-ignore property.notFound,expr.resultUnused (we want to test that exception is thrown)
    }

    /**
     * Test select
     */
    public function testSelect(): void
    {
        $select = $this->zdb->select('preferences', 'p');
        $select->where(['p.nom_pref' => 'pref_nom']);

        $this->zdb->execute($select);

        $query = $this->zdb->query_string;

        $expected = 'SELECT "p".* FROM "galette_preferences" AS "p" '
            . 'WHERE "p"."nom_pref" = \'pref_nom\'';

        if (!$this->zdb->isPostgres()) {
            $expected = 'SELECT `p`.* FROM `galette_preferences` AS `p` '
                . 'WHERE `p`.`nom_pref` = \'pref_nom\'';
        }

        $this->assertSame($expected, $query);
    }

    /**
     * Test the local laminas-db hardening refuses a [value => type] predicate
     * argument with a non-integer key, whatever the type, so a posted array
     * cannot inject SQL nor name an arbitrary column
     * (patches/laminas-db-array-predicate.patch)
     */
    public function testArrayPredicateNonIntegerKeyRefused(): void
    {
        //a legitimate value list still builds and runs
        $select = $this->zdb->select('preferences', 'p');
        $select->where->in('p.nom_pref', ['pref_nom', 'pref_mail']);
        $this->zdb->execute($select);
        $this->assertStringContainsStringIgnoringCase('in (', $this->zdb->query_string);

        //all the [value => type] forms a posted body x[0][<payload>]=<type>
        //would decode to are refused instead of being used: "literal" and
        //"select" would write the key verbatim, "identifier" as a column name,
        //and a non-string type slips through the loose in_array() upstream
        $payloads = [
            [['(SELECT 1)' => 'literal']],
            [['(SELECT 1)' => 'select']],
            [['id_adh' => 'identifier']],
            [['(SELECT 1)' => 'value']],
            [['(SELECT 1)' => true]],
        ];
        foreach ($payloads as $payload) {
            $thrown = false;
            try {
                $select = $this->zdb->select('preferences', 'p');
                $select->where->in('p.nom_pref', $payload);
                $this->zdb->execute($select);
            } catch (\Throwable) {
                $thrown = true;
            }
            $this->assertTrue(
                $thrown,
                'A [value => type] predicate with a non-integer key must be refused: '
                . print_r($payload, return: true)
            );
            $this->assertStringNotContainsString('(SELECT 1)', $this->zdb->query_string);
            $this->assertStringNotContainsString('id_adh', $this->zdb->query_string);
        }
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Refusing a [value => type] predicate argument with a non-integer key'
        );
    }

    /**
     * Test selectAll
     */
    public function testSelectAll(): void
    {
        $all = $this->zdb->selectAll('preferences');
        $this->assertGreaterThan(0, $all->count());
    }

    /**
     * Test insert
     */
    public function testInsert(): void
    {
        $insert = $this->zdb->insert('titles');
        $data = [
            'short_label'   => 'Dr',
            'long_label'    => 'Doctor'
        ];
        $insert->values($data);
        $this->zdb->execute($insert);

        $select = $this->zdb->select('titles', 't');
        $select->where(['t.short_label' => $data['short_label']]);

        $results = $this->zdb->execute($select);
        $this->assertCount(1, $results);

        $result = (array)$results->current();
        $this->assertSame($data['short_label'], $result['short_label']);
        $this->assertSame($data['long_label'], $result['long_label']);
    }

    /**
     * Test update
     */
    public function testUpdate(): void
    {
        $insert = $this->zdb->insert('titles');
        $data = [
            'short_label'   => 'Dr',
            'long_label'    => 'Doctor'
        ];
        $insert->values($data);
        $this->zdb->execute($insert);

        $update = $this->zdb->update('titles');
        $data = [
            'long_label'    => 'DoctorS'
        ];
        $where = ['short_label' => 'Dr'];

        $select = $this->zdb->select('titles', 't');
        $select->columns(['long_label']);
        $select->where($where);
        $long_label = $this->zdb->executeRow($select)->long_label;
        $this->assertSame('Doctor', $long_label);

        $update->set($data);
        $update->where($where);
        $res = $this->zdb->execute($update);
        $this->assertCount(1, $res);

        $results = $this->zdb->execute($select);
        $this->assertCount(1, $results);

        $long_label = self::notNull($results->current())->long_label;
        $this->assertSame('DoctorS', $long_label);
    }

    /**
     * Test delete
     */
    public function testDelete(): void
    {
        $insert = $this->zdb->insert('titles');
        $data = [
            'short_label'   => 'Dr',
            'long_label'    => 'Doctor'
        ];
        $insert->values($data);
        $this->zdb->execute($insert);

        $delete = $this->zdb->delete('titles');
        $where = ['short_label' => 'Dr'];

        $select = $this->zdb->select('titles', 't');
        $select->where($where);
        $results = $this->zdb->execute($select);
        $this->assertCount(1, $results);

        $delete->where($where);
        $res = $this->zdb->execute($delete);
        $this->assertCount(1, $res);

        $results = $this->zdb->execute($select);
        $this->assertCount(0, $results);
    }

    /**
     * Test database version
     */
    public function testDbVersion(): void
    {
        $db_version = $this->zdb->getDbVersion();
        $this->assertSame(GALETTE_DB_VERSION, $db_version);

        $res = $this->zdb->checkDbVersion();
        $this->assertTrue($res);
    }

    /**
     * Test database version that throws an exception
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDbVersionWException(): void
    {
        $this->zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['execute'])
            ->getMock();
        $this->zdb->method('execute')
            ->willReturnCallback(
                function ($sql): void {
                    throw new \LogicException('Error executing query!', 123);
                }
            );

        $exception_thrown = false;
        try {
            $this->zdb->getDbVersion();
        } catch (\LogicException) {
            $exception_thrown = true;
        }
        $this->assertTrue($exception_thrown);
        $this->assertFalse($this->zdb->checkDbVersion());
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Cannot check database version | Error executing query!'
        );
    }

    /**
     * Test database version that does not match code
     */
    public function testDbVersionMismatch(): void
    {
        $this->zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['getDbVersion'])
            ->getMock();
        $this->zdb->expects($this->once())
            ->method('getDbVersion')
            ->willReturn('0.900');

        $this->assertFalse($this->zdb->checkDbVersion());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Database version 0.900 does not match version ' . GALETTE_DB_VERSION
                . ' expected by code in ' . GALETTE_ROOT
        );
    }

    /**
     * Test get columns method
     */
    public function testGetColumns(): void
    {
        $cols = $this->zdb->getColumns('preferences');

        $this->assertCount(3, $cols);

        $columns = [];
        foreach ($cols as $c) {
            $columns[] = $c->getName();
        }

        $this->assertSame(
            [
                'id_pref',
                'nom_pref',
                'val_pref'
            ],
            $columns
        );
    }

    /**
     * Test tables count
     *
     * this test will fail if some plugins tables are present
     */
    public function testTables(): void
    {
        $expected =  [
            'galette_groups_members',
            'galette_transactions',
            'galette_titles',
            'galette_types_cotisation',
            'galette_paymenttypes',
            'galette_database',
            'galette_socials',
            'galette_statuts',
            'galette_texts',
            'galette_logs',
            'galette_groups',
            'galette_reminders',
            'galette_groups_managers',
            'galette_dynamic_fields',
            'galette_fields_config',
            'galette_tmppasswds',
            'galette_adherents',
            'galette_l10n',
            'galette_import_model',
            'galette_cotisations',
            'galette_field_types',
            'galette_fields_categories',
            'galette_mailing_history',
            'galette_mailing_queue',
            'galette_payments_schedules',
            'galette_pdfmodels',
            'galette_plugins',
            'galette_preferences',
            'galette_searches',
            'galette_tmplinks',
            'galette_documents',
            'galette_auth_attempts',
            'galette_email_checks',
            'galette_webhooks',
            'galette_webhooks_deliveries',
            'galette_twofactor',
            'galette_twofactor_codes',
            'galette_roles',
            'galette_roles_permissions',
            'galette_members_parents',
            'galette_members_roles',
            'galette_migrations',
            'galette_known_permissions',
            'galette_positions',
            'galette_api_tokens',
            'galette_oauth_clients',
            'galette_oauth_codes',
            'galette_oauth_consents',
            'galette_oauth_keys',
            'galette_oauth_refresh_tokens'
        ];

        $tables = $this->zdb->getTables();

        //tables created in grantCheck are sometimes
        //present here... :(
        if (in_array('galette_test', $tables)) {
            unset($tables[array_search('galette_test', $tables)]);
        }

        sort($tables);
        sort($expected);

        $this->assertSame($expected, $tables);
    }

    /**
     * Test table exists method
     */
    public function testTableExists(): void
    {
        $this->assertTrue($this->zdb->tableExists('preferences'));
        $this->assertFalse($this->zdb->tableExists('does_not_exists'));
        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1146,
            'Message' => "regex:/.*does_not_exists.*/i"
        ]);
        $this->expected_mysql_warnings[] = $warning;
    }

    /**
     * Test UTF conversion, for MySQL only
     */
    public function testConvertToUtf(): void
    {
        $db = new \Galette\Core\Db();
        if ($db->isPostgres()) {
            //encoding cannot be changed: nothing is done but the log entry
            $db->convertToUTF(); // @phpstan-ignore method.deprecated (tests the deprecated API)
        } else {
            //converting Galette tables would drop collations of their own columns for next tests
            $table = PREFIX_DB . 'utf_conversion';
            $db->db->query(
                'CREATE TABLE ' . $table . ' (label varchar(20)) DEFAULT CHARSET=latin1',
                \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE
            );
            try {
                $db->convertToUTF($table); // @phpstan-ignore method.deprecated (tests the deprecated API)
                $collation = $db->db->query(
                    'SELECT TABLE_COLLATION FROM information_schema.TABLES'
                    . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    [$table]
                )->current();
                $this->assertSame('utf8mb3_unicode_ci', str_replace('utf8_', 'utf8mb3_', $collation['TABLE_COLLATION']));
            } finally {
                $db->db->query('DROP TABLE ' . $table, \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
            }
        }
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Upgrading from 0.6 will soon be discontinued.'
        );
    }

    /**
     * Test get platform
     */
    public function testGetPlatform(): void
    {
        $quoted = $this->zdb->platform->quoteValue('somethin\' to "quote"');

        $expected = ($this->zdb->isPostgres())
            ? "'somethin'' to \"quote\"'"
            : "'somethin\\' to \\\"quote\\\"'";

        $this->assertSame($expected, $quoted);
    }

    /**
     * Test PHP booleans are quoted the same way on every engine
     */
    public function testBooleanQuoting(): void
    {
        $platform = $this->zdb->platform;
        $this->assertInstanceOf(
            $this->zdb->isPostgres() ? \Galette\Core\Db\PostgresqlPlatform::class : \Galette\Core\Db\MysqlPlatform::class,
            $platform
        );
        $this->assertSame("'0'", $platform->quoteValue(false));
        $this->assertSame("'1'", $platform->quoteValue(true));
        $this->assertSame("'0'", $platform->quoteTrustedValue(false));
        $this->assertSame("'1'", $platform->quoteTrustedValue(true));

        $insert = $this->zdb->insert('mailing_history');
        $insert->values([
            'mailing_subject'       => 'Boolean quoting',
            'mailing_body'          => 'Body',
            'mailing_date'          => '2026-10-06 00:00:00',
            'mailing_recipients'    => '[]',
            'mailing_sent'          => false
        ]);
        $this->zdb->execute($insert);

        $select = $this->zdb->select('mailing_history');
        $select->where([
            'mailing_subject'   => 'Boolean quoting',
            'mailing_sent'      => false
        ]);
        $this->assertCount(1, $this->zdb->execute($select));

        $update = $this->zdb->update('mailing_history');
        $update->set(['mailing_sent' => true]);
        $update->where(['mailing_subject' => 'Boolean quoting']);
        $this->assertCount(1, $this->zdb->execute($update));

        $select = $this->zdb->select('mailing_history');
        $select->where([
            'mailing_subject'   => 'Boolean quoting',
            'mailing_sent'      => true
        ]);
        $this->assertCount(1, $this->zdb->execute($select));
    }

    /**
     * Test execute Method
     */
    public function testExecute(): void
    {
        $select = $this->zdb->select('preferences', 'p');
        $select->where(['p.nom_pref' => 'azerty']);
        $results = $this->zdb->execute($select);

        $this->assertCount(0, $results);
    }

    /**
     * Test execute Method
     */
    public function testExecuteWException(): void
    {
        $select = $this->zdb->select('preferences', 'p');
        $select->where(['p.nom_pref' => 'azerty']);
        $select->where(['p.notknown' => 'azerty']);

        $exception_thrown = false;
        try {
            $this->zdb->execute($select);
        } catch (\PDOException) {
            $exception_thrown = true;
        }
        $this->assertTrue($exception_thrown);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            $this->zdb->isPostgres() ? 'Undefined column' : 'Unknown column'
        );
        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1054,
            'Message' => "regex:/Unknown column 'p\.notknown'.*/i"
        ]);
        $this->expected_mysql_warnings[] = $warning;
    }

    /**
     * Test values of a failing query are not logged
     */
    public function testExecuteWExceptionDoesNotLogValues(): void
    {
        global $galette_log_var;

        $insert = $this->zdb->insert('preferences');
        $insert->values([
            'nom_pref' => 'pref_not_logged',
            'val_pref' => 'not-logged-secret',
            'notknown' => 'not-logged-either',
        ]);

        $exception_thrown = false;
        try {
            $this->zdb->execute($insert);
        } catch (\PDOException) {
            $exception_thrown = true;
        }
        $this->assertTrue($exception_thrown);
        //full query is still available to the caller
        $this->assertStringContainsString('not-logged-secret', $this->zdb->query_string);

        $this->assertStringNotContainsString('pref_not_logged', (string)$galette_log_var);
        $this->assertStringNotContainsString('not-logged-secret', (string)$galette_log_var);
        $this->assertStringNotContainsString('not-logged-either', (string)$galette_log_var);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Query error: INSERT INTO ' . ($this->zdb->isPostgres() ? '"galette_preferences"' : '`galette_preferences`')
        );
        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1054,
            'Message' => "regex:/Unknown column 'notknown'.*/i"
        ]);
        $this->expected_mysql_warnings[] = $warning;
    }

    /**
     * Test values quoted by the database in its errors are not logged
     */
    public function testExecuteWExceptionHidesQuotedValues(): void
    {
        global $galette_log_var;

        //not null: PostgreSQL quotes the whole row
        $insert = $this->zdb->insert(\Galette\Entity\Title::TABLE);
        $insert->values([
            'short_label' => null,
            'long_label' => 'not-logged-label',
        ]);
        $this->failInSavepoint($insert, \PDOException::class);

        //duplicate key: both engines quote the key value
        $insert = $this->zdb->insert('preferences');
        $insert->values([
            'nom_pref' => 'pref_admin_login',
            'val_pref' => 'not-logged-secret',
        ]);
        $this->failInSavepoint($insert, \OverflowException::class);

        $log = (string)$galette_log_var;
        $this->assertStringNotContainsString('pref_admin_login', $log);
        $this->assertStringNotContainsString('not-logged-secret', $log);
        $this->assertStringNotContainsString('not-logged-label', $log);
        $quote = $this->zdb->isPostgres() ? '"' : '`';
        $this->expectLogEntry(\Analog\Analog::ERROR, "Query error: INSERT INTO {$quote}galette_preferences{$quote}");
        $this->expectLogEntry(\Analog\Analog::ERROR, "Query error: INSERT INTO {$quote}galette_titles{$quote}");

        $this->expected_mysql_warnings[] = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1062,
            'Message' => "Duplicate entry 'pref_admin_login' for key 'nom_pref'"
        ]);
    }

    /**
     * Execute a query expected to fail, without aborting the test transaction
     * (PostgreSQL only: MariaDB reports an unknown error after a rollback to a savepoint)
     *
     * @param \Laminas\Db\Sql\SqlInterface $sql       Query
     * @param class-string<\Throwable>     $exception Expected exception class
     */
    private function failInSavepoint(\Laminas\Db\Sql\SqlInterface $sql, string $exception): void
    {
        $mode = \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE;
        if ($this->zdb->isPostgres()) {
            $this->zdb->db->query('SAVEPOINT hide_values', $mode);
        }
        $thrown = null;
        try {
            $this->zdb->execute($sql);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        if ($this->zdb->isPostgres()) {
            $this->zdb->db->query('ROLLBACK TO SAVEPOINT hide_values', $mode);
        }
        $this->assertInstanceOf($exception, $thrown);
    }

    /**
     * Test serialization
     */
    public function testSerialization(): void
    {
        $db = $this->zdb;
        $serialized = serialize($db);
        $this->assertNotEmpty($serialized);

        $unserialized = unserialize($serialized);
        $this->assertInstanceOf(\Galette\Core\Db::class, $unserialized);
    }

    /**
     * Test getSequenceName
     */
    public function testSequenceName(): void
    {
        $this->assertSame('adherents_id_adherent_seq', $this->zdb->getSequenceName('adherents', 'id_adherent'));
        $this->assertSame('galette_adherents_id_adherent_seq', $this->zdb->getSequenceName('adherents', 'id_adherent', prefixed: true));
        $this->assertSame('adherents_id_adherent_seq', $this->zdb->getSequenceName('adherents', 'id_adherent', prefixed: false));
    }

    /**
     * Test isset
     */
    public function testIsset(): void
    {
        $this->assertTrue(isset($this->zdb->sql));
        $this->assertTrue(isset($this->zdb->query_string));
        $this->assertTrue(isset($this->zdb->db)); // @phpstan-ignore isset.property,method.alreadyNarrowedType
        $this->assertFalse(isset($this->zdb->non_existing));
    }

    /**
     * Test supported engine
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testSupportedEngine(): void
    {
        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['getInfos', 'isPostgres'])
            ->getMock();

        $zdb->method('isPostgres')->willReturn(false);
        $zdb->method('getInfos')->willReturnCallback(
            fn() => [
                'engine' => 'MariaDB Server',
                'version' => GALETTE_MARIADB_MIN
            ]
        );
        $this->assertTrue($zdb->isEngineSUpported());

        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['getInfos', 'isPostgres'])
            ->getMock();

        $zdb->method('isPostgres')->willReturn(false);
        $zdb->method('getInfos')->willReturnCallback(
            fn() => [
                'engine' => 'MariaDB Server',
                'version' => '10.4-MariaDB'
            ]
        );
        $this->assertFalse($zdb->isEngineSUpported());
        $this->assertSame(
            sprintf('Minimum version for MariaDB engine is %s, MariaDB 10.4 found!', GALETTE_MARIADB_MIN),
            $zdb->getUnsupportedMessage()
        );

        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['getInfos', 'isPostgres'])
            ->getMock();

        $zdb->method('isPostgres')->willReturn(true);
        $zdb->method('getInfos')->willReturnCallback(
            fn() => [
                'engine' => 'PostgreSQL',
                'version' => GALETTE_PGSQL_MIN
            ]
        );
        $this->assertTrue($zdb->isEngineSUpported());

        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['getInfos', 'isPostgres'])
            ->getMock();

        $zdb->method('isPostgres')->willReturn(true);
        $zdb->method('getInfos')->willReturnCallback(
            fn() => [
                'engine' => 'PostgreSQL',
                'version' => '14'
            ]
        );
        $this->assertFalse($zdb->isEngineSUpported());
        $this->assertFalse($zdb->isEngineSUpported());
        $this->assertSame(
            sprintf('Minimum version for PostgreSQL engine is %s, PostgreSQL 14 found!', GALETTE_PGSQL_MIN),
            $zdb->getUnsupportedMessage()
        );
    }

    /**
     * @return array<int,array{query: string, expected: bool}>
     */
    public static function implicitCommitProvider(): array
    {
        return [
            [
                'query' => 'ALTER TABLE galette_adherents ADD COLUMN test_column VARCHAR(255);',
                'expected' => true
            ],
            [
                'query' => 'CREATE INDEX idx_test ON galette_adherents (test_column);',
                'expected' => true
            ],
            [
                'query' => 'DROP TABLE galette_test;',
                'expected' => true
            ],
            [
                'query' => 'INSERT INTO galette_adherents (id_adherent, nom_adherent) VALUES (9999, \'Test\');',
                'expected' => false
            ],
            [
                'query' => 'UPDATE galette_adherents SET nom_adherent = \'Test2\' WHERE id_adherent = 9999;',
                'expected' => false
            ],
            [
                'query' => 'DELETE FROM galette_adherents WHERE id_adherent = 9999;',
                'expected' => false
            ],
            [
                'query' => 'SELECT * FROM galette_adherents;',
                'expected' => false
            ],
            [
                'query' => 'TRUNCATE TABLE galette_adherents;',
                'expected' => true
            ],
            [
                'query' => 'CREATE TABLE galette_test (id INT);',
                'expected' => true
            ],
            [
                'query' => 'DROP INDEX idx_test ON galette_adherents;',
                'expected' => true
            ],
            [
                'query' => 'ANALYZE TABLE galette_adherents;',
                'expected' => true
            ],
            [
                'query' => 'OPTIMIZE TABLE galette_adherents;',
                'expected' => true
            ],
            [
                'query' => 'RENAME TABLE galette_adherents TO galette_adherents_old;',
                'expected' => true
            ],
            [
                'query' => 'SET autocommit = 1;',
                'expected' => false // does cause implicit commit, but not handled: too complex and should really not happen.
            ],
            [
                'query' => 'SET sql_mode = \'STRICT_ALL_TABLES\';',
                'expected' => false
            ],
        ];
    }

    /**
     * Test willMysqlImplicitCommit method
     */
    #[AllowMockObjectsWithoutExpectations]
    #[DataProvider('implicitCommitProvider')]
    public function testWillMysqlImplicitCommit(string $query, bool $expected): void
    {
        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['isPostgres'])
            ->getMock();
        $zdb->method('isPostgres')->willReturn(true);
        $this->assertFalse($zdb->willMysqlImplicitCommit($query));

        $zdb = $this->getMockBuilder(\Galette\Core\Db::class)
            ->onlyMethods(['isPostgres'])
            ->getMock();
        $zdb->method('isPostgres')->willReturn(false);
        $this->assertSame($expected, $zdb->willMysqlImplicitCommit($query));
    }

    /**
     * Test isMissingTableException method
     */
    public function testIsMissingTableException(): void
    {
        $exception_thrown = false;
        try {
            $this->zdb->execute($this->zdb->select('non_existing_table'));
        } catch (\PDOException $e) {
            $exception_thrown = true;
            $this->assertTrue($this->zdb->isMissingTableException($e));
        }
        $this->assertTrue($exception_thrown);

        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1146,
            'Message' => "regex:/.*non_existing_table.*/i"
        ]);
        $this->expected_mysql_warnings[] = $warning;
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            "non_existing_table"
        );

        $exception_thrown = false;
        try {
            $select = $this->zdb->select(\Galette\Core\Preferences::TABLE);
            $select->where(['does_not_exists' => 'does_not_exists']);
            $this->zdb->execute($select);
        } catch (\PDOException $e) {
            $exception_thrown = true;
            $this->assertFalse($this->zdb->isMissingTableException($e));
        }
        $this->assertTrue($exception_thrown);

        $warning = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1054,
            'Message' => "regex:/.*does_not_exists.*/i"
        ]);
        $this->expected_mysql_warnings[] = $warning;
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            "does_not_exists"
        );
    }

    /**
     * Test callbacks wait for the transaction to be committed
     */
    public function testAfterCommit(): void
    {
        $calls = new \ArrayObject();
        $callback = function () use ($calls): void {
            $calls->append(value: true);
        };

        //tests run in a transaction that is never committed: commit() behaves as if it were
        $this->assertTrue($this->zdb->inTransaction());
        $this->zdb->afterCommit($callback);
        $this->assertCount(0, $calls);
        $this->zdb->commit();
        $this->assertCount(1, $calls);

        //only once
        $this->zdb->commit();
        $this->assertCount(1, $calls);

        //committing a nested transaction commits nothing
        $this->zdb->setNoCommit(no_commit: false);
        try {
            $this->zdb->beginTransaction();
            $this->zdb->afterCommit($callback);
            $this->zdb->commit();
            $this->assertTrue($this->zdb->inTransaction());
            $this->assertCount(1, $calls);
        } finally {
            $this->zdb->setNoCommit();
        }

        //rolled back: dropped, even nested ones
        $this->zdb->rollback();
        $this->assertFalse($this->zdb->inTransaction());
        $this->zdb->beginTransaction();
        $this->zdb->commit();
        $this->assertCount(1, $calls);

        //no transaction: run at once
        $this->zdb->rollback();
        $this->zdb->afterCommit($callback);
        $this->assertCount(2, $calls);
    }

    /**
     * Get an object callbacks append their name to
     *
     * @return \ArrayObject<int, string>
     */
    private function getCallsRecorder(): \ArrayObject
    {
        return new \ArrayObject();
    }

    /**
     * Test callbacks of a committed nested transaction survive the rollback of a sibling one
     */
    public function testAfterCommitSiblingRollback(): void
    {
        $calls = $this->getCallsRecorder();
        $this->zdb->setNoCommit(no_commit: false);
        try {
            $this->zdb->beginTransaction();
            $this->zdb->afterCommit(fn() => $calls->append('facade'));
            $this->zdb->commit();

            //same thing from the Laminas connection, as some plugins do
            $this->zdb->connection->beginTransaction();
            $this->zdb->afterCommit(fn() => $calls->append('connection'));
            $this->zdb->connection->commit();

            $this->zdb->beginTransaction();
            $this->zdb->afterCommit(fn() => $calls->append('rolled back'));
            $this->zdb->rollback();
            $this->assertCount(0, $calls);
        } finally {
            $this->zdb->setNoCommit();
        }

        $this->zdb->commit();
        $this->assertSame(['facade', 'connection'], $calls->getArrayCopy());
    }

    /**
     * Test a rollback from the Laminas connection drops callbacks and cached rows, like the facade one
     */
    public function testAfterCommitConnectionRollback(): void
    {
        $titles = new \Galette\Repository\Titles($this->zdb);
        $calls = $this->getCallsRecorder();
        $this->zdb->afterCommit(fn() => $calls->append('outer'));

        $this->zdb->connection->beginTransaction();
        $this->zdb->afterCommit(fn() => $calls->append('rolled back'));
        $this->writeTitles('LamCache', 'DbalCache');
        $count = count($titles->getList());
        $this->zdb->connection->rollback();
        $this->assertCount($count - 2, $titles->getList());

        $this->zdb->commit();
        $this->assertSame(['outer'], $calls->getArrayCopy());
    }

    /**
     * Count titles with a given short label, from both APIs
     *
     * @param string $label Short label
     *
     * @return array{int, int} Count from Laminas, count from DBAL
     */
    private function countTitles(string $label): array
    {
        $select = $this->zdb->select('titles', 't');
        $select->where(['t.short_label' => $label]);
        $laminas = $this->zdb->execute($select)->count();

        $dbal = (int)$this->zdb->dbal->fetchOne(
            'SELECT COUNT(*) FROM ' . PREFIX_DB . 'titles WHERE short_label = ?',
            [$label]
        );

        return [$laminas, $dbal];
    }

    /**
     * Write with both APIs
     *
     * @param string $laminas Short label written with Laminas
     * @param string $dbal    Short label written with DBAL
     */
    private function writeTitles(string $laminas, string $dbal): void
    {
        $insert = $this->zdb->insert('titles');
        $insert->values(['short_label' => $laminas, 'long_label' => 'Written with Laminas']);
        $this->zdb->execute($insert);

        $this->zdb->dbal->insert(
            PREFIX_DB . 'titles',
            ['short_label' => $dbal, 'long_label' => 'Written with DBAL']
        );
    }

    /**
     * Test Laminas and DBAL share one connection and one transaction
     */
    public function testSharedTransaction(): void
    {
        $this->assertSame(
            $this->zdb->connection->getResource(),
            $this->zdb->dbal->getNativeConnection()
        );

        //drop the test transaction to roll back a real one
        $this->zdb->rollback();
        $this->assertFalse($this->zdb->inTransaction());
        $this->zdb->setNoCommit(no_commit: false);
        try {
            $this->zdb->beginTransaction();
            $this->writeTitles('LamOut', 'DbalOut');
            //each API sees what the other one wrote
            $this->assertSame([1, 1], $this->countTitles('LamOut'));
            $this->assertSame([1, 1], $this->countTitles('DbalOut'));
            $this->zdb->rollback();
            $this->assertFalse($this->zdb->inTransaction());
            $this->assertSame([0, 0], $this->countTitles('LamOut'));
            $this->assertSame([0, 0], $this->countTitles('DbalOut'));
        } finally {
            $this->zdb->setNoCommit();
        }
    }

    /**
     * Test nested transactions are rolled back to their savepoint
     */
    public function testNestedRollback(): void
    {
        $this->writeTitles('LamKeep', 'DbalKeep');

        $this->zdb->beginTransaction();
        $this->writeTitles('LamDrop', 'DbalDrop');
        $this->assertSame([1, 1], $this->countTitles('LamDrop'));
        $this->zdb->rollback();

        //the outer transaction, and what it wrote, survive
        $this->assertTrue($this->zdb->inTransaction());
        $this->assertSame([0, 0], $this->countTitles('LamDrop'));
        $this->assertSame([0, 0], $this->countTitles('DbalDrop'));
        $this->assertSame([1, 1], $this->countTitles('LamKeep'));
        $this->assertSame([1, 1], $this->countTitles('DbalKeep'));

        //transactions driven from the Laminas connection, as some plugins do, land in the same one
        $this->zdb->connection->beginTransaction();
        $this->assertSame(2, $this->zdb->dbal->getTransactionNestingLevel());
        $this->writeTitles('LamPlugin', 'DbalPlugin');
        $this->zdb->connection->rollBack();
        $this->assertSame(1, $this->zdb->dbal->getTransactionNestingLevel());
        $this->assertTrue($this->zdb->connection->inTransaction());
        $this->assertSame([0, 0], $this->countTitles('LamPlugin'));
        $this->assertSame([1, 1], $this->countTitles('LamKeep'));

        //a failing query inside a nested transaction does not break the outer one, PostgreSQL included
        $this->zdb->beginTransaction();
        try {
            $this->zdb->dbal->executeQuery('SELECT * FROM ' . PREFIX_DB . 'does_not_exist');
            $this->fail('Query should have failed');
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
            $this->zdb->rollback();
        }
        $this->assertSame([1, 1], $this->countTitles('DbalKeep'));
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error: SELECT * FROM ' . PREFIX_DB . 'does_not_exist');
    }

    /**
     * Test queries from the DBAL query builder
     */
    public function testQueryBuilder(): void
    {
        //bound as a parameter, never part of the query
        $label = "O'B\" --";

        $insert = $this->zdb->qb()
            ->insert(PREFIX_DB . 'titles')
            ->values(['short_label' => ':short', 'long_label' => ':long'])
            ->setParameter('short', $label)
            ->setParameter('long', 'Written with the query builder');
        $this->assertSame(1, (int)$insert->executeStatement());

        $row = $this->zdb->qb()
            ->select('t.short_label', 't.long_label')
            ->from(PREFIX_DB . 'titles', 't')
            ->where('t.short_label = :short')
            ->setParameter('short', $label)
            ->fetchAssociative();
        $this->assertSame(
            ['short_label' => $label, 'long_label' => 'Written with the query builder'],
            $row
        );

        //same transaction for both APIs
        $this->assertSame([1, 1], $this->countTitles($label));
    }

    /**
     * Test exceptions raised from DBAL are recognized
     */
    public function testDbalExceptions(): void
    {
        //each failing query runs in its own savepoint: PostgreSQL aborts the whole transaction otherwise
        $this->zdb->beginTransaction();
        try {
            $this->zdb->dbal->insert(
                PREFIX_DB . \Galette\Core\Preferences::TABLE,
                ['nom_pref' => 'pref_nom', 'val_pref' => 'duplicate']
            );
            $this->fail('Duplicate preference has been stored');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException $e) {
            $this->assertTrue($this->zdb->isDuplicateException(sql: null, exception: $e));
            $this->assertFalse($this->zdb->isForeignKeyException($e));
            $this->assertFalse($this->zdb->isMissingTableException($e));
        }
        $this->zdb->rollback();

        $this->zdb->beginTransaction();
        try {
            $this->zdb->dbal->insert(
                PREFIX_DB . \Galette\Entity\Group::TABLE,
                ['group_name' => 'Orphan', 'creation_date' => '2026-12-17 00:00:00', 'parent_group' => 999999]
            );
            $this->fail('Group with a missing parent has been stored');
        } catch (\Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException $e) {
            $this->assertTrue($this->zdb->isForeignKeyException($e));
            $this->assertFalse($this->zdb->isDuplicateException(sql: null, exception: $e));
        }
        $this->zdb->rollback();

        $this->zdb->beginTransaction();
        try {
            $this->zdb->dbal->fetchOne('SELECT 1 FROM ' . PREFIX_DB . 'non_existing_table');
            $this->fail('Missing table has been read');
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException $e) {
            $this->assertTrue($this->zdb->isMissingTableException($e));
            $this->assertFalse($this->zdb->isForeignKeyException($e));
        }
        $this->zdb->rollback();

        //the test transaction is still usable
        $this->assertTrue($this->zdb->inTransaction());
        $this->assertSame(0, $this->countTitles('none')[1]);

        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error: INSERT INTO ' . PREFIX_DB . \Galette\Core\Preferences::TABLE);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error: INSERT INTO ' . PREFIX_DB . \Galette\Entity\Group::TABLE);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Query error: SELECT 1 FROM ' . PREFIX_DB . 'non_existing_table');
    }

    /**
     * Test database connectivity failures
     */
    public function testConnectivityFailure(): void
    {
        try {
            \Galette\Core\Db::testConnectivity(
                type: TYPE_DB,
                user: USER_DB,
                pass: PWD_DB,
                host: HOST_DB,
                port: PORT_DB,
                db: 'galette_does_not_exist'
            );
            $this->fail('Connected to a missing database');
        } catch (\Doctrine\DBAL\Exception\ConnectionException) {
            //expected
        }
        $this->expectLogEntry(\Analog\Analog::ALERT, 'Connection error');

        try {
            \Galette\Core\Db::testConnectivity(type: 'sqlite');
            $this->fail('Connected to an unknown database type');
        } catch (\Exception $e) {
            $this->assertSame('Unknown database type', $e->getMessage());
        }
        $this->expectLogEntry(\Analog\Analog::ALERT, 'Unknown database type');
    }

    /**
     * Test DBAL results read as Laminas ones
     */
    public function testRows(): void
    {
        $this->writeTitles('rows-1', 'rows-2');

        $rows = $this->zdb->rows(
            $this->zdb->qb()
                ->select('t.short_label', 't.long_label')
                ->from(PREFIX_DB . \Galette\Entity\Title::TABLE, 't')
                ->where('t.short_label LIKE :label')
                ->orderBy('t.short_label')
                ->setParameter('label', 'rows-%')
        );
        $this->assertCount(2, $rows);
        $this->assertSame('rows-1', self::notNull($rows->current())->short_label);
        $this->assertSame(
            ['Written with Laminas', 'Written with DBAL'],
            array_map(fn(\ArrayObject $row): string => $row->long_label, iterator_to_array($rows, preserve_keys: false))
        );

        $rows = $this->zdb->rows(
            $this->zdb->qb()
                ->select('t.short_label')
                ->from(PREFIX_DB . \Galette\Entity\Title::TABLE, 't')
                ->where('t.short_label = :label')
                ->setParameter('label', 'none')
        );
        $this->assertCount(0, $rows);
        $this->assertNull($rows->current());
    }

    /**
     * Test DBAL queries are logged and profiled, and forget cached rows
     */
    public function testDbalQueriesLogging(): void
    {
        $titles = \Galette\Core\RowsCache::all($this->zdb, \Galette\Entity\Title::TABLE, \Galette\Entity\Title::PK);

        $profiler = new \Galette\Debug\QueryProfiler();
        \Galette\Core\Db::setProfiler($profiler);
        try {
            $this->zdb->dbal->insert(
                PREFIX_DB . \Galette\Entity\Title::TABLE,
                ['short_label' => 'cached', 'long_label' => 'Not cached yet']
            );
        } finally {
            \Galette\Core\Db::setProfiler(profiler: null);
        }

        //writes forget cached rows
        $this->assertCount(
            count($titles) + 1,
            \Galette\Core\RowsCache::all($this->zdb, \Galette\Entity\Title::TABLE, \Galette\Entity\Title::PK)
        );

        $profiles = $profiler->getProfiles();
        $this->assertCount(1, $profiles);
        $this->assertStringStartsWith('INSERT INTO ' . PREFIX_DB . 'titles', $profiles[0]['sql']);
        $this->assertNotNull($profiles[0]['end']);
        $this->assertNull($profiles[0]['error']);
        $this->assertSame(__FILE__, $profiles[0]['source']['file'] ?? null);

        //errors are logged, bound values hidden
        $this->zdb->beginTransaction();
        try {
            $this->zdb->dbal->insert(
                PREFIX_DB . \Galette\Core\Preferences::TABLE,
                ['nom_pref' => 'pref_nom', 'val_pref' => 'some hidden value']
            );
            $this->fail('Duplicate preference has been stored');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            //expected
        }
        $this->zdb->rollback();

        $this->expected_mysql_warnings[] = new \ArrayObject([
            'Level' => 'Error',
            'Code'  => 1062,
            'Message' => "regex:/^Duplicate entry 'pref_nom'/"
        ]);

        global $galette_log_var;
        $this->assertStringNotContainsString('some hidden value', $galette_log_var);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Query error: INSERT INTO ' . PREFIX_DB . \Galette\Core\Preferences::TABLE
        );
    }
}
