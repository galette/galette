<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use RuntimeException;
use Safe\Exceptions\DirException;
use Safe\Exceptions\FilesystemException;
use Throwable;
use Analog\Analog;
use Galette\Core\Db\Migrations\CoreMigrations;
use Galette\Core\Db\Schema\SchemaInstaller;
use Galette\Updater\AbstractUpdater;
use Galette\Util\Password;
use Laminas\Db\Adapter\Adapter;

use function Safe\define;
use function Safe\fclose;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fwrite;
use function Safe\opendir;
use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\preg_split;
use function Safe\realpath;
use function Safe\rename;
use function Safe\unlink;

/**
 * Galette installation
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Install
{
    public const int STEP_CHECK = 0;
    public const int STEP_TYPE = 1;
    public const int STEP_DB = 2;
    public const int STEP_DB_CHECKS = 3;
    public const int STEP_VERSION = 4; //only for update
    public const int STEP_DB_UPGRADE = 5;
    public const int STEP_DB_INSTALL = 6;
    public const int STEP_ADMIN = 7;
    public const int STEP_TELEMETRY = 8;
    public const int STEP_GALETTE_INIT = 9;
    public const int STEP_END = 10;

    /** Minimal length of the code stored in the enable file */
    public const int ENABLE_CODE_MIN_LENGTH = 8;

    public const string INSTALL = 'i';
    public const string UPDATE = 'u';

    /** Oldest version that can be updated, the first one to store its version in the database */
    public const string OLDEST_VERSION = '0.70';

    //db version/galette version mapper
    /** @var array<string, string> */
    private array $versions_mapper = [
        '0.700' => '0.70',
        '0.701' => '0.71',
        '0.702' => '0.74',
        '0.703' => '0.75',
        '0.704' => '0.76',
        //all scripts have been run, not all migrations
        CoreMigrations::STARTED_VERSION => '1.300'
    ];

    protected int $step;
    private ?string $mode;
    private ?string $installed_version = null;
    /** Database version once scripts and migrations have been run, even if they failed */
    private ?string $reached_version = null;

    private string $db_type;
    private string $db_host;
    private string $db_port;
    private string $db_name;
    private string $db_user;
    private ?string $db_pass = null;
    private ?string $db_prefix = null;

    private ?string $theme = null;

    /** @var list<array{message: ?string, res: bool, debug?: string, query?: string, error?: string, type?: int}> */
    private array $report = [];

    private string $admin_login;
    private string $admin_pass;

    private bool $error;

    /** Directory holding the scripts directory, set when scripts are executed */
    private ?string $scripts_root = null;

    /**
     * Main constructor
     */
    public function __construct()
    {
        $this->step = self::STEP_CHECK;
        $this->mode = null;
        $this->db_prefix = null;
    }

    /**
     * Return current step details
     *
     * @param string $detail Requested detail
     */
    public function getStepDetail(string $detail): string
    {
        $step_title = '';
        $step_documentation = '';
        switch ($this->step) {
            case self::STEP_CHECK:
                //TRANS: installation step title, where the system requirements are verified
                $step_title = $this->isUpgrade() ? _T("Before updating") : _Tx("installation step", "Checks");
                $step_documentation = $this->isUpgrade() ? 'installation/update.html' : 'installation/galette.html';
                break;
            case self::STEP_TYPE:
                $step_title = _T("Installation mode");
                $step_documentation = 'installation/galette.html#installation-type';
                break;
            case self::STEP_DB:
                $step_title = _T("Database");
                $step_documentation = 'installation/galette.html#database';
                break;
            case self::STEP_DB_CHECKS:
                $step_title = _T("Database access and permissions");
                $step_documentation = 'installation/galette.html#id1';
                break;
            case self::STEP_VERSION:
                $step_title = _T("Previous version selection");
                $step_documentation = 'installation/update.html#previous-version-selection';
                break;
            case self::STEP_DB_UPGRADE:
                $step_title = _T("Update result");
                $step_documentation = 'installation/update.html';
                break;
            case self::STEP_DB_INSTALL:
                $step_title = _T("Tables Creation");
                $step_documentation = 'installation/galette.html#create-tables';
                break;
            case self::STEP_ADMIN:
                $step_title = _T("Admin parameters");
                $step_documentation = 'installation/galette.html#admin-parameters';
                break;
            case self::STEP_TELEMETRY:
                $step_title = _T("Telemetry");
                $step_documentation = 'installation/galette.html#telemetry';
                break;
            case self::STEP_GALETTE_INIT:
                $step_title = _T("Galette initialization");
                $step_documentation = 'installation/galette.html#initialize';
                break;
            case self::STEP_END:
                $step_title = $this->isUpgrade() ? _T("Update result") : _T("End!");
                $step_documentation = $this->isUpgrade() ? 'installation/update.html' : 'installation/galette.html#installation-end';
                break;
        }

        $step_detail = '';
        if ($detail == 'title') {
            $step_detail = $step_title;
        }
        if ($detail == 'documentation') {
            $step_detail = $step_documentation;
        }
        return $step_detail;
    }

    /**
     * HTML validation image
     *
     * @param bool $arg Argument
     *
     * @return string html string
     */
    public function getValidationImage(bool $arg): string
    {
        $img_name = ($arg === true) ? 'green check' : 'red times';
        $alt = ($arg === true) ? _T("Ok") : _T("Ko");
        return '<i class="ui ' . $img_name . ' icon" aria-hidden="true"></i><span class="visually-hidden">' . $alt . '</span>';
    }

    /**
     * HTML warning image
     *
     * @return string html string
     */
    private function getWarningImage(): string
    {
        return '<i class="ui orange exclamation triangle icon" aria-hidden="true"></i><span class="visually-hidden">' . _T("Warning") . '</span>';
    }

    /**
     * HTML list of checks or operations, that can be folded
     *
     * @param string $title  List title
     * @param string $items  HTML items, see getReportItems()
     * @param int    $passed Count of succeeded items
     * @param int    $total  Count of items
     * @param ?bool  $open   Whether list is unfolded; null to unfold it if something failed
     *
     * @return string html string
     */
    public function getChecklist(string $title, string $items, int $passed, int $total, ?bool $open = null): string
    {
        $success = $passed === $total;
        return '<details class="checklist"' . ($open ?? !$success ? ' open' : '') . '>
            <summary>
                ' . $this->getValidationImage($success) . '
                <span>' . $title . ' <span class="count">' . $passed . '/' . $total . '</span></span>
                <i class="angle down icon" aria-hidden="true"></i>
            </summary>
            <ul class="leaders">' . $items . '</ul>
        </details>';
    }

    /**
     * HTML items of a report
     *
     * @param array<array{message: ?string, res: bool, type?: int, debug?: string}> $report Report entries
     *
     * @return string html string
     */
    public function getReportItems(array $report): string
    {
        $items = '';
        foreach ($report as $entry) {
            $items .= '<li><span>' . htmlspecialchars((string)$entry['message']) . '</span>'
                . '<span>' . ($this->isWarning($entry) ? $this->getWarningImage() : $this->getValidationImage($entry['res'])) . '</span></li>';
        }
        return $items;
    }

    /**
     * Does a report entry tell something the administrator has to check?
     *
     * @param array{message: ?string, res: bool, type?: int, debug?: string} $entry Report entry
     */
    private function isWarning(array $entry): bool
    {
        return $entry['res'] && ($entry['type'] ?? null) === AbstractUpdater::REPORT_WARNING;
    }

    /**
     * HTML messages of a report: what failed and why, and what has to be checked
     *
     * @param array<array{message: ?string, res: bool, type?: int, debug?: string}> $report Report entries
     * @param ?string                                                               $about  What the report is about, to tell several reports from each other
     *
     * @return string html string
     */
    public function getReportMessages(array $report, ?string $about = null): string
    {
        $about = $about === null ? '' : ' - ' . htmlspecialchars($about);

        $html = '';
        $failed = $this->getFailedEntries($report);
        if (count($failed) > 0) {
            $html .= '<div class="ui red message failures"><div class="header">' . _T("Failed operations") . $about . '</div><ul tabindex="0">';
            foreach ($failed as $entry) {
                $html .= '<li><code>' . htmlspecialchars((string)$entry['message']) . '</code>'
                    . (isset($entry['debug']) ? '<br/>' . htmlspecialchars($entry['debug']) : '') . '</li>';
            }
            $html .= '</ul></div>';
        }

        $warnings = array_filter($report, $this->isWarning(...));
        if (count($warnings) > 0) {
            $html .= '<div class="ui orange message warnings"><div class="header">' . _T("To be checked") . $about . '</div><ul tabindex="0">';
            foreach ($warnings as $entry) {
                $html .= '<li>' . htmlspecialchars((string)$entry['message']) . '</li>';
            }
            $html .= '</ul></div>';
        }

        return $html;
    }

    /**
     * HTML checklist of a report, folded
     *
     * @param string                                                                $title  List title
     * @param array<array{message: ?string, res: bool, type?: int, debug?: string}> $report Report entries
     *
     * @return string html string
     */
    public function getReportDetails(string $title, array $report): string
    {
        return $this->getChecklist(
            title: $title,
            items: $this->getReportItems($report),
            passed: count($report) - count($this->getFailedEntries($report)),
            total: count($report),
            open: false
        );
    }

    /**
     * HTML checklist of a report, preceded by its messages
     *
     * @param string                                                                $title  List title
     * @param array<array{message: ?string, res: bool, type?: int, debug?: string}> $report Report entries
     *
     * @return string html string
     */
    public function getReportChecklist(string $title, array $report): string
    {
        return $this->getReportMessages($report) . $this->getReportDetails($title, $report);
    }

    /**
     * Get entries of a report that failed
     *
     * @param array<array{message: ?string, res: bool, type?: int, debug?: string}> $report Report entries
     *
     * @return array<array{message: ?string, res: bool, type?: int, debug?: string}>
     */
    private function getFailedEntries(array $report): array
    {
        return array_filter($report, static fn(array $entry): bool => !$entry['res']);
    }

    /**
     * Get a path to display, resolved even if it does not exist yet
     *
     * @param string $path Path
     * @param bool   $full Whether to display full path, or relative to Galette root parent directory
     */
    public function getDisplayPath(string $path, bool $full = false): string
    {
        $realpath = function (string $path): ?string {
            try {
                return realpath($path);
            } catch (FilesystemException) {
                // no log: a missing directory is expected, the closest parent is resolved instead
                return null;
            }
        };

        //keep filesystem root, that would be trimmed to an empty string
        $current = rtrim($path, '/\\');
        if ($current === '' && $path !== '') {
            $current = DIRECTORY_SEPARATOR;
        }
        $suffix = '';
        $resolved = $realpath($current);
        //resolve the closest existing parent
        while ($resolved === null && $current !== dirname($current)) {
            $suffix = DIRECTORY_SEPARATOR . basename($current) . $suffix;
            $current = dirname($current);
            $resolved = $realpath($current);
        }

        if ($resolved === null) {
            return $path;
        }
        $resolved = rtrim($resolved, DIRECTORY_SEPARATOR) . $suffix . DIRECTORY_SEPARATOR;

        $root = $realpath(GALETTE_ROOT);
        if ($full || $root === null) {
            return $resolved;
        }

        $base = dirname($root) . DIRECTORY_SEPARATOR;
        if ($resolved !== $base && str_starts_with($resolved, $base)) {
            return substr($resolved, strlen($base));
        }
        return $resolved;
    }

    /**
     * Get current mode
     */
    public function getMode(): ?string
    {
        return $this->mode;
    }

    /**
     * Are we installing?
     */
    public function isInstall(): bool
    {
        return $this->mode === self::INSTALL;
    }

    /**
     * Are we upgrading?
     */
    public function isUpgrade(): bool
    {
        return $this->mode === self::UPDATE;
    }

    /**
     * Set installation mode
     *
     * @param string $mode Requested mode
     */
    public function setMode(string $mode): self
    {
        if ($mode === self::INSTALL || $mode === self::UPDATE) {
            $this->mode = $mode;
        } else {
            throw new \UnexpectedValueException('Unknown mode "' . $mode . '"');
        }

        return $this;
    }

    /**
     * Go back to previous step
     */
    public function atPreviousStep(): void
    {
        if ($this->step <= self::STEP_CHECK) {
            return;
        }

        if (
            $this->step - 1 !== self::STEP_DB_INSTALL
            && $this->step !== self::STEP_END
        ) {
            if ($this->step === self::STEP_DB_INSTALL) {
                $this->step = self::STEP_DB_CHECKS;
            } else {
                if ($this->step === self::STEP_DB_UPGRADE) {
                    $this->setInstalledVersion(version: null);
                }
                $this->step -= 1;
            }
        } else {
            if ($this->step === self::STEP_END) {
                $msg = 'Ok man, install is finished already!';
            } else {
                $msg = 'It is forbidden to rerun database install!';
            }
            Analog::log($msg, Analog::WARNING);
        }
    }

    /**
     * Set step to checks
     */
    public function atCheckStep(): void
    {
        $this->step = self::STEP_CHECK;
    }

    /**
     * Are we at check step?
     */
    public function isCheckStep(): bool
    {
        return $this->step === self::STEP_CHECK;
    }

    /**
     * Set step to type of installation
     */
    public function atTypeStep(): void
    {
        $this->step = self::STEP_TYPE;
    }

    /**
     * Are we at type step?
     */
    public function isTypeStep(): bool
    {
        return $this->step === self::STEP_TYPE;
    }

    /**
     * Set step to database information
     */
    public function atDbStep(): void
    {
        $this->step = self::STEP_DB;
    }

    /**
     * Are we at database step?
     */
    public function isDbStep(): bool
    {
        return $this->step === self::STEP_DB;
    }

    /**
     * Is DB step passed?
     */
    public function postCheckDb(): bool
    {
        return $this->step >= self::STEP_DB_CHECKS;
    }

    /**
     * Set database type
     *
     * @param string             $type Database type
     * @param array<int, string> $errs Errors array
     */
    public function setDbType(string $type, array &$errs): self
    {
        switch ($type) {
            case Db::MYSQL:
            case Db::PGSQL:
                $this->db_type = $type;
                break;
            default:
                $errs[] = _T("Database type unknown");
        }
        return $this;
    }

    /**
     * Get database type
     */
    public function getDbType(): ?string
    {
        return $this->db_type ?? null;
    }

    /**
     * Set connection information
     *
     * @param string  $host Database host
     * @param string  $port Database port
     * @param string  $name Database name
     * @param string  $user Database username
     * @param ?string $pass Database user's password
     */
    public function setDsn(string $host, string $port, string $name, string $user, ?string $pass): self
    {
        $this->db_host = $host;
        $this->db_port = $port;
        $this->db_name = $name;
        $this->db_user = $user;
        $this->db_pass = $pass;
        return $this;
    }

    /**
     * Set tables prefix
     *
     * @param string $prefix Prefix
     */
    public function setTablesPrefix(string $prefix): self
    {
        $this->db_prefix = $prefix;
        return $this;
    }

    /**
     * Retrieve database host
     */
    public function getDbHost(): ?string
    {
        return $this->db_host ?? null;
    }

    /**
     * Retrieve database port
     */
    public function getDbPort(): ?string
    {
        return $this->db_port ?? null;
    }

    /**
     * Retrieve database name
     */
    public function getDbName(): ?string
    {
        return $this->db_name ?? null;
    }

    /**
     * Retrieve database user
     */
    public function getDbUser(): ?string
    {
        return $this->db_user ?? null;
    }

    /**
     * Retrieve database password
     */
    public function getDbPass(): string
    {
        //an empty password is valid
        return $this->db_pass ?? '';
    }

    /**
     * Retrieve tables prefix
     */
    public function getTablesPrefix(): ?string
    {
        return $this->db_prefix;
    }

    /**
     * Set step to database checks
     */
    public function atDbCheckStep(): void
    {
        $this->step = self::STEP_DB_CHECKS;
    }

    /**
     * Are we at database check step?
     */
    public function isDbCheckStep(): bool
    {
        return $this->step === self::STEP_DB_CHECKS;
    }

    /**
     * Test database connection
     *
     * @throws Throwable
     */
    public function testDbConnexion(): bool
    {
        return Db::testConnectivity(
            type: $this->db_type,
            user: $this->db_user,
            pass: $this->db_pass,
            host: $this->db_host,
            port: $this->db_port,
            db: $this->db_name
        );
    }

    /**
     * Check database engine is supported, and permissions are sufficient for current mode
     *
     * @param Db $zdb Database instance
     *
     * @return array{supported: bool, ok: bool, checks: list<array{message: string, res: bool, debug?: string}>}
     */
    public function checkDbPermissions(Db $zdb): array
    {
        if (!$zdb->isEngineSUpported()) {
            return [
                'supported' => false,
                'ok' => false,
                'checks' => []
            ];
        }

        /** When tables already exists and DROP not allowed at this time
         * the showed error is about CREATE, whenever CREATE is allowed */
        //We delete the table if exists, no error at this time
        $zdb->dropTestTable();

        $results = $zdb->grantCheck($this->getMode() ?? self::INSTALL);

        $messages = [
            'create' => [_T("CREATE operation allowed"), _T("CREATE operation not allowed")],
            'insert' => [_T("INSERT operation allowed"), _T("INSERT operation not allowed")],
            'update' => [_T("UPDATE operation allowed"), _T("UPDATE operation not allowed")],
            'select' => [_T("SELECT operation allowed"), _T("SELECT operation not allowed")],
            'delete' => [_T("DELETE operation allowed"), _T("DELETE operation not allowed")],
            'drop' => [_T("DROP operation allowed"), _T("DROP operation not allowed")],
            'alter' => [_T("ALTER operation allowed"), _T("ALTER operation not allowed")]
        ];

        $ok = true;
        $checks = [];
        foreach (self::getGrantsResults($results) as $operation => $grant) {
            if ($grant instanceof Throwable) {
                $checks[] = [
                    'message' => $messages[$operation][1],
                    'debug' => $grant->getMessage(),
                    'res' => false
                ];
                $ok = false;
            } else {
                $checks[] = [
                    'message' => $messages[$operation][0],
                    'res' => true
                ];
            }
        }

        return [
            'supported' => true,
            'ok' => $ok,
            'checks' => $checks
        ];
    }

    /**
     * Set step to version selection
     */
    public function atVersionSelection(): void
    {
        $this->step = self::STEP_VERSION;
    }

    /**
     * Are we at version selection step?
     */
    public function isVersionSelectionStep(): bool
    {
        return $this->step === self::STEP_VERSION;
    }

    /**
     * Set step to database installation
     */
    public function atDbInstallStep(): void
    {
        $this->step = self::STEP_DB_INSTALL;
    }

    /**
     * Are we at db installation step?
     */
    public function isDbinstallStep(): bool
    {
        return $this->step === self::STEP_DB_INSTALL;
    }

    /**
     * Set step to database upgrade
     */
    public function atDbUpgradeStep(): void
    {
        $this->step = self::STEP_DB_UPGRADE;
    }

    /**
     * Are we at db upgrade step?
     */
    public function isDbUpgradeStep(): bool
    {
        return $this->step === self::STEP_DB_UPGRADE;
    }


    /**
     * Install/Update SQL scripts
     *
     * @param ?string $path Path to scripts (defaults to core scripts)
     *
     * @return array<string, string>
     */
    public function getScripts(?string $path = null): array
    {
        if ($path === null && !$this->isUpgrade()) {
            //tables of a new instance are described in PHP
            return [];
        }
        $path ??= GALETTE_ROOT . '/install';
        $update_scripts = [];

        if ($this->isUpgrade()) {
            $update_scripts = self::getUpdateScripts(
                $path,
                $this->db_type,
                $this->installed_version
            );
        } else {
            $update_scripts['current'] = $this->db_type . '.sql';
        }

        return $update_scripts;
    }

    /**
     * List updates scripts from given path
     *
     * @param string  $path    Scripts path
     * @param string  $db_type Database type
     * @param ?string $version Previous version, defaults to null
     *
     * @return array<string, string>  If a previous version is provided, update scripts
     *                file path from this one to the latest will be returned.
     *                If no previous version is provided, that will return all
     *                updates versions known.
     */
    public static function getUpdateScripts(
        string $path,
        string $db_type = 'mysql',
        ?string $version = null
    ): array {
        $php_update_scripts = [];
        $sql_update_scripts = [];
        $update_scripts = [];
        try {
            $dh = opendir($path . '/scripts');
            while (($file = readdir($dh)) !== false) {
                if (preg_match("/upgrade-to-(.*).php/", $file, $ver)) {
                    if ($version === null) {
                        $php_update_scripts[$ver[1]] = $ver[1];
                    } elseif ($version < $ver[1]) {
                        $php_update_scripts[$ver[1]] = $file;
                    }
                }
                if (
                    preg_match(
                        "/upgrade-to-(.*)-" . $db_type . ".sql/",
                        $file,
                        $ver
                    )
                ) {
                    if ($version === null) {
                        $sql_update_scripts[$ver[1]] = $ver[1];
                    } elseif ($version < $ver[1]) {
                        $sql_update_scripts[$ver[1]] = $file;
                    }
                }
            }
            $update_scripts = array_merge($sql_update_scripts, $php_update_scripts);
            closedir($dh);
            ksort($update_scripts);
        } catch (DirException) {
            // no log: no scripts directory, nothing to update
        }
        return $update_scripts;
    }

    /**
     * Execute SQL scripts
     *
     * @param Db      $zdb   Database instance
     * @param ?string $spath Path to scripts
     */
    public function executeScripts(Db $zdb, ?string $spath = null): bool
    {
        if ($spath !== null) {
            return $this->doExecuteScripts($zdb, $spath);
        }
        if (!$this->isUpgrade()) {
            return $this->createDatabase($zdb);
        }

        $current = $this->getCurrentVersion($zdb);
        if ($this->reached_version !== null && $current !== false && $current !== $this->reached_version) {
            //a backup has been restored since the last try
            $this->installed_version = $current;
        }
        $done = $this->doExecuteScripts($zdb, $spath);
        $this->reached_version = $this->getCurrentVersion($zdb) ?: null;
        return $done;
    }

    /**
     * Execute SQL scripts, from the installed version
     *
     * @param Db      $zdb   Database instance
     * @param ?string $spath Path to scripts
     */
    private function doExecuteScripts(Db $zdb, ?string $spath): bool
    {
        $fatal_error = false;
        $update_scripts = $this->getScripts($spath);
        $this->report = [];
        $this->scripts_root = $spath ?? GALETTE_ROOT . '/install';
        $scripts_path = $this->scripts_root . '/scripts/';

        $refusal = $spath === null ? $this->getRefusal($zdb) : null;
        if ($refusal !== null) {
            Analog::log('Database is not updated: ' . $refusal, Analog::ERROR);
            $this->report[] = [
                'message' => $refusal,
                'res'     => false
            ];
            return false;
        }

        foreach ($update_scripts as $key => $val) {
            if (str_ends_with($val, '.sql')) {
                //just a SQL script, run it
                $done = $this->runSqlScript($zdb, $scripts_path . $val);
            } else {
                //we got an update class
                $done = $this->runUpdateScript($zdb, $scripts_path . $val, $key);
            }
            if (!$done) {
                //next scripts rely on this one, and would hide it has to be run again
                $fatal_error = true;
                break;
            }
            if ($this->isUpgrade()) {
                //trying again starts from the script that failed
                $this->installed_version = (string)$key;
            }

            Analog::log(
                str_replace('%s', $key, 'Upgrade to %s complete'),
                Analog::INFO
            );
        }

        if ($spath === null && !$fatal_error) {
            return $this->runMigrations($zdb);
        }
        return !$fatal_error;
    }

    /**
     * Get why the database cannot be updated, if so
     *
     * @param Db $zdb Database instance
     */
    public function getRefusal(Db $zdb): ?string
    {
        try {
            $version = $zdb->getDbVersion(check_table: true);
        } catch (\LogicException) {
            // no log: already logged by Db::getDbVersion()
            return null;
        }
        if ((float)$version < (float)self::OLDEST_VERSION) {
            return sprintf(
                //TRANS: %1$s is the oldest version that can be updated, %2$s the prefix of tables names
                _T('No version of Galette has been found in the database. If it comes from a version older than %1$s, install the latest Galette 1.3 first, update the database with it, then install this version and start the update again. Otherwise, make sure the name of the database and the tables prefix ("%2$s") are the right ones.'),
                self::OLDEST_VERSION,
                PREFIX_DB
            );
        }
        $migrations = new CoreMigrations($zdb);
        if ($migrations->isRestored($version)) {
            return sprintf(
                //TRANS: %1$s is the prefix of tables names
                _T('A backup has been restored over a more recent database, some tables of which are still there. Remove all tables whose name starts with "%1$s", restore the backup, then start the update again.'),
                PREFIX_DB
            );
        }
        if ((float)$version > (float)GALETTE_DB_VERSION || $migrations->getUnknown() !== []) {
            return _T('The database comes from a newer version of Galette: install this version, or restore a backup.');
        }
        return null;
    }

    /**
     * Create the database of a new instance, that has all migrations
     *
     * @param Db $zdb Database instance
     */
    private function createDatabase(Db $zdb): bool
    {
        $installer = new SchemaInstaller(
            $zdb,
            $this->db_prefix ?? throw new \LogicException('Tables prefix has not been set')
        );
        $done = $installer->run();
        $this->report = $installer->getReport();
        if (!$done) {
            return false;
        }

        try {
            (new CoreMigrations($zdb))->markAsNew();
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to record migrations', Analog::ERROR);
            $this->report[] = [
                'message' => _T('Database has not been installed!'),
                'res'     => false,
                'debug'   => $e->getMessage()
            ];
            return false;
        }
    }

    /**
     * Run migrations of Galette
     *
     * @param Db $zdb Database instance
     */
    private function runMigrations(Db $zdb): bool
    {
        $migrations = new CoreMigrations($zdb);
        try {
            if (!$zdb->isPostgres()) {
                //scripts from old versions change it
                $zdb->dbal->executeStatement('SET NAMES utf8mb4');
            }
            $migrations->prepare($zdb->getDbVersion());
            $migrator = $migrations->getMigrator();
            $done = $migrator->run();
            $this->report = array_merge($this->report, $migrator->getReport());
            if ($done) {
                $this->updateDbVersion($zdb, GALETTE_DB_VERSION);
            }
            return $done;
        } catch (Throwable $e) {
            //failures of migrations themselves are already reported
            Logs::exception($e, 'Unable to run migrations', Analog::ERROR);
            $this->report[] = [
                'message' => _T('Database has not been upgraded!'),
                'res'     => false,
                'debug'   => $e->getMessage()
            ];
            return false;
        }
    }

    /**
     * Run a SQL script
     *
     * @param Db     $zdb         Database instance
     * @param string $script_path Path to SQL script
     */
    private function runSqlScript(Db $zdb, string $script_path): bool
    {
        try {
            $sql_query = file_get_contents($script_path) . "\n";
        } catch (FilesystemException $e) {
            throw new RuntimeException(
                'Unable to read SQL script from ' . $script_path,
                0,
                $e
            );
        }

        return $this->executeSql($zdb, $sql_query);
    }

    /**
     * Run an update class script
     *
     * @param Db     $zdb         Database instance
     * @param string $script_path Path to update class script
     * @param string $key         Update script version
     */
    private function runUpdateScript(Db $zdb, string $script_path, string $key): bool
    {
        $done = true;
        include_once $script_path;
        $className = $this->getUpdaterClass($key);
        $updater = null;
        $ret = [
            'message'   => null,
            'res'       => false
        ];
        try {
            $updater = new $className();
            if ($updater instanceof AbstractUpdater) {
                $updater->run($zdb, $this);
                $this->report = array_merge($this->report, $updater->getReport());
            } else {
                throw new RuntimeException('Update class does not extend AbstractUpdater!');
            }

            $ret['message'] = sprintf(
                //TRANS: parameter is the update script version
                _T('%1$s script has been successfully executed :)'),
                $key
            );
            $ret['res'] = true;
            $this->report[] = $ret;
        } catch (RuntimeException $e) {
            Logs::exception($e, 'Unable to run ' . $key . ' update script', Analog::ERROR);
            if ($updater instanceof AbstractUpdater) {
                //what the script reported before it failed tells why
                $this->report = array_merge($this->report, $updater->getReport());
            }
            $ret['debug'] = $e->getMessage();
            $ret['message'] = sprintf(
                //TRANS: parameter is the update script version
                _T('Unable to run %1$s update script :('),
                $key
            );
            $done = false;
            $this->report[] = $ret;
        }

        return $done;
    }

    /**
     * Get the class name of the update script for a version
     *
     * @param string $version Update script version
     */
    protected function getUpdaterClass(string $version): string
    {
        return '\\Galette\\Updates\\UpgradeTo' . str_replace('.', '', $version);
    }

    /**
     * Get the directory of the SQL scripts update classes run
     */
    public function getSqlScriptsPath(): string
    {
        return ($this->scripts_root ?? GALETTE_ROOT . '/install') . '/scripts/sql';
    }

    /**
     * Store the database version an update script brought
     *
     * @param Db     $zdb     Database instance
     * @param string $version Database version
     */
    public function updateDbVersion(Db $zdb, string $version): void
    {
        $update = $zdb->update('database');
        $update->set(
            ['version' => $version]
        );
        $zdb->execute($update);
    }

    /**
     * Executes SQL queries
     *
     * @param Db     $zdb       Database instance
     * @param string $sql_query SQL instructions
     */
    public function executeSql(Db $zdb, string $sql_query): bool
    {
        $queries_results = [];
        $fatal_error = false;

        // begin: copyright (2002) the phpbb group (support@phpbb.com)
        // load in the SQL parser
        include_once GALETTE_ROOT . 'includes/sql_parse.php';

        $sql_query = str_replace(
            'galette_',
            $this->db_prefix ?? throw new \LogicException('Tables prefix has not been set'),
            $sql_query
        );
        $sql_query = remove_remarks($sql_query);

        $sql_query = split_sql_file($sql_query, ';');

        $zdb->beginTransaction();

        $sql_size = count($sql_query);
        for ($i = 0; $i < $sql_size; $i++) {
            $query = trim((string)$sql_query[$i]);
            if ($query == '' || $query[0] == '-') {
                continue;
            }

            $ret = $this->executeQuery($zdb, $query);
            $queries_results[] = $ret;
            if ($ret['res'] === false) {
                $fatal_error = true;
                break;
            }
        }

        if ($zdb->inTransaction()) {
            if ($fatal_error) {
                $zdb->rollback();
            } else {
                $zdb->commit();
            }
        }

        $this->report = array_merge($this->report, $queries_results);
        return !$fatal_error;
    }

    /**
     * Execute a single SQL query
     *
     * @param Db     $zdb   Database instance
     * @param string $query Query to execute
     *
     * @return array{message: string, res: bool, debug?: string, query?: string} Query result;
     *         errors on DROP or RENAME are tolerated
     */
    private function executeQuery(Db $zdb, string $query): array
    {
        //some output information
        $ret = [
            'message'   => $query,
            'res'       => false
        ];

        //errors on DROP or RENAME are not fatal
        $tolerated = in_array(
            strtolower(preg_split('/\s+/', $query, 2)[0]),
            ['drop', 'rename'],
            strict: true
        );
        //PostgreSQL aborts the transaction on error, unless it is rolled back to a savepoint
        $savepoint = $tolerated && $zdb->isPostgres() && $zdb->inTransaction();

        try {
            if ($savepoint) {
                $zdb->db->query('SAVEPOINT galette_sql_query', Adapter::QUERY_MODE_EXECUTE);
            }
            $this->runQuery($zdb, $query);
            if ($savepoint) {
                $zdb->db->query('RELEASE SAVEPOINT galette_sql_query', Adapter::QUERY_MODE_EXECUTE);
            }
            $ret['res'] = true;
        } catch (Throwable $e) {
            $log_lvl = Analog::WARNING;
            if ($tolerated) {
                $this->recoverToleratedError($zdb, $savepoint);
                $ret['res'] = true;
            } else {
                $log_lvl = Analog::ERROR;
                $ret['debug'] = $e->getMessage();
                $ret['query'] = $query;
                $ret['res'] = false;
            }
            Logs::exception($e, 'Error executing query: ' . $query, $log_lvl);
        }

        return $ret;
    }

    /**
     * Run a query, within current transaction unless MySQL would implicitly commit it
     *
     * @param Db     $zdb   Database instance
     * @param string $query Query to execute
     */
    private function runQuery(Db $zdb, string $query): void
    {
        if ($zdb->willMysqlImplicitCommit($query)) {
            //commit will be done, whether I like it or not...
            $zdb->commit();
            $zdb->db->query($query, Adapter::QUERY_MODE_EXECUTE);
            //restart a new transaction :/
            $zdb->beginTransaction();
        } else {
            $zdb->db->query($query, Adapter::QUERY_MODE_EXECUTE);
        }
    }

    /**
     * Get the transaction back to a usable state after a tolerated error
     *
     * @param Db   $zdb       Database instance
     * @param bool $savepoint Was a savepoint set before the query?
     */
    private function recoverToleratedError(Db $zdb, bool $savepoint): void
    {
        if ($savepoint) {
            $zdb->db->query('ROLLBACK TO SAVEPOINT galette_sql_query', Adapter::QUERY_MODE_EXECUTE);
        } elseif (!$zdb->inTransaction()) {
            //failed before the transaction has been restarted
            $zdb->beginTransaction();
        }
    }

    /**
     * Retrieve database installation report
     *
     * @return list<array{message: ?string, res: bool, debug?: string, query?: string, error?: string, type?: int}>
     */
    public function getDbInstallReport(): array
    {
        return $this->report;
    }

    /**
     * Reinitialize report array
     */
    public function reinitReport(): void
    {
        $this->report = [];
    }

    /**
     * Set step to super admin information
     */
    public function atAdminStep(): void
    {
        $this->step = self::STEP_ADMIN;
    }

    /**
     * Are we at super admin information step?
     */
    public function isAdminStep(): bool
    {
        return $this->step === self::STEP_ADMIN;
    }

    /**
     * Password checker for super administrator
     *
     * Applies the default rules of all passwords; preferences do not exist yet at installation.
     *
     * @param Db     $zdb   Database instance
     * @param string $login Super administrator login, that cannot be used as password
     */
    public function getAdminPasswordChecker(Db $zdb, string $login): Password
    {
        $preferences = new Preferences($zdb, load: false);
        $schema = PreferencesSchema::getCore();
        $preferences->pref_password_length = (int)$schema['pref_password_length']['default'];
        $preferences->pref_password_blacklist = (bool)$schema['pref_password_blacklist']['default'];
        $preferences->pref_password_strength = (int)$schema['pref_password_strength']['default'];

        $checker = new Password($preferences);
        $checker->addPersonalInformation([$login]);
        return $checker;
    }

    /**
     * Results of the database rights check, in display order
     *
     * Operations that have not been checked are left out.
     *
     * @param array<string, mixed> $results Results of Db::grantCheck()
     *
     * @return array<string, true|Throwable> Result by operation: true when allowed, the error otherwise
     */
    public static function getGrantsResults(array $results): array
    {
        $grants = [];
        foreach (['create', 'insert', 'update', 'select', 'delete', 'drop', 'alter'] as $operation) {
            $result = $results[$operation] ?? false;
            if ($result instanceof Throwable || $result === true) {
                $grants[$operation] = $result;
            }
        }
        return $grants;
    }

    /**
     * Set super administrator information
     *
     * @param string $login Login
     * @param string $pass  Password
     */
    public function setAdminInfos(string $login, string $pass): self
    {
        $this->admin_login = $login;
        $this->admin_pass = Password::hash($pass);
        return $this;
    }

    /**
     * Retrieve super admin login
     */
    public function getAdminLogin(): string
    {
        return $this->admin_login;
    }

    /**
     * Retrieve super admin password
     */
    public function getAdminPass(): string
    {
        return $this->admin_pass;
    }

    /**
     * Set theme of the new instance
     *
     * @param string $theme Theme name
     *
     * @throws \InvalidArgumentException if the theme is not available
     */
    public function setTheme(string $theme): self
    {
        if (!Themes::exists($theme)) {
            throw new \InvalidArgumentException(
                PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_THEME, $theme)
            );
        }
        $this->theme = $theme;
        return $this;
    }

    /**
     * Get chosen theme, null for the default one
     */
    public function getTheme(): ?string
    {
        return $this->theme;
    }

    /**
     * Set step to telemetry
     */
    public function atTelemetryStep(): void
    {
        $this->step = self::STEP_TELEMETRY;
    }

    /**
     * Are we at telemetry step?
     */
    public function isTelemetryStep(): bool
    {
        return $this->step === self::STEP_TELEMETRY;
    }

    /**
     * Set step to Galette initialization
     */
    public function atGaletteInitStep(): void
    {
        $this->step = self::STEP_GALETTE_INIT;
    }

    /**
     * Are we at Galette initialization step?
     */
    public function isGaletteInitStep(): bool
    {
        return $this->step === self::STEP_GALETTE_INIT;
    }

    /**
     * Get default port of current database type
     */
    private function getDefaultDbPort(): string
    {
        return (string)($this->getDbType() === Db::PGSQL ? Db::PGSQL_DEFAULT_PORT : Db::MYSQL_DEFAULT_PORT);
    }

    /**
     * Load existing config
     *
     * @param array<string, string> $post_data      Data posted
     * @param array<int, string>    $error_detected Errors array
     */
    public function loadExistingConfig(array $post_data, array &$error_detected): void
    {
        if (file_exists(GALETTE_CONFIG_PATH . 'config.inc.php')) {
            $existing = $this->loadExistingConfigFile($post_data);

            if ($existing['db_type'] !== null) {
                $this->setDbType($existing['db_type'], $error_detected);
            }

            if (
                $existing['db_host'] !== null
                && $existing['db_user'] !== null
                && $existing['db_name'] !== null
            ) {
                $this->setDsn(
                    host: $existing['db_host'],
                    //configuration files written before Galette 0.7 have no port
                    port: $existing['db_port'] ?? $this->getDefaultDbPort(),
                    name: $existing['db_name'],
                    user: $existing['db_user'],
                    pass: null
                );
            }

            if ($existing['prefix'] !== null) {
                $this->setTablesPrefix(
                    $existing['prefix']
                );
            }
        }
    }

    /**
     * Get database password provided by the environment, or stored in existing config file, if any
     */
    public function getExistingDbPass(): ?string
    {
        return ProvidedSecret::get(ProvidedSecret::DATABASE_PASSWORD)
            ?? $this->loadExistingConfigFile([], pass: true)['pwd_db'] ?? null;
    }

    /**
     * Load existing config for an update, including the database password.
     *
     * Unlike loadExistingConfig(), this reads the stored password so that an
     * update can run without asking the user for any credential again.
     *
     * @param array<int, string> $error_detected Errors array
     *
     * @return bool True if all required connection information has been loaded
     */
    public function loadExistingConfigForUpdate(array &$error_detected): bool
    {
        if (!file_exists(GALETTE_CONFIG_PATH . 'config.inc.php')) {
            $error_detected[] = _T("No configuration file found!");
            Analog::log(
                'Load existing configuration for update: ' . GALETTE_CONFIG_PATH . 'config.inc.php not found',
                Analog::WARNING
            );
            return false;
        }

        $existing = $this->loadExistingConfigFile([], pass: true);

        $required = ['db_type', 'db_host', 'db_port', 'db_user', 'db_name', 'prefix'];
        foreach ($required as $key) {
            if (empty($existing[$key])) {
                $error_detected[] = _T("Existing configuration file is incomplete or unreadable!");
                Analog::log(
                    'Load existing configuration for update: ' . $key . ' missing or empty',
                    Analog::WARNING
                );
                return false;
            }
        }

        //password may legitimately be empty, only its presence is required
        if (!array_key_exists('pwd_db', $existing)) {
            $error_detected[] = _T("Existing configuration file is incomplete or unreadable!");
            Analog::log('Load existing configuration for update: pwd_db missing', Analog::WARNING);
            return false;
        }

        $initial_errors = count($error_detected);
        $this->setDbType($existing['db_type'], $error_detected);
        if (count($error_detected) > $initial_errors) {
            //database information that has already been entered is kept
            return false;
        }
        $this->setDsn(
            host: $existing['db_host'],
            port: $existing['db_port'],
            name: $existing['db_name'],
            user: $existing['db_user'],
            pass: $existing['pwd_db']
        );
        $this->setTablesPrefix($existing['prefix']);

        return true;
    }

    /**
     * Load contents from existing config file
     *
     * @param array<string, string> $post_data Data posted
     * @param bool                  $pass      Retrieve password
     *
     * @return array<string, ?string>
     */
    private function loadExistingConfigFile(array $post_data = [], bool $pass = false): array
    {
        $existing = [
            'db_type'   => null,
            'db_host'   => null,
            'db_port'   => null,
            'db_user'   => null,
            'db_name'   => null,
            'prefix'    => null
        ];

        if (file_exists(GALETTE_CONFIG_PATH . 'config.inc.php')) {
            try {
                $conf = file_get_contents(GALETTE_CONFIG_PATH . 'config.inc.php');
                $fields = [
                    'db_type'   => ['install_dbtype', 'TYPE_DB'],
                    'db_host'   => ['install_dbhost', 'HOST_DB'],
                    'db_port'   => ['install_dbport', 'PORT_DB'],
                    'db_user'   => ['install_dbuser', 'USER_DB'],
                    'db_name'   => ['install_dbname', 'NAME_DB'],
                    'prefix'    => ['install_dbprefix', 'PREFIX_DB']
                ];
                foreach ($fields as $key => [$post_key, $constant]) {
                    if (!isset($post_data[$post_key])) {
                        $existing[$key] = $this->readConfigValue($conf, $constant) ?? $existing[$key];
                    }
                }

                if ($pass === true) {
                    $pwd = ProvidedSecret::get(ProvidedSecret::DATABASE_PASSWORD)
                        ?? $this->readConfigValue($conf, 'PWD_DB');
                    if ($pwd !== null) {
                        $existing['pwd_db'] = $pwd;
                    }
                }
            } catch (FilesystemException $e) {
                //existing values are only a convenience, the form can still be filled
                Logs::exception($e, 'Unable to read existing configuration file', Analog::WARNING);
            }
        }

        return $existing;
    }

    /**
     * Read a constant value from a configuration file contents
     *
     * @param string $conf     Configuration file contents
     * @param string $constant Constant name
     *
     * @return ?string null when the constant is not found, or its value is not a valid PHP string
     */
    private function readConfigValue(string $conf, string $constant): ?string
    {
        preg_match(
            '/' . $constant . '["\'], (["\'])((?:\\\\.|(?!\1)[^\\\\])*)\1\);/s',
            $conf,
            $matches
        );
        if (!isset($matches[2])) {
            return null;
        }
        //only backslashes and the surrounding quote are escaped, see getConfigFileContents()
        return preg_replace('/\\\\([\\\\' . $matches[1] . '])/', '$1', $matches[2]);
    }

    /**
     * Get how the existing configuration file computes the database password, if it does
     *
     * The file is PHP: the password may be read from elsewhere rather than
     * written there. An upgrade must not replace that with the password itself.
     *
     * @return ?string PHP expression, null when the password is a mere string
     */
    private function getDbPassExpression(): ?string
    {
        $conffile = GALETTE_CONFIG_PATH . 'config.inc.php';
        if (!$this->isUpgrade() || !is_readable($conffile)) {
            return null;
        }

        preg_match(
            '/^\s*define\(\s*["\']PWD_DB["\']\s*,\s*([^"\'\s].*)\)\s*;/m',
            file_get_contents($conffile),
            $matches
        );
        return $matches[1] ?? null;
    }

    /**
     * Write configuration file to disk
     */
    public function writeConfFile(): bool
    {
        $error = false;
        $ret = [
            'message'   => _T("Write configuration file"),
            'res'       => false
        ];

        //if config file is already up-to-date, nothing to write
        $existing = $this->loadExistingConfigFile([], pass: true);

        if (
            isset($existing['db_type'])
            && $existing['db_type'] == $this->db_type
            && isset($existing['db_host'])
            && $existing['db_host'] == $this->db_host
            && isset($existing['db_port'])
            && $existing['db_port'] == $this->db_port
            && isset($existing['db_user'])
            && $existing['db_user'] == $this->db_user
            && (
                $this->getDbPassExpression() !== null
                || isset($existing['pwd_db']) && $existing['pwd_db'] == $this->db_pass
            )
            && isset($existing['db_name'])
            && $existing['db_name'] == $this->db_name
            && isset($existing['prefix'])
            && $existing['prefix'] == $this->db_prefix
        ) {
            Analog::log(
                'Config file is already up-to-date, nothing to do.',
                Analog::INFO
            );

            $this->report[] = [
                'message'   => _T("Config file already exists and is up to date"),
                'res'       => true
            ];
            return true;
        }

        $conffile = GALETTE_CONFIG_PATH . 'config.inc.php';
        //built from the existing file, before it is emptied
        $data = $this->getConfigFileContents();
        if (
            is_writable(GALETTE_CONFIG_PATH)
            && (!file_exists($conffile) || is_writable($conffile))
            && $fd = @\fopen($conffile, 'w') //@phpstan-ignore theCodingMachineSafe.function
        ) {
            fwrite($fd, $data);
            fclose($fd);
            $ret['res'] = true;
            Analog::log('Configuration file written on disk', Analog::INFO);
        } else {
            $str = sprintf(
                //TRANS: parameter is the file path
                _T('Unable to create configuration file (%1$s)'),
                $conffile
            );
            Analog::log($str, Analog::WARNING);
            $ret['error'] = $str;
            $error = true;
        }
        $this->report[] = $ret;
        return !$error;
    }

    /**
     * Get configuration file contents
     *
     * A database password provided by the environment is not written.
     */
    public function getConfigFileContents(): string
    {
        $constants = [
            'TYPE_DB'   => $this->db_type,
            'HOST_DB'   => $this->db_host,
            'PORT_DB'   => $this->db_port,
            'USER_DB'   => $this->db_user,
            'PWD_DB'    => $this->db_pass,
            'NAME_DB'   => $this->db_name,
            'PREFIX_DB' => $this->db_prefix
        ];

        $lines = [];
        foreach ($constants as $name => $value) {
            $lines[$name] = sprintf("define('%s', '%s');", $name, addcslashes((string)$value, "'\\"));
        }

        $expression = $this->getDbPassExpression();
        if ($expression !== null && preg_match('/\$(?!_(ENV|SERVER)\b)/', $expression) === 1) {
            //relies on a variable set elsewhere in the file, which is not kept
            $expression = null;
        }
        if (ProvidedSecret::isProvided(ProvidedSecret::DATABASE_PASSWORD)) {
            $lines['PWD_DB'] = '//PWD_DB is provided by the server environment, see ' . ProvidedSecret::DATABASE_PASSWORD;
        } elseif ($expression !== null) {
            //PHP code, not a value: must not be escaped
            $lines['PWD_DB'] = "define('PWD_DB', " . $expression . ");";
        }

        return "<?php\n" . implode("\n", $lines) . "\n";
    }

    /**
     * Initialize Galette relevant objects
     *
     * @param I18n  $i18n  I18n
     * @param Db    $zdb   Database instance
     * @param Login $login Logged in instance
     */
    public function initObjects(I18n $i18n, Db $zdb, Login $login): bool
    {
        if ($this->isInstall()) {
            $preferences = new Preferences($zdb, load: false);
            $ct = new \Galette\Entity\ContributionsTypes($zdb);
            $status = new \Galette\Entity\Status($zdb);
            $fc = new \Galette\Entity\FieldsConfig(
                zdb: $zdb,
                table: \Galette\Entity\Adherent::TABLE,
                defaults: \Galette\Defaults\MembersFields::get(),
                cats_defaults: \Galette\Defaults\MembersFieldsCategories::get(),
                install: true
            );

            $titles = new \Galette\Repository\Titles($zdb);
            $models = new \Galette\Repository\PdfModels($zdb, $preferences, $login);
            $payment_types = new \Galette\Repository\PaymentTypes($zdb, $preferences, $login);

            $this->error = false;

            //Install preferences
            $res = $preferences->installInit(
                lang: $i18n->getID(),
                adm_login: $this->getAdminLogin(),
                adm_pass: $this->getAdminPass(),
                theme: $this->getTheme()
            );
            $this->proceedReport(_T("Settings"), $res);

            //Install contributions types
            $res = $ct->installInit();
            $this->proceedReport(_T("Contributions types"), $res);

            //Install statuses
            $res = $status->installInit();
            $this->proceedReport(_T("Status"), $res);

            //Install system roles
            $roles = new \Galette\Access\Roles($zdb, new \Galette\Access\Permissions());
            $res = $roles->installInit();
            $this->proceedReport(_T("Roles"), $res);

            //Install fields configuration and categories
            $res = $fc->installInit();
            $this->proceedReport(_T("Fields config and categories"), $res);

            //Install titles
            $res = $titles->installInit();
            $this->proceedReport(_T("Titles"), $res);

            //Install PDF models
            $res = $models->installInit(check_first: false);
            $this->proceedReport(_T("PDF models"), $res);

            //Install payment types
            $res = $payment_types->installInit();
            $this->proceedReport(_T("Payment types"), $res);

            return !$this->error;
        } elseif ($this->isUpgrade()) {
            $this->error = false;
            $preferences = new Preferences($zdb);
            $stored = $preferences->store(updating: true); //set update flags to prevent socials removal; see https://bugs.galette.eu/issues/1912
            $this->proceedReport(
                _T("Update preferences"),
                $stored ? true : new RuntimeException('Preferences have not been stored, see logs')
            );

            $models = new \Galette\Repository\PdfModels($zdb, $preferences, new Login($zdb, $i18n));
            $models->installInit(check_first: true);
            $this->proceedReport(_T("Update models"), res: true);

            $texts = new \Galette\Entity\Texts(
                zdb: $zdb,
                preferences: $preferences,
                login: new Login($zdb, $i18n),
                i18n: $i18n
            );
            $texts->tieToDefaults();
            $this->proceedReport(_T("Mails texts"), res: true);

            //add missing system payment types right now; do not wait for first use
            $ptypes = new \Galette\Repository\PaymentTypes($zdb, $preferences, new Login($zdb, $i18n));
            $ptypes->checkUpdate();
            $this->proceedReport(_T("Payment types"), res: true);

            return !$this->error;
        }
        Analog::log('Init objects: unknown installation mode ' . var_export($this->mode, return: true), Analog::WARNING);
        return false;
    }

    /**
     * Proceed installation report for each Entity/Repository
     *
     * @param string         $msg Report message title
     * @param bool|Throwable $res Initialization result
     */
    protected function proceedReport(string $msg, bool|Throwable $res): void
    {
        $ret = [
            'message'   => $msg,
            'res'       => false
        ];

        if ($res instanceof Throwable) {
            $ret['debug'] = $res->getMessage();
            $this->error = true;
        } else {
            $ret['res'] = true;
        }
        $this->report[] = $ret;
    }
    /**
     * Retrieve galette initialization report
     *
     * @return list<array{message: ?string, res: bool, debug?: string, query?: string, error?: string, type?: int}>
     */
    public function getInitializationReport(): array
    {
        return $this->report;
    }

    /**
     * Set step to database installation
     */
    public function atEndStep(): void
    {
        $this->step = self::STEP_END;
    }

    /**
     * Are we at end step?
     */
    public function isEndStep(): bool
    {
        return $this->step === self::STEP_END;
    }

    /**
     * Set installed version if we're upgrading
     *
     * @param ?string $version Installed version
     */
    public function setInstalledVersion(?string $version): self
    {
        $this->installed_version = $version;
        $this->reached_version = null;
        return $this;
    }

    /**
     * Get installed version, if we're upgrading and it has been set
     */
    public function getInstalledVersion(): ?string
    {
        return $this->installed_version;
    }

    /**
     * Current Galette installed version, according to database
     *
     * @param Db $zdb Database instance
     */
    public function getCurrentVersion(Db $zdb): string|false
    {
        try {
            $db_ver = $zdb->getDbVersion(check_table: true);
            if (isset($this->versions_mapper[$db_ver])) {
                return $this->versions_mapper[$db_ver];
            } else {
                return $db_ver;
            }
        } catch (\LogicException) {
            // no log: already logged by Db::getDbVersion()
            return false;
        }
    }

    /**
     * Galette release a database version comes from, as users know it
     *
     * Since 1.0, database version is the one of the release: 1.30 is for all 1.3.x ones.
     *
     * @param string $version Database version, see getCurrentVersion()
     */
    public static function getReleaseName(string $version): string
    {
        return preg_replace('/^([1-9]\d*\.\d)0+$/', '$1.x', $version);
    }

    /**
     * Check if step is passed
     *
     * @param int $step Step
     */
    public function isStepPassed(int $step): bool
    {
        return $this->step > $step;
    }

    /**
     *  Initialize database constants to connect
     */
    public function initDbConstants(): void
    {
        if (!defined('TYPE_DB')) {
            define('TYPE_DB', $this->getDbType());
        }
        if (!defined('PREFIX_DB')) {
            define('PREFIX_DB', $this->getTablesPrefix());
        }
        if (!defined('USER_DB')) {
            define('USER_DB', $this->getDbUser());
        }
        if (!defined('PWD_DB')) {
            define('PWD_DB', $this->getDbPass());
        }
        if (!defined('HOST_DB')) {
            define('HOST_DB', $this->getDbHost());
        }
        if (!defined('PORT_DB')) {
            define('PORT_DB', $this->getDbPort());
        }
        if (!defined('NAME_DB')) {
            define('NAME_DB', $this->getDbName());
        }
    }

    /**
     * Get the installer enable file path.
     *
     * The web installer only runs while this file is present on the server.
     * Its absence (the default state) disables the installer. This fail-safe
     * semantic means an accidental deletion can only re-secure the installer,
     * never open it. The file is created manually by the administrator (which
     * proves filesystem access) and removed automatically once an install or
     * update succeeds.
     */
    public function getEnableInstallFilePath(): string
    {
        return GALETTE_ENABLE_INSTALL_FILE;
    }

    /**
     * Is the installer enabled (i.e. is the enable file present)?
     */
    public function isInstallEnabled(): bool
    {
        return file_exists($this->getEnableInstallFilePath());
    }

    /**
     * Get the code to enter to use the installer, stored in the enable file.
     *
     * The enable file is usually created empty: a random code is then written
     * in it. Only someone who has access to files on the server can read it.
     * It can also be chosen, if it is long enough.
     *
     * @return ?string Null when there is no code, and none can be written
     */
    public function getEnableCode(): ?string
    {
        $enable_file = $this->getEnableInstallFilePath();
        if (!$this->isInstallEnabled()) {
            return null;
        }

        try {
            $code = trim(file_get_contents($enable_file));
            if (mb_strlen($code) >= self::ENABLE_CODE_MIN_LENGTH) {
                return $code;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to read installer enable file: ' . $enable_file, Analog::WARNING);
            return null;
        }

        $code = bin2hex(random_bytes(8));
        try {
            if (is_writable($enable_file)) {
                file_put_contents($enable_file, $code . "\n");
            } else {
                //file may belong to someone else, in a directory that is writable
                $new_file = $enable_file . '.new';
                file_put_contents($new_file, $code . "\n");
                rename($new_file, $enable_file);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to write installer enable file: ' . $enable_file, Analog::WARNING);
            return null;
        }
        return $code;
    }

    /**
     * Check the code entered to use the installer
     *
     * @param string $code Entered code
     */
    public function checkEnableCode(string $code): bool
    {
        $expected = $this->getEnableCode();
        return $expected !== null && hash_equals($expected, trim($code));
    }

    /**
     * Disable the installer by removing the enable file.
     *
     * Called after a successful install or update to re-secure the installer
     * immediately. A no-op success if the file is already absent.
     */
    public function disableInstaller(): bool
    {
        $enable_file = $this->getEnableInstallFilePath();
        if (file_exists($enable_file)) {
            try {
                unlink($enable_file);
            } catch (FilesystemException $e) {
                Logs::exception($e, 'Unable to remove installer enable file: ' . $enable_file, Analog::WARNING);
                return false;
            }
            Analog::log('Installer enable file removed from disk', Analog::INFO);
        }
        return true;
    }
}
