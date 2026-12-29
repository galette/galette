<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use ArrayObject;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Query\QueryBuilder;
use Exception;
use Laminas\Db\Adapter\Driver\Pdo\Result;
use Laminas\Db\Metadata\Object\ColumnObject;
use Laminas\Db\Metadata\Source\Factory;
use LogicException;
use RuntimeException;
use Throwable;
use Analog\Analog;
use Galette\Core\Db\LaminasConnection;
use Galette\Core\Db\Logging\Middleware as LoggingMiddleware;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\MysqlPlatform;
use Galette\Debug\QueryProfiler;
use Galette\Core\Db\PostgresqlPlatform;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\DriverInterface;
use Laminas\Db\Adapter\Driver\Pdo\Pdo;
use Laminas\Db\Adapter\Driver\AbstractConnection;
use Laminas\Db\Adapter\Platform\PlatformInterface;
use Laminas\Db\Adapter\Profiler\ProfilerInterface;
use Laminas\Db\Adapter\StatementContainer;
use Laminas\Db\Sql\Insert;
use Laminas\Db\Sql\Update;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Delete;
use Laminas\Db\ResultSet\ResultSet;
use Galette\Core\Db\Sql;
use Laminas\Db\Sql\PreparableSqlInterface;
use Laminas\Db\Sql\SqlInterface;
use Laminas\Db\Sql\TableIdentifier;

use function Safe\file_put_contents;
use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * Zend Db wrapper
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property Adapter            $db
 * @property DbalConnection     $dbal
 * @property Sql                $sql
 * @property DriverInterface    $driver
 * @property AbstractConnection $connection
 * @property PlatformInterface  $platform
 * @property string             $query_string
 * @property string             $type_db
 */
class Db
{
    private Adapter $db;
    private DbalConnection $dbal;
    private string $type_db;
    private Sql $sql;
    /**
     * @var array{
     *     driver: string,
     *     hostname: string,
     *     port: string,
     *     username: string,
     *     password: string,
     *     database: string,
     *     driver_options?: array<int, bool>,
     *     charset?: string
     * }
     */
    private array $options;
    private string $last_query;
    private bool $no_commit = false;
    /** @var array<array{int, callable(): void}> Callbacks waiting for the current transaction to be committed, with the nesting level they were registered at */
    private array $after_commit = [];

    public const string MYSQL = 'mysql';
    public const string PGSQL = 'pgsql';

    public const int MYSQL_DEFAULT_PORT = 3306;
    public const int PGSQL_DEFAULT_PORT = 5432;

    /** Date old versions stored when a date was not set */
    public const string UNSET_DATE = '1901-01-01';
    private bool $log_execute = true;
    private static ?ProfilerInterface $profiler = null;

    /**
     * Main constructor
     *
     * @param ?array<string,string> $dsn Connection information
     *                                   If not set, database constants will be used.
     * @throws Throwable
     */
    public function __construct(?array $dsn = null)
    {
        if (is_array($dsn)) {
            $_type_db = $dsn['TYPE_DB'];
            $_host_db = $dsn['HOST_DB'];
            $_port_db = $dsn['PORT_DB'];
            $_user_db = $dsn['USER_DB'];
            $_pwd_db = $dsn['PWD_DB'];
            $_name_db = $dsn['NAME_DB'];
        } else {
            $_type_db = TYPE_DB;
            $_host_db = HOST_DB;
            $_port_db = PORT_DB;
            $_user_db = USER_DB;
            $_pwd_db = ProvidedSecret::get(ProvidedSecret::DATABASE_PASSWORD) ?? PWD_DB;
            $_name_db = NAME_DB;
        }

        try {
            if ($_type_db === self::MYSQL) {
                $_type = 'Pdo_Mysql';
            } elseif ($_type_db === self::PGSQL) {
                $_type = 'Pdo_Pgsql';
            } else {
                throw new Exception("Type $_type_db not known (dsn: $_user_db@$_host_db(:$_port_db)/$_name_db)");
            }

            $this->type_db = $_type_db;
            $this->options = [
                'driver'   => $_type,
                'hostname' => $_host_db,
                'port'     => $_port_db,
                'username' => $_user_db,
                'password' => $_pwd_db,
                'database' => $_name_db
            ];
            if ($_type_db === self::MYSQL) {
                $this->options['charset'] = 'utf8mb4';
            }

            $this->doConnection();
        } catch (Throwable $e) {
            // perhaps factory() failed to load the specified Adapter class
            Logs::exception($e, '[Db] Error (' . $e->getCode() . ')', Analog::ALERT);
            throw $e;
        }
    }

