<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Tests\BaseGaletteTestCase;
use Galette\Updater\AbstractUpdater;

use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fileperms;
use function Safe\glob;
use function Safe\json_decode;
use function Safe\mkdir;
use function Safe\putenv;
use function Safe\realpath;
use function Safe\rmdir;
use function Safe\shell_exec;
use function Safe\unlink;

/**
 * Install tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Install extends BaseGaletteTestCase
{
    protected string $app_mode = 'INSTALL';
    private \Galette\Core\Install $install;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        setlocale(LC_ALL, 'en_US');
        $this->install = new \Galette\Core\Install();
    }

    /**
     * Test constructor
     */
    public function testConstructor(): void
    {
        $install = new \Galette\Core\Install();

        $step = $install->isCheckStep();
        $this->assertTrue($step);

        $mode = $install->getMode();
        $this->assertNull($mode);

        $is_install = $install->isInstall();
        $this->assertFalse($is_install);

        $is_upgrade = $install->isUpgrade();
        $this->assertFalse($is_upgrade);

        $title = $install->getStepDetail('title');
        $this->assertSame('Checks', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html', $documentation);
    }

    /**
     * Tests update scripts list
     */
    public function testGetUpgradeScripts(): void
    {
        $update_scripts = \Galette\Core\Install::getUpdateScripts(
            GALETTE_BASE_PATH . '/install',
            'pgsql',
            \Galette\Core\Install::OLDEST_VERSION
        );

        $knowns = [
            '0.71'  => 'upgrade-to-0.71-pgsql.sql',
            '0.74'  => 'upgrade-to-0.74-pgsql.sql',
            '0.75'  => 'upgrade-to-0.75-pgsql.sql',
            '0.76'  => 'upgrade-to-0.76-pgsql.sql',
            '0.8'   => 'upgrade-to-0.8.php',
            '0.81'  => 'upgrade-to-0.81-pgsql.sql',
            '0.82'  => 'upgrade-to-0.82-pgsql.sql',
            '0.91'  => 'upgrade-to-0.91-pgsql.sql',
            '0.92'  => 'upgrade-to-0.92-pgsql.sql',
            '0.93'  => 'upgrade-to-0.93-pgsql.sql',
            '0.931' => 'upgrade-to-0.931-pgsql.sql',
            '0.94'  => 'upgrade-to-0.94-pgsql.sql',
            '0.95'  => 'upgrade-to-0.95-pgsql.sql',
            '0.96'  => 'upgrade-to-0.96-pgsql.sql',
            '1.10'  => 'upgrade-to-1.10.php',
            '1.20'  => 'upgrade-to-1.20.php',
            '1.201' => 'upgrade-to-1.201-pgsql.sql',
            '1.21'  => 'upgrade-to-1.21.php',
            '1.30'  => 'upgrade-to-1.30.php'
        ];

        $this->assertSame($knowns, $update_scripts);

        $update_scripts = \Galette\Core\Install::getUpdateScripts(
            GALETTE_BASE_PATH . '/install',
            'pgsql',
            '0.8'
        );

        //if we're from 0.8.0, there are 5 less update scripts
        $this->assertCount(count($knowns) - 5, $update_scripts);

        $update_scripts = \Galette\Core\Install::getUpdateScripts(
            GALETTE_BASE_PATH . '/install'
        );

        //without specifying database nor version, we got all update scripts
        $this->assertEquals(array_values($update_scripts), array_keys($knowns));

        $this->install->setMode(\Galette\Core\Install::UPDATE);
        $errors = [];
        $this->install->setDbType(\Galette\Core\Db::PGSQL, $errors);
        $this->install->setInstalledVersion(\Galette\Core\Install::OLDEST_VERSION);
        $update_scripts = $this->install->getScripts(
            GALETTE_BASE_PATH . '/install'
        );

        $this->assertSame($knowns, $update_scripts);

        //plugins have only one script for installation
        $this->install->setMode(\Galette\Core\Install::INSTALL);
        $update_scripts = $this->install->getScripts(
            GALETTE_BASE_PATH . '/install'
        );

        $this->assertSame(['current' => \Galette\Core\Db::PGSQL . '.sql'], $update_scripts);

        //tables of Galette are described in PHP
        $this->assertSame([], $this->install->getScripts());
    }

    /**
     * Test type step
     */
    public function testTypeStep(): void
    {
        $this->install->atTypeStep();

        $step = $this->install->isTypeStep();
        $this->assertTrue($step);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Installation mode', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#installation-type', $documentation);
    }

    /**
     * Test DB installation step
     */
    public function testInstallDbStep(): void
    {
        $this->install->setMode(\Galette\Core\Install::INSTALL);
        $this->install->atDbStep();

        $is_install = $this->install->isInstall();
        $is_upgrade = $this->install->isUpgrade();

        $this->assertTrue($is_install);
        $this->assertFalse($is_upgrade);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Database', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#database', $documentation);

        $this->install->atPreviousStep();
        $step = $this->install->isTypeStep();
        $this->assertTrue($step);
    }

    /**
     * Test DB upgrade step
     */
    public function testUpgradeDbStep(): void
    {
        $this->install->setMode(\Galette\Core\Install::UPDATE);
        $this->install->atDbStep();

        $is_install = $this->install->isInstall();
        $is_upgrade = $this->install->isUpgrade();

        $this->assertFalse($is_install);
        $this->assertTrue($is_upgrade);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Database', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#database', $documentation);

        $this->install->atPreviousStep();
        $step = $this->install->isTypeStep();

        $this->assertTrue($step);
    }

    /**
     * Test unknown mode
     */
    public function testUnknownMode(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown mode "nonsense"');
        $this->install->setMode('nonsense');
    }

    /**
     * Test Db types
     */
    public function testSetDbType(): void
    {
        $types = [
            \Galette\Core\Db::MYSQL,
            \Galette\Core\Db::PGSQL
        ];

        foreach ($types as $t) {
            $errors = [];

            $this->install->setDbType($t, $errors);
            $type = $this->install->getDbType();

            $this->assertSame($t, $type);
            $this->assertCount(0, $errors);
        }

        $errors = [];
        $this->install->setDbType('nonsense', $errors);

        $this->assertSame(['Database type unknown'], $errors);

        $post_check = $this->install->postCheckDb();
        $this->assertFalse($post_check);
    }

    /**
     * Test Db chack step (same for install and upgrade)
     */
    public function testDbCheckStep(): void
    {
        $errors = [];
        $this->install->setDbType(TYPE_DB, $errors);
        $this->install->setDsn(
            host: HOST_DB,
            port: PORT_DB,
            name: NAME_DB,
            user: USER_DB,
            pass: PWD_DB
        );
        $this->install->setTablesPrefix(
            PREFIX_DB
        );
        $this->install->atDbCheckStep();

        $step = $this->install->isDbCheckStep();
        $this->assertTrue($step);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Database access and permissions', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#id1', $documentation);

        $connected = $this->install->testDbConnexion();
        $this->assertTrue($connected);

        $host = $this->install->getDbHost();
        $this->assertSame(HOST_DB, $host);

        $port = $this->install->getDbPort();
        $this->assertSame(PORT_DB, $port);

        $name = $this->install->getDbName();
        $this->assertSame(NAME_DB, $name);

        $user = $this->install->getDbUser();
        $this->assertSame(USER_DB, $user);

        $prefix = $this->install->getTablesPrefix();
        $this->assertSame(PREFIX_DB, $prefix);

        $pass = $this->install->getDbPass();
        $this->assertSame(PWD_DB, $pass);

        $post_check = $this->install->postCheckDb();
        $this->assertTrue($post_check);

        $this->install->atPreviousStep();
        $step = $this->install->isDbStep();
        $this->assertTrue($step);
    }

    /**
     * Test db install step
     */
    public function testDbInstallStep(): void
    {
        $errors = [];
        $this->install->setDbType(TYPE_DB, $errors);
        $this->install->setDsn(
            host: HOST_DB,
            port: PORT_DB,
            name: NAME_DB,
            user: USER_DB,
            pass: PWD_DB
        );
        $this->install->setTablesPrefix(
            PREFIX_DB
        );

        $this->install->atDbInstallStep();

        $step = $this->install->isDbinstallStep();
        $this->assertTrue($step);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Tables Creation', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#create-tables', $documentation);

        $post_check = $this->install->postCheckDb();
        $this->assertTrue($post_check);

        $this->install->atPreviousStep();
        $step = $this->install->isDbCheckStep();
        $this->assertTrue($step);
    }

    /**
     * Test admin step
     */
    public function testAdminStep(): void
    {
        $this->install->atAdminStep();

        $step = $this->install->isAdminStep();
        $this->assertTrue($step);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Admin parameters', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#admin-parameters', $documentation);

        $post_check = $this->install->postCheckDb();
        $this->assertTrue($post_check);
        $this->expectNoLogEntry();

        $this->install->atPreviousStep();
        //db install cannot be run twice, step is still Admin
        $step = $this->install->isAdminStep();
        $this->assertTrue($step);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'It is forbidden to rerun database install!');
    }

    /**
     * Test theme of the new instance: default one unless another is asked for
     */
    public function testTheme(): void
    {
        $this->assertNull($this->install->getTheme());
        $this->install->setTheme(\Galette\Core\Themes::BASE);
        $this->assertSame(\Galette\Core\Themes::BASE, $this->install->getTheme());

        $this->expectException(\InvalidArgumentException::class);
        $this->install->setTheme('test_' . uniqid());
    }

    /**
     * Test the code stored in the installer enable file
     */
    public function testEnableCode(): void
    {
        $enable_file = $this->install->getEnableInstallFilePath();
        $backup = file_exists($enable_file) ? file_get_contents($enable_file) : null;

        try {
            //no file, no code; nothing is accepted
            if ($backup !== null) {
                unlink($enable_file);
            }
            $this->assertNull($this->install->getEnableCode());
            $this->assertFalse($this->install->checkEnableCode(''));
            $this->assertFileDoesNotExist($enable_file);

            //a code is written in an empty file, and kept
            file_put_contents($enable_file, '');
            $code = $this->install->getEnableCode();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string)$code);
            $this->assertSame($code, trim(file_get_contents($enable_file)));
            $this->assertSame($code, (new \Galette\Core\Install())->getEnableCode());

            $this->assertTrue($this->install->checkEnableCode((string)$code));
            $this->assertTrue($this->install->checkEnableCode(' ' . $code . "\n"));
            $this->assertFalse($this->install->checkEnableCode(''));
            $this->assertFalse($this->install->checkEnableCode('0'));
            $this->assertFalse($this->install->checkEnableCode(substr((string)$code, 0, 8)));

            //it can be chosen
            file_put_contents($enable_file, "my own code\r\n");
            $this->assertSame('my own code', $this->install->getEnableCode());
            $this->assertTrue($this->install->checkEnableCode('my own code'));
            $this->assertFalse($this->install->checkEnableCode((string)$code));

            //but not when it is too short
            file_put_contents($enable_file, "short\n");
            $this->assertFalse($this->install->checkEnableCode('short'));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string)$this->install->getEnableCode());
        } finally {
            if ($backup !== null) {
                file_put_contents($enable_file, $backup);
            } elseif (file_exists($enable_file)) {
                unlink($enable_file);
            }
        }
    }

    /**
     * Test the installation code when the enable file belongs to someone else
     */
    public function testEnableCodeUnwritableFile(): void
    {
        $enable_file = $this->install->getEnableInstallFilePath();
        $directory = dirname($enable_file);
        $mode = fileperms($directory) & 0o777;
        $backup = file_exists($enable_file) ? file_get_contents($enable_file) : null;

        try {
            //file cannot be written, but it can be replaced
            file_put_contents($enable_file, '');
            chmod($enable_file, 0o444);
            $code = $this->install->getEnableCode();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string)$code);
            $this->assertSame($code, trim(file_get_contents($enable_file)));
            $this->assertFileDoesNotExist($enable_file . '.new');

            //neither file nor directory can be written: nothing is accepted
            unlink($enable_file);
            file_put_contents($enable_file, '');
            chmod($enable_file, 0o444);
            chmod($directory, 0o555);
            clearstatcache();
            if (is_writable($enable_file)) {
                $this->markTestSkipped('Permissions are not enforced for the current user');
            }
            $this->assertNull($this->install->getEnableCode());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to write installer enable file');
            $this->assertSame('', file_get_contents($enable_file));

            //file cannot be read
            chmod($enable_file, 0o000);
            clearstatcache();
            $this->assertNull($this->install->getEnableCode());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to read installer enable file');
        } finally {
            chmod($directory, $mode);
            if (file_exists($enable_file)) {
                chmod($enable_file, 0o644);
                unlink($enable_file);
            }
            if ($backup !== null) {
                file_put_contents($enable_file, $backup);
            }
        }
    }

    /**
     * Test installer enable file lifecycle (fail-safe: presence enables)
     */
    public function testInstallEnabledLifecycle(): void
    {
        $enable_file = $this->install->getEnableInstallFilePath();

        //preserve any pre-existing enable file
        $preexisting = file_exists($enable_file);
        $backup = $preexisting ? file_get_contents($enable_file) : null;
        if ($preexisting) {
            unlink($enable_file);
        }

        try {
            //absent by default => installer disabled
            $this->assertFalse($this->install->isInstallEnabled());

            //the admin creates the file => installer enabled
            file_put_contents($enable_file, '');
            $this->assertTrue($this->install->isInstallEnabled());

            //Galette removes it on success => installer disabled again
            $this->assertTrue($this->install->disableInstaller());
            $this->assertFalse($this->install->isInstallEnabled());
            $this->assertFileDoesNotExist($enable_file);

            //disabling an already disabled installer is a no-op success
            $this->assertTrue($this->install->disableInstaller());
        } finally {
            if ($preexisting) {
                file_put_contents($enable_file, (string)$backup);
            }
        }
    }

    /**
     * Test loading existing config for an update (credentials, including password)
     */
    public function testLoadExistingConfigForUpdate(): void
    {
        //the update loader reads everything, including the password
        $errors = [];
        $loaded = $this->install->loadExistingConfigForUpdate($errors);
        $this->assertTrue($loaded, implode(', ', $errors));
        $this->assertCount(0, $errors);

        //values are read from the on-disk config file (which the test env may
        //override at runtime), so assert they are populated rather than equal
        //to the live constants. The key point is the password IS loaded, unlike
        //the legacy loadExistingConfig() which leaves it null.
        $this->assertNotEmpty($this->install->getDbType());
        $this->assertNotEmpty($this->install->getDbPort());
        $this->assertNotEmpty($this->install->getDbHost());
        $this->assertNotEmpty($this->install->getDbUser());
        $this->assertNotEmpty($this->install->getDbName());
        $this->assertNotEmpty($this->install->getTablesPrefix());
        $this->assertNotEmpty($this->install->getDbPass());
    }

    /**
     * Test loading existing config to prefill the database step, without any port
     */
    public function testLoadExistingConfigWithoutPort(): void
    {
        //configuration files written before Galette 0.7 have no port; a posted
        //port is not read from the file either, which leaves it missing the same way
        $errors = [];
        $this->install->loadExistingConfig(['install_dbport' => '1'], $errors);
        $this->assertCount(0, $errors);

        $this->assertNotEmpty($this->install->getDbHost());
        $this->assertNotEmpty($this->install->getDbUser());
        $this->assertNotEmpty($this->install->getDbName());
        $this->assertSame(
            (string)($this->install->getDbType() === \Galette\Core\Db::PGSQL
                ? \Galette\Core\Db::PGSQL_DEFAULT_PORT
                : \Galette\Core\Db::MYSQL_DEFAULT_PORT),
            $this->install->getDbPort()
        );
    }

    /**
     * Test reading existing database password alone
     */
    public function testGetExistingDbPass(): void
    {
        $errors = [];
        $this->install->loadExistingConfigForUpdate($errors);
        $this->assertSame($this->install->getDbPass(), $this->install->getExistingDbPass());
    }

    /**
     * Passwords that need care once written in a PHP file
     *
     * @return array<string, array{string}>
     */
    public static function configPasswordsProvider(): array
    {
        return [
            'simple' => ['g@l3tte'],
            'empty' => [''],
            'quote' => ["it's"],
            'double quote' => ['a"b'],
            'backslash' => ['a\b'],
            'two backslashes' => ['a\\\\b'],
            'trailing backslash' => ['ab\\'],
            'backslash and quote' => ["a\\'b"],
            'dollar' => ['$ab{$c}$1'],
            'end of statement' => ["a'); echo 'b"],
        ];
    }

    /**
     * Test configuration file is valid PHP, and read back as it was written
     *
     * @param string $password Database password
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configPasswordsProvider')]
    public function testWriteConfFile(string $password): void
    {
        $conffile = GALETTE_CONFIG_PATH . 'config.inc.php';
        $backup = file_get_contents($conffile);

        try {
            $errors = [];
            $this->install->setDbType(TYPE_DB, $errors);
            $this->install->setDsn(host: 'localhost', port: '1234', name: 'db_name', user: "o'user", pass: $password);
            $this->install->setTablesPrefix('galette_');
            $this->assertTrue($this->install->writeConfFile());

            //constants are already defined in current process
            $output = shell_exec(
                escapeshellarg(PHP_BINARY)
                . ' -r ' . escapeshellarg('require $argv[1]; echo json_encode([USER_DB, PWD_DB, PREFIX_DB]);')
                . ' -- ' . escapeshellarg($conffile)
            );
            $this->assertSame(["o'user", $password, 'galette_'], json_decode(self::notNull($output), associative: true));

            $install = new \Galette\Core\Install();
            $this->assertTrue($install->loadExistingConfigForUpdate($errors), implode(', ', $errors));
            $this->assertSame("o'user", $install->getDbUser());
            $this->assertSame($password, $install->getDbPass());
            $this->assertSame($password, $install->getExistingDbPass());
        } finally {
            file_put_contents($conffile, $backup);
        }
    }

    /**
     * Test a configuration file that is refused does not replace database information already entered
     */
    public function testLoadRefusedConfigForUpdate(): void
    {
        $conffile = GALETTE_CONFIG_PATH . 'config.inc.php';
        $backup = file_get_contents($conffile);

        try {
            $errors = [];
            $this->install->setDbType(TYPE_DB, $errors);
            $this->install->setDsn(host: 'former', port: '1234', name: 'db_name', user: 'user', pass: 'pass');
            $this->install->setTablesPrefix('former_');
            file_put_contents(
                $conffile,
                str_replace("'" . TYPE_DB . "'", "'unknown'", $this->install->getConfigFileContents())
            );

            $this->install->setDsn(host: 'entered', port: '1234', name: 'db_name', user: 'user', pass: 'pass');
            $this->install->setTablesPrefix('entered_');
            $this->assertFalse($this->install->loadExistingConfigForUpdate($errors));
            $this->assertCount(1, $errors);
            $this->assertSame('entered', $this->install->getDbHost());
            $this->assertSame('entered_', $this->install->getTablesPrefix());
        } finally {
            file_put_contents($conffile, $backup);
        }
    }

    /**
     * Test an invalid configuration file, from an unescaped password, is written again
     */
    public function testWriteConfFileReplacesInvalid(): void
    {
        $conffile = GALETTE_CONFIG_PATH . 'config.inc.php';
        $backup = file_get_contents($conffile);

        try {
            $errors = [];
            $this->install->setDbType(TYPE_DB, $errors);
            $this->install->setDsn(host: 'localhost', port: '1234', name: 'db_name', user: 'user', pass: "it's");
            $this->install->setTablesPrefix('galette_');

            $expected = $this->install->getConfigFileContents();
            file_put_contents($conffile, str_replace("it\\'s", "it's", $expected));
            $this->assertNull($this->install->getExistingDbPass());

            $this->assertTrue($this->install->writeConfFile());
            $this->assertSame($expected, file_get_contents($conffile));
        } finally {
            file_put_contents($conffile, $backup);
        }
    }

    /**
     * A password provided by the environment wins, and is not written to the configuration file
     */
    public function testProvidedDbPass(): void
    {
        $this->install->setMode(\Galette\Core\Install::UPDATE);
        $name = \Galette\Core\ProvidedSecret::DATABASE_PASSWORD;
        putenv($name . '=from-environment');
        try {
            $this->assertSame('from-environment', $this->install->getExistingDbPass());

            $errors = [];
            $this->assertTrue($this->install->loadExistingConfigForUpdate($errors));
            $this->assertSame('from-environment', $this->install->getDbPass());

            $contents = $this->install->getConfigFileContents();
            $this->assertStringNotContainsString('from-environment', $contents);
            $this->assertStringNotContainsString("define('PWD_DB'", $contents);
            $this->assertStringContainsString("define('USER_DB'", $contents);
        } finally {
            putenv($name);
        }
    }

    /**
     * The database uses the provided password, not the configured one
     */
    public function testDbUsesProvidedPass(): void
    {
        $name = \Galette\Core\ProvidedSecret::DATABASE_PASSWORD;
        putenv($name . '=from-environment');
        try {
            new \Galette\Core\Db();
            $this->fail('Connected with a wrong password');
        } catch (\Doctrine\DBAL\Exception\ConnectionException) {
            $this->expectLogEntry(\Analog\Analog::ALERT, '[Db] Error (');
        } finally {
            putenv($name);
        }
    }

    /**
     * An upgrade keeps a password the configuration file reads from elsewhere,
     * instead of writing it in clear
     */
    public function testComputedDbPassIsKept(): void
    {
        $conffile = GALETTE_CONFIG_PATH . 'config.inc.php';
        $original = file_get_contents($conffile);
        $config = "<?php
define('TYPE_DB', '" . TYPE_DB . "');
define('HOST_DB', '" . HOST_DB . "');
define('PORT_DB', '" . PORT_DB . "');
define('USER_DB', '" . USER_DB . "');
define('PWD_DB', trim(file_get_contents('/run/secrets/db')));
define('NAME_DB', '" . NAME_DB . "');
define('PREFIX_DB', '" . PREFIX_DB . "');
";

        $errors = [];
        $this->install->setDbType(TYPE_DB, $errors);
        $this->install->setDsn(host: HOST_DB, port: PORT_DB, name: NAME_DB, user: USER_DB, pass: 'typed');
        $this->install->setTablesPrefix(PREFIX_DB);

        try {
            file_put_contents($conffile, $config);

            $this->install->setMode(\Galette\Core\Install::UPDATE);
            $this->assertTrue($this->install->writeConfFile());
            $this->assertSame($config, file_get_contents($conffile));

            //anything else that changed is written, the password is still kept
            $this->install->setDsn(host: 'elsewhere', port: PORT_DB, name: NAME_DB, user: USER_DB, pass: 'typed');
            $this->assertTrue($this->install->writeConfFile());
            $this->assertSame(
                str_replace("'HOST_DB', '" . HOST_DB . "'", "'HOST_DB', 'elsewhere'", $config),
                file_get_contents($conffile)
            );

            //variables of the file are not kept: an expression relying on them would be broken
            file_put_contents(
                $conffile,
                str_replace("trim(file_get_contents('/run/secrets/db'))", '$password', $config)
            );
            $this->assertStringContainsString("define('PWD_DB', 'typed');", $this->install->getConfigFileContents());
            $environment = "\$_ENV['DB_PASSWORD']";
            file_put_contents(
                $conffile,
                str_replace("trim(file_get_contents('/run/secrets/db'))", $environment, $config)
            );
            $this->assertStringContainsString("define('PWD_DB', " . $environment . ");", $this->install->getConfigFileContents());

            //a new installation has its own password
            $this->install->setMode(\Galette\Core\Install::INSTALL);
            $this->assertStringContainsString("define('PWD_DB', 'typed');", $this->install->getConfigFileContents());
        } finally {
            file_put_contents($conffile, $original);
        }
    }

    /**
     * Test database constants are defined only once (idempotent)
     */
    public function testInitDbConstantsIdempotent(): void
    {
        $errors = [];
        $this->install->setDbType(TYPE_DB, $errors);
        $this->install->setDsn(host: HOST_DB, port: PORT_DB, name: NAME_DB, user: USER_DB, pass: PWD_DB);
        $this->install->setTablesPrefix(PREFIX_DB);

        //constants are already defined by the bootstrap; calling this again
        //must not raise a "constant already defined" error
        $this->install->initDbConstants();
        $this->install->initDbConstants();

        $this->assertSame([], $errors);
    }

    /**
     * Test galette initialization
     */
    public function testInitStep(): void
    {
        $this->install->atGaletteInitStep();

        $step = $this->install->isGaletteInitStep();
        $this->assertTrue($step);

        $title = $this->install->getStepDetail('title');
        $this->assertSame('Galette initialization', $title);

        $documentation = $this->install->getStepDetail('documentation');
        $this->assertSame('installation/galette.html#initialize', $documentation);

        $post_check = $this->install->postCheckDb();
        $this->assertTrue($post_check);
    }

    /**
     * Superadmin password follows the default rules of all passwords
     */
    public function testAdminPasswordChecker(): void
    {
        $checker = $this->install->getAdminPasswordChecker($this->zdb, 'gadmin');

        $report = $checker->getReport('aB1');
        $this->assertFalse($report['valid']);
        $this->assertSame(0, $report['score']);
        $this->assertSame(3, $report['required']);
        $this->assertSame('Too short (8 characters minimum, 3 found)', $report['errors'][0]);
        $this->assertNotEmpty($report['feedback']);

        //long enough, but too common
        $report = $checker->getReport('Password123');
        $this->assertFalse($report['valid']);
        $this->assertSame(['Password is blacklisted!'], $report['errors']);

        //all kinds of characters, but easy to guess
        $report = $checker->getReport('abcdeFGH1!');
        $this->assertFalse($report['valid']);
        $this->assertSame(2, $report['score']);

        //built on the login
        $report = $checker->getReport('gadmin-2026');
        $this->assertFalse($report['valid']);
        $this->assertContains('Your personal information is easy to guess.', $report['feedback']);

        $report = $checker->getReport('three small biscuits');
        $this->assertTrue($report['valid']);
        $this->assertSame(4, $report['score']);
        $this->assertSame([], $report['errors']);
    }


    /**
     * Galette release a database version comes from
     */
    public function testReleaseName(): void
    {
        $this->assertSame('1.3.x', \Galette\Core\Install::getReleaseName('1.300'));
        $this->assertSame('1.3.x', \Galette\Core\Install::getReleaseName('1.30'));
        $this->assertSame('2.0.x', \Galette\Core\Install::getReleaseName('2.000'));
        //these ones are not release names, and are kept as is
        $this->assertSame('0.70', \Galette\Core\Install::getReleaseName('0.70'));
        $this->assertSame('0.96', \Galette\Core\Install::getReleaseName('0.96'));
    }

    /**
     * Steps of an update are not named as those of an installation
     */
    public function testUpdateSteps(): void
    {
        $this->install->setMode(\Galette\Core\Install::UPDATE);
        $this->install->atCheckStep();
        $this->assertSame('Before updating', $this->install->getStepDetail('title'));
        $this->assertSame('installation/update.html', $this->install->getStepDetail('documentation'));

        $this->install->atDbUpgradeStep();
        $this->assertSame('Update result', $this->install->getStepDetail('title'));
        $this->install->atEndStep();
        $this->assertSame('Update result', $this->install->getStepDetail('title'));
        $this->assertSame('installation/update.html', $this->install->getStepDetail('documentation'));
    }

    /**
     * Test report checklist: folded, with failures and their reason ahead
     */
    public function testReportChecklist(): void
    {
        $report = [
            ['message' => 'CREATE TABLE one', 'res' => true],
            ['message' => "DEFAULT '<b>'", 'res' => false, 'debug' => 'relation <two> is missing'],
        ];

        $html = $this->install->getReportChecklist('Operations', $report);
        $this->assertStringContainsString('class="ui red message failures"', $html);
        $this->assertStringContainsString('relation &lt;two&gt; is missing', $html);
        $this->assertStringContainsString('<span class="count">1/2</span>', $html);
        $this->assertStringContainsString('<details class="checklist">', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertSame(3, substr_count($html, '<li>'));

        $html = $this->install->getReportChecklist('Operations', [$report[0]]);
        $this->assertStringNotContainsString('failures', $html);
        $this->assertStringNotContainsString('warnings', $html);
        $this->assertStringContainsString('<span class="count">1/1</span>', $html);

        //warnings are not failures, but must be seen without unfolding the list
        $warning = ['message' => 'Choose <currency>', 'res' => true, 'type' => AbstractUpdater::REPORT_WARNING];
        $html = $this->install->getReportChecklist('Operations', [$report[0], $warning]);
        $this->assertStringNotContainsString('failures', $html);
        $this->assertStringContainsString('class="ui orange message warnings"', $html);
        $this->assertStringContainsString('<li>Choose &lt;currency&gt;</li>', $html);
        $this->assertStringContainsString('<span class="count">2/2</span>', $html);
        $this->assertSame(1, substr_count($html, 'orange exclamation triangle'));

        //messages of several reports come together, ahead of their details
        $html = $this->install->getReportMessages([$report[1], $warning], 'Plugin <one>');
        $this->assertStringContainsString('Failed operations - Plugin &lt;one&gt;</div>', $html);
        $this->assertStringContainsString('To be checked - Plugin &lt;one&gt;</div>', $html);
        $this->assertStringNotContainsString('<details', $html);
        $this->assertSame('', $this->install->getReportMessages([$report[0]], 'Plugin'));

        $html = $this->install->getReportDetails('Plugin', [$report[1], $warning]);
        $this->assertStringStartsWith('<details class="checklist">', $html);
        $this->assertStringNotContainsString(' message ', $html);
    }

    /**
     * Test checklist: unfolded when something is wrong
     */
    public function testChecklist(): void
    {
        $this->assertStringContainsString(
            '<details class="checklist">',
            $this->install->getChecklist(title: 'Modules', items: '<li>one</li>', passed: 1, total: 1)
        );
        $this->assertStringContainsString(
            '<details class="checklist" open>',
            $this->install->getChecklist(title: 'Modules', items: '<li>one</li>', passed: 0, total: 1)
        );
    }

    /**
     * Test display path
     */
    public function testGetDisplayPath(): void
    {
        $root = realpath(GALETTE_ROOT);
        $base = basename($root) . '/';

        //existing directory, relative and full
        $this->assertSame($base . 'data/photos/', $this->install->getDisplayPath(GALETTE_ROOT . 'data/photos/'));
        $this->assertSame($root . '/data/photos/', $this->install->getDisplayPath(GALETTE_ROOT . 'data/photos/', full: true));

        //non existing directory is resolved from its closest existing parent
        $missing = GALETTE_ROOT . 'webroot/../data/does/not/exist';
        $this->assertSame($base . 'data/does/not/exist/', $this->install->getDisplayPath($missing));
        $this->assertSame($root . '/data/does/not/exist/', $this->install->getDisplayPath($missing, full: true));

        //path outside of Galette is displayed in full, without doubled separator from filesystem root
        $this->assertSame('/', $this->install->getDisplayPath('/'));
        $this->assertSame('/galette-does-not-exist/', $this->install->getDisplayPath('/galette-does-not-exist'));

        //Galette root parent directory is not displayed empty
        $this->assertSame(dirname($root) . '/', $this->install->getDisplayPath(dirname($root)));
    }

    /**
     * Update classes fail when their SQL scripts are missing
     */
    public function testUpdaterMissingSqlScripts(): void
    {
        $updater = new class extends \Galette\Updater\AbstractUpdater {
            protected ?string $db_version = '0.9';

            /**
             * Main constructor
             */
            public function __construct()
            {
                parent::__construct();
                $this->setSqlScripts((string)$this->db_version);
            }

            /**
             * Update instructions
             */
            protected function update(): bool
            {
                return true;
            }
        };

        try {
            $updater->run($this->zdb, $this->install);
            $this->fail('Missing SQL scripts must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('Missing SQL scripts for version 0.9', $e->getMessage());
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to see SQL scripts.');
    }

    /**
     * Test PHP update script report is merged, not nested
     */
    public function testExecuteScriptsUpdaterReport(): void
    {
        $path = sys_get_temp_dir() . '/galette-update-report-' . uniqid();
        mkdir($path . '/scripts', 0o755, recursive: true);
        $script = $path . '/scripts/upgrade-to-9.99.php';
        file_put_contents(
            $script,
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace Galette\Updates;

                class UpgradeTo999 extends \Galette\Updater\AbstractUpdater
                {
                    protected ?string $db_version = GALETTE_DB_VERSION;

                    protected function update(): bool
                    {
                        $this->addReportEntry('First updater entry', self::REPORT_SUCCESS);
                        $this->addReportEntry('Second updater entry', self::REPORT_WARNING);
                        return true;
                    }
                }
                PHP
        );

        try {
            $errors = [];
            $this->install->setMode(\Galette\Core\Install::UPDATE);
            $this->install->setDbType(TYPE_DB, $errors);
            $this->assertSame([], $errors);
            $this->install->setInstalledVersion('9.98');
            $this->assertTrue($this->install->executeScripts($this->zdb, $path));
        } finally {
            unlink($script);
            rmdir($path . '/scripts');
            rmdir($path);
        }

        $this->assertSame(
            [
                [
                    'message' => 'First updater entry',
                    'type' => \Galette\Updater\AbstractUpdater::REPORT_SUCCESS,
                    'res' => true
                ],
                [
                    'message' => 'Second updater entry',
                    'type' => \Galette\Updater\AbstractUpdater::REPORT_WARNING,
                    'res' => true
                ],
                [
                    'message' => '9.99 script has been successfully executed :)',
                    'res' => true
                ]
            ],
            $this->install->getDbInstallReport()
        );
    }

    /**
     * Update stops at the first script that fails, and starts again from this one
     */
    public function testExecuteScriptsStopsOnFailure(): void
    {
        $path = sys_get_temp_dir() . '/galette-update-report-' . uniqid();
        mkdir($path . '/scripts', 0o755, recursive: true);
        foreach (['9.91' => 'true', '9.92' => 'false', '9.93' => 'true'] as $version => $result) {
            file_put_contents(
                $path . '/scripts/upgrade-to-' . $version . '.php',
                sprintf(
                    <<<'PHP'
                        <?php

                        declare(strict_types=1);

                        namespace Galette\Updates;

                        class UpgradeTo%1$s extends \Galette\Updater\AbstractUpdater
                        {
                            protected ?string $db_version = GALETTE_DB_VERSION;

                            protected function update(): bool
                            {
                                return %2$s;
                            }
                        }
                        PHP,
                    str_replace('.', '', $version),
                    $result
                )
            );
        }

        try {
            $errors = [];
            $this->install->setMode(\Galette\Core\Install::UPDATE);
            $this->install->setDbType(TYPE_DB, $errors);
            $this->assertSame([], $errors);
            $this->install->setInstalledVersion('9.90');
            $this->assertFalse($this->install->executeScripts($this->zdb, $path));
            $this->assertSame([true, false], array_column($this->install->getDbInstallReport(), 'res'));
            $this->assertSame(['9.92', '9.93'], array_keys($this->install->getScripts($path)));
        } finally {
            array_map(unlink(...), glob($path . '/scripts/*.php'));
            rmdir($path . '/scripts');
            rmdir($path);
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Unable to run 9.92 update script');
    }

    /**
     * Test PHP update script that does not extend AbstractUpdater is reported as a failure
     */
    public function testExecuteScriptsNotAnUpdater(): void
    {
        $path = sys_get_temp_dir() . '/galette-update-report-' . uniqid();
        mkdir($path . '/scripts', 0o755, recursive: true);
        $script = $path . '/scripts/upgrade-to-9.97.php';
        file_put_contents(
            $script,
            <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace Galette\Updates;

                class UpgradeTo997
                {
                }
                PHP
        );

        try {
            $errors = [];
            $this->install->setMode(\Galette\Core\Install::UPDATE);
            $this->install->setDbType(TYPE_DB, $errors);
            $this->assertSame([], $errors);
            $this->install->setInstalledVersion('9.96');
            $this->assertFalse($this->install->executeScripts($this->zdb, $path));
        } finally {
            unlink($script);
            rmdir($path . '/scripts');
            rmdir($path);
        }

        $this->assertSame(
            [
                [
                    'message' => 'Unable to run 9.97 update script :(',
                    'res' => false,
                    'debug' => 'Update class does not extend AbstractUpdater!',
                ]
            ],
            $this->install->getDbInstallReport()
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Unable to run 9.97 update script | Update class does not extend AbstractUpdater!'
        );
    }

    /**
     * Test database rights check results
     */
    public function testGetGrantsResults(): void
    {
        $insert_error = new \Exception('insert exception');
        $select_error = new \TypeError('select error');

        //operations that have not been checked are left out, as well as unknown ones
        $this->assertSame(
            [
                'create' => true,
                'insert' => $insert_error,
                'select' => $select_error
            ],
            \Galette\Core\Install::getGrantsResults([
                'unknown' => true,
                'select' => $select_error,
                'create' => true,
                'insert' => $insert_error,
                'update' => false,
                'delete' => false,
                'drop' => false
            ])
        );

        $this->assertSame(
            [
                'create' => true,
                'insert' => true,
                'update' => true,
                'select' => true,
                'delete' => true,
                'drop' => true,
                'alter' => true
            ],
            \Galette\Core\Install::getGrantsResults([
                'alter' => true,
                'drop' => true,
                'delete' => true,
                'select' => true,
                'update' => true,
                'insert' => true,
                'create' => true
            ])
        );
    }
}