    /**
     * Set the profiler attached to connections opened from now on
     *
     * @param ?ProfilerInterface $profiler Profiler, null to stop profiling
     */
    public static function setProfiler(?ProfilerInterface $profiler): void
    {
        self::$profiler = $profiler;
    }

    /**
     * Get the profiler attached to connections, if any
     */
    public static function getProfiler(): ?ProfilerInterface
    {
        return self::$profiler;
    }

    /**
     * Do database connection
     */
    private function doConnection(): void
    {
        $params = [
            'driver'   => $this->type_db === self::PGSQL ? 'pdo_pgsql' : 'pdo_mysql',
            'host'     => (string)$this->options['hostname'],
            'port'     => (int)$this->options['port'],
            'user'     => (string)$this->options['username'],
            'password' => (string)$this->options['password'],
            'dbname'   => (string)$this->options['database'],
        ];
        if (isset($this->options['charset'])) {
            $params['charset'] = (string)$this->options['charset'];
        }
        if (isset($this->options['driver_options'])) {
            $params['driverOptions'] = $this->options['driver_options'];
        }
        $this->dbal = DriverManager::getConnection(
            $params,
            (new DbalConfiguration())->setMiddlewares([new LoggingMiddleware()])
        );

        //Laminas runs on the very same PDO instance, see LaminasConnection
        $driver = new Pdo(new LaminasConnection($this, $this->dbal));
        $this->db = new Adapter(
            $driver,
            $this->type_db === self::PGSQL ? new PostgresqlPlatform($driver) : new MysqlPlatform($driver)
        );
        if (self::$profiler !== null) {
            $this->db->setProfiler(self::$profiler);
        }
        $driver->getConnection()->connect();
        $this->sql = new Sql($this->db);

        if (!$this->isPostgres()) {
            $this->db->query("SET GLOBAL sql_mode=(SELECT REPLACE(@@sql_mode,'ONLY_FULL_GROUP_BY',''));");
        }
    }

    /**
     * To store Db in session
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'type_db' => $this->type_db,
            'options' => $this->options
        ];
    }

    /**
     * Connect again to the database on wakeup
     *
     * @param array<string, mixed> $data Date to unserialize
     */
    public function __unserialize(array $data): void
    {
        $this->type_db = $data['type_db'];
        $this->options = $data['options'];
        $this->doConnection();
    }

    /**
     * Retrieve current database version
     *
     * @param bool $check_table Check if table exists, defaults to false
     *
     * @throws LogicException
     */
    public function getDbVersion(bool $check_table = false): string
    {
        try {
            $exists = $check_table === true ? count($this->getTables(PREFIX_DB . 'database')) === 1 : true;

            if ($exists === true) {
                $select = $this->select('database');
                $select->columns(
                    ['version']
                )->limit(1);

                $result = $this->executeRow($select);
                return number_format(
                    num: (float)$result->version,
                    decimals: 3,
                    decimal_separator: '.',
                    thousands_separator: ''
                );
            } else {
                return '0.63';
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot check database version', Analog::ERROR);
            //PDO error codes are SQLSTATE strings, which Exception does not accept
            throw new LogicException('Cannot check database version', is_int($e->getCode()) ? $e->getCode() : 0, $e);
        }
    }

    /**
     * Check if database version suits our needs
     */
    public function checkDbVersion(): bool
    {
        if (Galette::isDebugEnabled()) {
            Analog::log(
                'Database version not checked in DEV mode.',
                Analog::INFO
            );
            return true;
        }

        return $this->isUpToDate();
    }

    /**
     * Is the database the one this version of Galette works with?
     */
    public function isUpToDate(): bool
    {
        try {
            $db_version = $this->getDbVersion();
        } catch (LogicException) {
            // no log: already logged by getDbVersion()
            return false;
        }

        if ($db_version !== GALETTE_DB_VERSION) {
            //code root helps spotting a previous version still running (stale OPcache, symlinks)
            Analog::log(
                sprintf(
                    'Database version %1$s does not match version %2$s expected by code in %3$s',
                    $db_version,
                    GALETTE_DB_VERSION,
                    GALETTE_ROOT
                ),
                Analog::WARNING
            );
            return false;
        }

        $migrations = new CoreMigrations($this);
        $unknown = $migrations->getUnknown();
        if ($unknown !== []) {
            Analog::log(
                sprintf(
                    'Database comes from a newer version of Galette than code in %1$s, which does not know: %2$s',
                    GALETTE_ROOT,
                    implode(', ', $unknown)
                ),
                Analog::ERROR
            );
            return false;
        }
        $missing = $migrations->getMissing();
        if ($missing !== []) {
            Analog::log('Database has to be updated, missing: ' . implode(', ', $missing), Analog::WARNING);
            return false;
        }
        return true;
    }

    /**
     * Perform a select query on the whole table
     *
     * @param string $table Table name
     */
    public function selectAll(string $table): ResultSet
    {
        return $this->queryRows('SELECT * FROM ' . PREFIX_DB . $table);
    }

    /**
     * Execute a raw query that returns rows
     *
     * @param string $query Query string
     *
     * @throws LogicException if the query does not return rows
     */
    public function queryRows(string $query): ResultSet
    {
        $result = $this->db->query($query, Adapter::QUERY_MODE_EXECUTE);
        if (!$result instanceof ResultSet) {
            throw new LogicException('Query did not return a result set: ' . $query);
        }
        return $result;
    }

    /**
     * Execute a raw query that returns exactly one row
     *
     * @param string $query Query string
     *
     * @return ArrayObject<string, mixed>
     */
    private function queryRow(string $query): ArrayObject
    {
        return $this->queryRows($query)->current()
            ?? throw new LogicException('Query did not return any row: ' . $query);
    }

    /**
     * Test if database can be contacted. Mostly used for installation
     *
     * @param string  $type db type
     * @param ?string $user database's user
     * @param ?string $pass password for the user
     * @param ?string $host which host we want to connect to
     * @param ?string $port which tcp port we want to connect to
     * @param ?string $db   database name
     *
     * @throws Exception|Throwable
     */
    public static function testConnectivity(
        string $type,
        ?string $user = null,
        ?string $pass = null,
        ?string $host = null,
        ?string $port = null,
        ?string $db = null
    ): bool {
        try {
            $driver = match ($type) {
                self::MYSQL => 'pdo_mysql',
                self::PGSQL => 'pdo_pgsql',
                default => throw new Exception('Unknown database type')
            };

            $params = ['driver' => $driver];
            if ($host !== null) {
                $params['host'] = $host;
            }
            if ($port !== null && $port !== '') {
                $params['port'] = (int)$port;
            }
            if ($user !== null) {
                $params['user'] = $user;
            }
            if ($pass !== null) {
                $params['password'] = $pass;
            }
            if ($db !== null) {
                $params['dbname'] = $db;
            }

            $_db = DriverManager::getConnection($params);
            //DBAL connects lazily
            $_db->getNativeConnection();
            $_db->close();

            return true;
        } catch (Throwable $e) {
            Logs::exception($e, '[' . __METHOD__ . '] Connection error (' . $e->getCode() . ')', Analog::ALERT);
            throw $e;
        }
    }

    /**
     * Drop test table if it exists, so we can make all checks.
     */
    public function dropTestTable(): void
    {
        try {
            $this->db->query('DROP TABLE IF EXISTS galette_test', Adapter::QUERY_MODE_EXECUTE);
            Analog::log('Test table successfully dropped.', Analog::DEBUG);
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot drop test table!', Analog::WARNING);
        }
    }

    /**
     * Checks GRANT access for install time
     *
     * @param string $mode are we at install time (i) or update time (u) ?
     *
     * @return array<string, bool|Throwable> containing each test. Each array entry could
     *           be either true or contains an exception or false if test did not
     *           run.
     */
    public function grantCheck(string $mode = 'i'): array
    {
        Analog::log(
            'Check for database rights (mode ' . $mode . ')',
            Analog::DEBUG
        );
        $results = [
            'create' => false,
            'insert' => false,
            'select' => false,
            'update' => false,
            'delete' => false,
            'drop'   => false
        ];
        if ($mode === 'u') {
            $results['alter'] = false;
        }

        //can Galette CREATE tables?
        $results['create'] = $this->checkCreate();
        if ($results['create'] !== true) {
            //if we cannot create tables, we cannot check other permissions
            return $results;
        }

        //all those tests need the table to exist
        if ($mode == 'u') {
            //can Galette ALTER tables? (only for update mode)
            $results['alter'] = $this->checkAlter();
        }

        //can Galette INSERT records?
        $results['insert'] = $this->checkInsert();

        //all those tests need that the first record exists;
        //if we cannot insert records, they cannot be done
        if ($results['insert'] === true) {
            //can Galette UPDATE records?
            $results['update'] = $this->checkUpdate();
            //can Galette SELECT records?
            $results['select'] = $this->checkSelect();
            //can Galette DELETE records?
            $results['delete'] = $this->checkDelete();
        }

        //can Galette DROP tables?
        $results['drop'] = $this->checkDrop();

        return $results;
    }

    /**
     * Can Galette CREATE tables?
     */
    private function checkCreate(): true|Throwable
    {
        try {
            $sql = 'CREATE TABLE galette_test (
                test_id INTEGER NOT NULL,
                test_text VARCHAR(20)
            )';
            $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot CREATE TABLE', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Can Galette ALTER tables?
     */
    private function checkAlter(): true|Throwable
    {
        try {
            $sql = 'ALTER TABLE galette_test ALTER test_text SET DEFAULT \'nothing\'';
            $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot ALTER TABLE', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Can Galette INSERT records?
     */
    private function checkInsert(): true|Throwable
    {
        $values = [
            'test_id'      => 1,
            'test_text'    => 'a simple text'
        ];
        try {
            $insert = $this->sql->insert('galette_test');
            $insert->values($values);

            $res = $this->execute($insert);

            if ($res->count() !== 1) {
                throw new Exception('No row inserted!');
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot INSERT records', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Can Galette UPDATE records?
     */
    private function checkUpdate(): true|Throwable
    {
        $values = [
            'test_text' => 'another simple text'
        ];
        try {
            $update = $this->sql->update('galette_test');
            $update->set($values)->where(
                ['test_id' => 1]
            );
            $res = $this->execute($update);
            if ($res->count() !== 1) {
                throw new Exception('No row updated!');
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot UPDATE records', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Can Galette SELECT records?
     */
    private function checkSelect(): true|Throwable
    {
        try {
            $select = $this->sql->select('galette_test');
            $select->where(['test_id' => 1]);
            $res = $this->execute($select);
            if ($res->count() !== 1) {
                throw new Exception('Select is empty!');
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot SELECT records', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Can Galette DELETE records?
     */
    private function checkDelete(): true|Throwable
    {
        try {
            $delete = $this->sql->delete('galette_test');
            $delete->where(['test_id' => 1]);
            $this->execute($delete);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot DELETE records', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Can Galette DROP tables?
     */
    private function checkDrop(): true|Throwable
    {
        try {
            $sql = 'DROP TABLE galette_test';
            $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot DROP TABLE', Analog::WARNING);
            return $e;
        }
    }

    /**
     * Get a list of Galette's tables
     *
     * @param ?string $prefix Specified table prefix, PREFIX_DB if null
     *
     * @return array<int, string>
     */
    public function getTables(?string $prefix = null): array
    {
        $metadata = Factory::createSourceFromAdapter($this->db);
        $tmp_tables_list = $metadata->getTableNames();

        $prefix ??= PREFIX_DB;

        $tables_list = [];
        //filter table_list: we only want PREFIX_DB tables
        foreach ($tmp_tables_list as $t) {
            if (preg_match('/^' . $prefix . '/', $t)) {
                $tables_list[] = $t;
            }
        }
        return $tables_list;
    }

    /**
     * Does a given table exist?
     *
     * @param string $name Table name
     */
    public function tableExists(string $name): bool
    {
        $this->log_execute = false;
        try {
            $this->execute($this->select($name)->limit(1));
            return true;
        } catch (\Throwable $e) {
            if (!$this->isMissingTableException($e)) {
                throw $e;
            }
        } finally {
            $this->log_execute = true;
        }
        return false;
    }

    /**
     * Get columns for a specified table
     *
     * @param string $table Table name
     *
     * @return array<int, ColumnObject>
     */
    public function getColumns(string $table): array
    {
        $metadata = Factory::createSourceFromAdapter($this->db);
        //getTable() would also load constraints, very slow on PostgreSQL
        return $metadata->getColumns(PREFIX_DB . $table);
    }

    /**
     * Converts recursively database to UTF-8
     *
     * The per-table `CONVERT TO CHARACTER SET` statement transcodes both the
     * column definitions *and* their stored content (latin1 data is rewritten
     * as UTF-8 in place), so no extra row-by-row pass is needed.
     *
     * @param ?string $prefix Specified table prefix
     * @deprecated 1.2.2 upgrading from 0.6 will be discontinued.
     */
    public function convertToUTF(?string $prefix = null): void
    {
        Analog::log(
            'Upgrading from 0.6 will soon be discontinued.',
            Analog::WARNING
        );
        if ($this->isPostgres()) {
            Analog::log(
                'Cannot change encoding on PostgreSQL database',
                Analog::INFO
            );
            return;
        }
        $prefix ??= PREFIX_DB;

        $table = '';
        try {
            $tables = $this->getTables($prefix);

            foreach ($tables as $table) {
                $query = 'ALTER TABLE ' . $table
                    . ' CONVERT TO CHARACTER SET utf8 COLLATE utf8_unicode_ci';

                $this->db->query(
                    $query,
                    Adapter::QUERY_MODE_EXECUTE
                );

                Analog::log(
                    'Charset successfully changed for table `' . $table . '`',
                    Analog::DEBUG
                );
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred while converting to utf table ' . $table, Analog::ERROR);
            throw $e;
        }
    }

    /**
     * Is current database using Postgresql?
     */
    public function isPostgres(): bool
    {
        return $this->type_db === self::PGSQL;
    }

    /**
     * Get a boolean as the database engine expects it in a query
     *
     * @param bool $value Boolean value
     */
    public function boolValue(bool $value): string|int
    {
        if ($this->isPostgres()) {
            return $value ? 'true' : 'false';
        }
        return (int)$value;
    }

    /**
     * Get a column as text, to compare it to a string whatever its type
     *
     * PostgreSQL does not compare a number or a date to a string.
     *
     * @param string $column Column name or expression
     */
    public function castToText(string $column): string
    {
        return $this->isPostgres() ? 'CAST(' . $column . ' AS TEXT)' : $column;
    }

    /**
     * Instanciate a select query
     *
     * @param string  $table Table name, without prefix
     * @param ?string $alias Tables alias, optional
     */
    public function select(string $table, ?string $alias = null): Select
    {
        if ($alias === null) {
            return $this->sql->select(
                PREFIX_DB . $table
            );
        } else {
            return $this->sql->select(
                //@phpstan-ignore argument.type (laminas docs are wrong)
                [
                    $alias => PREFIX_DB . $table
                ]
            );
        }
    }

    /**
     * Instanciate an insert query
     *
     * @param string $table Table name, without prefix
     */
    public function insert(string $table): Insert
    {
        return $this->sql->insert(
            PREFIX_DB . $table
        );
    }

    /**
     * Instanciate an update query
     *
     * @param string $table Table name, without prefix
     */
    public function update(string $table): Update
    {
        return $this->sql->update(
            PREFIX_DB . $table
        );
    }

    /**
     * Instanciate a delete query
     *
     * @param string $table Table name, without prefix
     */
    public function delete(string $table): Delete
    {
        return $this->sql->delete(
            PREFIX_DB . $table
        );
    }

    /**
     * Instanciate a DBAL query builder
     *
     * Tables are not prefixed: use PREFIX_DB . Entity::TABLE. Values must be
     * bound as parameters, never concatenated into the query.
     */
    public function qb(): QueryBuilder
    {
        return $this->dbal->createQueryBuilder();
    }

    /**
     * Run a DBAL select query, with results read as Laminas ones
     *
     * Rows are ArrayObject instances, read as \$row->column, and the result set
     * has current() and count(): existing code can switch to a DBAL query without
     * changing how it reads results.
     *
     * @param QueryBuilder $query Select query
     */
    public function rows(QueryBuilder $query): ResultSet
    {
        $results = new ResultSet();
        $results->initialize($query->executeQuery()->fetchAllAssociative());
        return $results;
    }

    /**
     * Start a transaction
     *
     * Nested transactions use savepoints: an inner rollback only cancels what
     * was done since the matching beginTransaction().
     */
    public function beginTransaction(): void
    {
        $this->dbal->beginTransaction();
    }

    /**
     * Commit current transaction
     */
    public function commit(): void
    {
        //from tests, the outermost transaction belongs to the test and is never committed
        $floor = $this->no_commit ? 1 : 0;
        if ($this->dbal->getTransactionNestingLevel() > $floor) {
            try {
                //releases the savepoint of a nested transaction
                $this->dbal->commit();
            } catch (Throwable $e) {
                //refused: what waited for this transaction must not run with a later one
                $level = $this->dbal->getTransactionNestingLevel();
                $this->after_commit = array_values(array_filter(
                    $this->after_commit,
                    static fn(array $entry): bool => $entry[0] <= $level
                ));
                throw $e;
            }
            $level = $this->dbal->getTransactionNestingLevel();
            //what the nested transaction registered now belongs to the outer one
            foreach ($this->after_commit as $index => [$registered, $callback]) {
                $this->after_commit[$index] = [min($registered, $level), $callback];
            }
            if ($level > $floor) {
                //nested transaction: nothing is committed until the outer one is
                return;
            }
        }

        $callbacks = $this->after_commit;
        $this->after_commit = [];
        foreach ($callbacks as [, $callback]) {
            $callback();
        }
    }

    /**
     * Rollback current transaction
     */
    public function rollback(): void
    {
        //nested transactions are rolled back to their savepoint: only drop what they registered
        $level = $this->dbal->getTransactionNestingLevel();
        $this->after_commit = array_values(array_filter(
            $this->after_commit,
            fn(array $entry): bool => $entry[0] < $level
        ));
        $this->dbal->rollBack();
        //rows read during the transaction may not exist anymore
        RowsCache::clear();
    }

    /**
     * Run a callback once the current transaction is committed
     *
     * For changes outside the database (files, ...) that must not happen if the
     * transaction is rolled back. The callback runs at once when no transaction
     * is running, and is dropped if the transaction is rolled back.
     *
     * @param callable(): void $callback Callback
     */
    public function afterCommit(callable $callback): void
    {
        if (!$this->inTransaction()) {
            $callback();
            return;
        }
        $this->after_commit[] = [$this->dbal->getTransactionNestingLevel(), $callback];
    }

    /**
     * Is a transaction actually running?
     */
    public function inTransaction(): bool
    {
        return $this->dbal->isTransactionActive();
    }

    /**
     * Execute query string
     *
     * Selects return a result set of rows, inserts, updates and deletes
     * return the driver result.
     *
     * @param SqlInterface $sql SQL object
     *
     * @return ($sql is Select ? ResultSet : ($sql is Insert|Update|Delete ? Result : ResultSet|Result))
     *
     * @throws Throwable
     */
    public function execute(SqlInterface $sql): ResultSet|Result
    {
        $profiler_mark = self::$profiler instanceof QueryProfiler ? self::$profiler->getMark() : 0;
        try {
            $query_string = $this->sql->buildSqlString($sql);
            $this->last_query = $query_string;
            $this->log($query_string);
            if ($sql instanceof Insert || $sql instanceof Update || $sql instanceof Delete) {
                $table = $sql->getRawState('table');
                RowsCache::forget($table instanceof TableIdentifier ? $table->getTable() : (string)$table);
            }
            $result = $this->db->query(
                $query_string,
                Adapter::QUERY_MODE_EXECUTE
            );
            //Laminas gives a result set for queries returning rows, the driver result otherwise
            if (!$result instanceof ResultSet && !$result instanceof Result) {
                throw new LogicException('Unexpected ' . get_debug_type($result) . ' query result');
            }
            return $result;
        } catch (Throwable $e) {
            if (self::$profiler instanceof QueryProfiler) {
                self::$profiler->profilerFailed($e->getMessage(), $profiler_mark);
            }
            [$loggable_query, $values] = $this->getLoggableQuery($sql);
            //database errors may quote values of the query
            Logs::hideValues($e, $values);
            if ($this->log_execute) {
                Logs::exception($e, 'Query error: ' . $loggable_query);
            }
            if ($this->isDuplicateException($sql, $e)) {
                throw new \OverflowException('Duplicate entry', 0, $e);
            }
            throw $e;
        }
    }

    /**
     * Execute a select that always returns a row: an aggregate without
     * grouping, or a row known to exist
     *
     * @param Select $select Select query
     *
     * @return ArrayObject<string, mixed>
     *
     * @throws LogicException if the query did not return any row
     * @throws Throwable
     */
    public function executeRow(Select $select): ArrayObject
    {
        return $this->execute($select)->current()
            ?? throw new LogicException('Query did not return any row: ' . $this->getLoggableQuery($select)[0]);
    }

    /**
     * Query to log when it fails, with placeholders instead of values,
     * and those values, to keep them out of the logged error.
     * Values may hold passwords, tokens or personal data.
     * Full queries are still written to the SQL debug log when it is enabled.
     *
     * @param SqlInterface $sql SQL object
     *
     * @return array{0: string, 1: array<mixed>}
     */
    private function getLoggableQuery(SqlInterface $sql): array
    {
        try {
            if (!$sql instanceof PreparableSqlInterface) {
                //DDL statements do not carry any value
                return [$this->sql->buildSqlString($sql), []];
            }

            $statement = new StatementContainer();
            $this->sql->getSqlPlatform()
                ->setSubject($sql)
                ->prepareStatement($this->db, $statement);
            return [
                $statement->getSql(),
                $statement->getParameterContainer()?->getNamedArray() ?? []
            ];
        } catch (Throwable) {
            // no log: called while logging the query error itself
            return ['(query cannot be rebuilt)', []];
        }
    }

    /**
     * Global getter method
     *
     * @param string $name name of the variable we want to retrieve
     *
     * @throws RuntimeException
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'db' => $this->db,
            'dbal' => $this->dbal,
            'sql' => $this->sql,
            'driver' => $this->db->getDriver(),
            'connection' => $this->db->getDriver()->getConnection(),
            'platform' => $this->db->getPlatform(),
            'query_string' => $this->last_query,
            'type_db' => $this->type_db,
            default => throw new RuntimeException('Unknown property ' . $name),
        };
    }

    /**
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the variable we want to retrieve
     */
    public function __isset(string $name): bool
    {
        return match ($name) {
            'db', 'dbal', 'sql', 'driver', 'connection', 'platform', 'query_string', 'type_db' => true,
            default => property_exists($this, $name),
        };
    }

    /**
     * Get the name of the database we are connected to
     *
     * Read from the connection options rather than from NAME_DB, so it stays
     * correct when the adapter has been built from an explicit DSN.
     */
    public function getDatabase(): string
    {
        return $this->options['database'];
    }

    /**
     * Get database information
     *
     * @return array<string, string|null>
     */
    public function getInfos(): array
    {
        $infos = [
            'engine'    => null,
            'version'   => null,
            'size'      => null,
            'log_size'  => null,
            'sql_mode'  => ''
        ];

        if ($this->isPostgres()) {
            $infos['engine'] = 'PostgreSQL';
            $sql = 'SHOW server_version';
            $result = $this->queryRow($sql);
            $infos['version'] = $result['server_version'];

            $sql = 'SELECT pg_database_size(current_database())';
            $result = $this->queryRow($sql);
            $infos['size'] = (string)round($result['pg_database_size'] / 1024 / 1024);
        } else {
            $sql = 'SELECT @@sql_mode as mode, @@version AS version, @@version_comment AS version_comment';
            $result = $this->queryRow($sql);

            $infos['engine']    = $result['version_comment'];
            $infos['version']   = $result['version'];
            $infos['sql_mode']  = $result['mode'];

            $size_sql = 'SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 1) AS dbsize'
                . ' FROM information_schema.tables WHERE table_schema = DATABASE()';
            $result = $this->queryRow($size_sql);

            $infos['size'] = $result['dbsize'];
        }

        return $infos;
    }

    /**
     * Handle sequence on PostgreSQL
     *
     * When inserting a value on a field with a sequence,
     * this one is not incremented.
     * This happens when installing system values (for status, titles, ...)
     *
     * @see https://bugs.galette.eu/issues/1158
     * @see https://bugs.galette.eu/issues/1374
     *
     * @param string $table    Table name
     * @param string $pkcol    Primary key column name
     * @param int    $expected Expected sequence value
     */
    public function handleSequence(string $table, string $pkcol, int $expected): void
    {
        if ($this->isPostgres()) {
            //check for Postgres sequence
            //see https://bugs.galette.eu/issues/1158
            //see https://bugs.galette.eu/issues/1374
            $seq = $this->getSequenceName($table, $pkcol);

            $select = $this->select($seq);
            $select->columns(['last_value']);
            $result = $this->executeRow($select);
            if ($result->last_value < $expected) {
                $this->db->query(
                    'SELECT setval(\'' . PREFIX_DB . $seq . '\', ' . $expected . ')',
                    Adapter::QUERY_MODE_EXECUTE
                );
            }
        }
    }

    /**
     * Get sequence name
     *
     * @param string $table    Table name
     * @param string $pkcol    Primary key column name
     * @param bool   $prefixed Whether to prefix the sequence name
     */
    public function getSequenceName(string $table, string $pkcol, bool $prefixed = false): string
    {
        return sprintf(
            '%s%s_%s_seq',
            $prefixed ? PREFIX_DB : '',
            $table,
            $pkcol
        );
    }

    /**
     * Check if current exception is on a duplicate key
     *
     * @param SqlInterface|QueryBuilder|null $sql       SQL object; only Laminas inserts are checked
     * @param Throwable                      $exception Exception to check
     */
    public function isDuplicateException(SqlInterface|QueryBuilder|null $sql, Throwable $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }
        return $sql instanceof Insert && $exception instanceof \PDOException
            && (
                (!$this->isPostgres() && ($exception->errorInfo[1] ?? null) === 1062)
                || ($this->isPostgres() && $exception->getCode() == 23505)
            )
        ;
    }

    /**
     * Check if current exception is related to a remaining foreign key
     *
     * @param Throwable $exception Exception to check
     */
    public function isForeignKeyException(Throwable $exception): bool
    {
        if ($exception instanceof ForeignKeyConstraintViolationException) {
            return true;
        }
        return $exception instanceof \PDOException
            && (
                (!$this->isPostgres() && in_array($exception->errorInfo[1] ?? null, [1217, 1451]))
                || ($this->isPostgres() && in_array($exception->getCode(), [23503, 23001]))
            )
        ;
    }

    /**
     * Check if current exception is related to a missing table or view
     *
     * @param Throwable $exception Exception to check
     */
    public function isMissingTableException(Throwable $exception): bool
    {
        if ($exception instanceof TableNotFoundException) {
            return true;
        }
        return $exception instanceof \PDOException
            && (
                (!$this->isPostgres() && ($exception->errorInfo[1] ?? null) === 1146)
                || ($this->isPostgres() && $exception->getCode() == '42P01')
            )
        ;
    }

    /**
     * Drops a table
     *
     * @param string $table   Table name, without prefix
     * @param bool   $maymiss Whether the table can be missing, defaults to false
     */
    public function drop(string $table, bool $maymiss = false): void
    {
        $sql = 'DROP TABLE ';
        if ($maymiss === true) {
            $sql .= 'IF EXISTS ';
        }
        $sql .= PREFIX_DB . $table;
        $this->db->query(
            $sql,
            Adapter::QUERY_MODE_EXECUTE
        );
    }

    /**
     * Log queries in specific file
     *
     * @param string $query Query to add in logs
     */
    protected function log(string $query): void
    {
        if (Galette::isSqlDebugEnabled()) {
            $logfile = GALETTE_LOGS_PATH . 'galette_sql.log';
            file_put_contents($logfile, $query . "\n", FILE_APPEND);
        }
    }

    /**
     * Get last generated value
     *
     * @param object $entity Entity instance
     */
    public function getLastGeneratedValue(object $entity): int
    {
        // @phpstan-ignore arguments.count (laminas does not respect its own interfaces)
        return (int)$this->driver->getLastGeneratedValue(
            $this->isPostgres()
                ? $this->getSequenceName(
                    $this->getEntityConstant($entity, 'TABLE'),
                    $this->getEntityConstant($entity, 'PK'),
                    prefixed: true
                )
                : null
        );
    }

    /**
     * Get a table description constant of an entity
     *
     * @param object $entity Entity instance
     * @param string $name   Constant name
     *
     * @throws \LogicException when the entity does not describe its table
     */
    private function getEntityConstant(object $entity, string $name): string
    {
        $constant = $entity::class . '::' . $name;
        $value = defined($constant) ? constant($constant) : null;
        if (!is_string($value)) {
            throw new \LogicException($constant . ' must be defined as a string.');
        }
        return $value;
    }

    /**
     * Get MySQL warnings
     *
     * @return array<ArrayObject<string, string|int>>
     */
    public function getWarnings(): array
    {
        $results = $this->queryRows('SHOW WARNINGS');

        $warnings = [];
        foreach ($results as $result) {
            $warnings[] = $result;
        }

        return $warnings;
    }

    /**
     * Is current database engine supported?
     */
    public function isEngineSUpported(): bool
    {
        $infos = $this->getInfos();
        $version = $infos['version'];
        if ($this->isPostgres()) {
            $min_version = GALETTE_PGSQL_MIN;
        } else {
            $min_version = str_contains((string)$version, '-MariaDB') ? GALETTE_MARIADB_MIN : GALETTE_MYSQL_MIN;
        }

        $version = preg_replace('/^((\d+\.?)+).*$/', '$1', (string)$version);
        return version_compare($version, $min_version, '>=');
    }

    /**
     * Get not supported database version message
     */
    public function getUnsupportedMessage(): string
    {
        $infos = $this->getInfos();
        $version = $infos['version'];
        if ($this->isPostgres()) {
            $engine = 'PostgreSQL';
            $min_version = GALETTE_PGSQL_MIN;
        } else {
            $engine = str_contains((string)$version, '-MariaDB') ? 'MariaDB' : 'MySQL';
            $min_version = str_contains((string)$version, '-MariaDB') ? GALETTE_MARIADB_MIN : GALETTE_MYSQL_MIN;
        }

        $version = preg_replace('/^((\d+\.?)+).*$/', '$1', (string)$version);

        return sprintf(
            _T('Minimum version for %1$s engine is %2$s, %1$s %3$s found!'),
            $engine,
            $min_version,
            $version
        );
    }

    /**
     * Check if a query will cause an implicit commit in MySQL
     */
    public function willMysqlImplicitCommit(string $query): bool
    {
        if ($this->isPostgres()) {
            return false;
        }

        //note: "SET autocommit=1" also causes an implicit commit,
        //but we won't check for that here - that would be a terrible idea to use it anyway
        $implicit_commit_statements = [
            'ALTER',
            'CREATE',
            'DROP',
            'RENAME',
            'TRUNCATE',
            'ANALYZE',
            'OPTIMIZE',
            'REPAIR'
        ];

        foreach ($implicit_commit_statements as $implicit_commit_statement) {
            if (preg_match('/^\s*' . preg_quote($implicit_commit_statement, '/') . '\b/i', trim($query)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Set no commit mode (for tests)
     */
    public function setNoCommit(bool $no_commit = true): self
    {
        $this->no_commit = $no_commit;
        return $this;
    }
}
