<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Galette;
use Galette\Core\Install as GaletteInstall;
use Galette\Core\Db as GaletteDb;
use Analog\Analog;
use Analog\Handler;
use Analog\Handler\LevelName;
use Galette\Core\Assets;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\Themes;
use Galette\Core\UpdateWizard;
use Galette\Util\Telemetry;

define('GALETTE_ROOT', __DIR__ . '/../'); //@phpstan-ignore theCodingMachineSafe.function
define('GALETTE_INSTALLER', value: true); //@phpstan-ignore theCodingMachineSafe.function

// check PHP modules
require_once GALETTE_ROOT . '/vendor/autoload.php';
require_once GALETTE_ROOT . 'includes/sys_config/versions.inc.php';

if (version_compare(PHP_VERSION, GALETTE_PHP_MIN, '<') || !extension_loaded('intl')) {
    header('location: compat_test.php');
    die(1);
}

//specific logfile for installer
$logfile = 'galette_install';
define('GALETTE_BASE_PATH', '../'); //@phpstan-ignore theCodingMachineSafe.function

require_once __DIR__ . '/../includes/galette.inc.php';
/** @var Plugins $plugins */

session_start([ //@phpstan-ignore theCodingMachineSafe.function
    'use_strict_mode' => true,
    'cookie_httponly' => true,
    'cookie_samesite' => 'Strict'
]);
$session_name = 'galette_install_' . str_replace('.', '_', GALETTE_VERSION);
$session = &$_SESSION['galette'][$session_name];

$gapp = new \Galette\Core\SlimApp($plugins);
$app = $gapp->getApp(); // phpcs:ignore SlevomatCodingStandard.Variables.UnusedVariable.UnusedVariable -- used on file inclusion

if (isset($_POST['abort_btn'])) {
    if (isset($session[hash('xxh128', GALETTE_ROOT)])) {
        unset($session[hash('xxh128', GALETTE_ROOT)]);
    }
    header('location: ' . GALETTE_BASE_PATH);
}

$install = null;
if (isset($session[hash('xxh128', GALETTE_ROOT)]) && !isset($_GET['raz'])) {
    $install = unserialize($session[hash('xxh128', GALETTE_ROOT)]);
} else {
    $install = new GaletteInstall();
}

$error_detected = [];

//what is kept from one request to the next one while updating
$update_key = hash('xxh128', GALETTE_ROOT) . '_update';
if (
    $install->isUpgrade()
    && $install->isEndStep()
    && $install->isInstallEnabled()
    && !($session[$update_key]['enable_file_left'] ?? false)
) {
    //installer has been enabled again: this is another update
    $install = new GaletteInstall();
}

//Installation mode is deduced from files, not asked to the user:
// - no config file       => fresh install
// - config file present  => update (credentials read from the config file)
//It is refreshed on each request until database step has been passed, so a
//session left over from an aborted run cannot keep a mode that no longer
//matches what is on disk.
$expected_mode = file_exists(GALETTE_CONFIG_PATH . 'config.inc.php')
    ? GaletteInstall::UPDATE
    : GaletteInstall::INSTALL;
if (
    $install->getMode() !== $expected_mode
    && !$install->isStepPassed(GaletteInstall::STEP_DB)
) {
    $install->setMode($expected_mode);
}
//The installer is disabled unless the enable file is present (fail-safe). This
//applies to both install and update. The check is dropped once telemetry step
//has been passed, so the init and end screens keep rendering after the enable
//file has been removed - which happens while the init screen is built. Any
//earlier step is still guarded: removing the file always closes the installer.
$install_disabled = !$install->isInstallEnabled()
    && !$install->isStepPassed(GaletteInstall::STEP_TELEMETRY);

//Anyone can reach this page: the code stored in the enable file has to be
//entered first. It is checked again on each request, along with the file.
$code_key = hash('xxh128', GALETTE_ROOT) . '_code';
if (!$install_disabled && isset($_POST['install_code']) && is_string($_POST['install_code'])) {
    if ($install->checkEnableCode($_POST['install_code'])) {
        session_regenerate_id(delete_old_session: true); //@phpstan-ignore theCodingMachineSafe.function
        $session[$code_key] = trim($_POST['install_code']);
    } else {
        $error_detected[] = _T("Wrong installation code");
    }
}
$install_locked = !$install_disabled
    && !$install->isStepPassed(GaletteInstall::STEP_TELEMETRY)
    && !$install->checkEnableCode($session[$code_key] ?? '');
//nothing about this instance is told until the code has been entered
$install_closed = $install_disabled || $install_locked;

if (
    $install->isStepPassed(GaletteInstall::STEP_TYPE)
    || ($install->isUpgrade() && !$install_closed && is_writable(GALETTE_LOGS_PATH))
) {
    define('GALETTE_LOGGER_CHECKED', value: true); //@phpstan-ignore theCodingMachineSafe.function

    $log_path = GALETTE_LOGS_PATH . $logfile . '.log';
    $galette_run_log = LevelName::init(Handler\File::init($log_path));
    Analog::handler($galette_run_log);
}

if ($install_closed) {
    //do not process any step transition, nor use the database
    $install->atCheckStep();
}

if (
    $install->postCheckDb()
    && ($install->isVersionSelectionStep() || ($install->isInstall() && !$install->isEndStep()))
) {
    //if we have passed database configuration, define required constants
    $install->initDbConstants();

    try {
        $zdb = new GaletteDb();
    } catch (Throwable $e) {
        if ($install->isUpgrade()) {
            //what happens is told there
            $install->atCheckStep();
        } elseif (!$install->isDbCheckStep()) {
            throw $e;
        }
    }
}

if (isset($_POST['check_password'], $zdb) && !$install_closed && $install->isAdminStep()) {
    //strength gauge: the route of the application does not work until Galette is installed
    header('Content-Type: application/json');
    echo \Safe\json_encode(
        $install
            ->getAdminPasswordChecker($zdb, (string)($_POST['login'] ?? ''))
            ->getReport((string)($_POST['value'] ?? ''))
    );
    exit;
}

//A step can only be submitted when it is the current one; anything else
//displays the current step again.
if ($install_closed) {
    $install->atCheckStep();
} elseif (isset($_POST['stepback_btn'])) {
    if ($install->isDbStep() || $install->isVersionSelectionStep()) {
        //Galette installer has no type step anymore, it is only used by plugins.
        //Without this, going back from database step would render an empty page.
        $install->atCheckStep();
    } elseif ($install->isInstall()) {
        $install->atPreviousStep();
    }
} elseif (isset($_POST['install_permsok']) && $_POST['install_permsok'] == 1 && $install->isInstall() && $install->isCheckStep()) {
    $install->atDbStep();
} elseif (isset($_POST['install_dbtype']) && $install->isDbStep()) {
    $install->setDbType($_POST['install_dbtype'], $error_detected);

    if (empty($_POST['install_dbhost'])) {
        $error_detected[] = _T("No host");
    }
    if (empty($_POST['install_dbport'])) {
        $error_detected[] = _T("No port");
    }
    if (empty($_POST['install_dbuser'])) {
        $error_detected[] = _T("No user name");
    }
    $install_dbpass = \Galette\Core\ProvidedSecret::get(\Galette\Core\ProvidedSecret::DATABASE_PASSWORD)
        ?? $_POST['install_dbpass'] ?? '';
    if (empty($install_dbpass)) {
        $error_detected[] = _T("No password");
    }
    if (empty($_POST['install_dbname'])) {
        $error_detected[] = _T("No database name");
    }
    if (empty($_POST['install_dbprefix'])) {
        $error_detected[] = _T("No table prefix");
    }

    if (count($error_detected) == 0) {
        $install->setDsn(
            $_POST['install_dbhost'],
            $_POST['install_dbport'],
            $_POST['install_dbname'],
            $_POST['install_dbuser'],
            $install_dbpass
        );
        $install->setTablesPrefix(
            $_POST['install_dbprefix']
        );
        if ($install->isUpgrade()) {
            $install->atCheckStep();
            $use_credentials = true;
        } else {
            $install->atDbCheckStep();
        }
        $install->initDbConstants();
    }
} elseif (isset($_POST['install_dbperms_ok']) && $install->isInstall() && $install->isDbCheckStep()) {
    $install->atDbInstallStep();
} elseif (isset($_POST['install_dbwrite_ok']) && $install->isDbinstallStep()) {
    $install->atAdminStep();
} elseif (
    isset($_POST['install_adminlogin'])
    && isset($_POST['install_adminpass'])
    && $install->isAdminStep()
) {
    if ($_POST['install_adminlogin'] == '') {
        $error_detected[] = _T("No user name");
    }
    if (strpos((string)$_POST['install_adminlogin'], '@')) {
        $error_detected[] = _T("The username cannot contain the @ character");
    }
    if ($_POST['install_adminpass'] == '') {
        $error_detected[] = _T("No password");
    } else {
        $pwcheck = $install->getAdminPasswordChecker(
            $zdb, // @phpstan-ignore variable.undefined ($zdb is defined since postCheckDb step, and we're at admin.)
            (string)$_POST['install_adminlogin']
        );
        if (!$pwcheck->isValid((string)$_POST['install_adminpass'])) {
            $error_detected = array_merge($error_detected, $pwcheck->getErrors());
        }
    }
    if (
        !isset($_POST['install_passwdverified'])
        && strcmp(
            (string)$_POST['install_adminpass'],
            (string)$_POST['install_adminpass_verif']
        )
    ) {
        $error_detected[] = _T("Passwords mismatch");
    }
    if (count($error_detected) == 0) {
        $install->setAdminInfos(
            $_POST['install_adminlogin'],
            $_POST['install_adminpass']
        );
        $install->atTelemetryStep();
    }
} elseif (isset($_POST['install_telemetry_ok']) && $install->isTelemetryStep()) {
    if (isset($_POST['send_telemetry'])) {
        $preferences = new Preferences($zdb); // @phpstan-ignore variable.undefined ($zdb is defined since postCheckDb step, and we're at telemetry.)
        $plugins = new Plugins();
        $telemetry = new Telemetry(
            $zdb, // @phpstan-ignore variable.undefined ($zdb is defined since postCheckDb step, and we're at telemetry.)
            $preferences,
            $plugins
        );
        try {
            $telemetry->send();
        } catch (Throwable $e) {
            Analog::log($e->getMessage(), Analog::ERROR);
        }
    }
    $install->atGaletteInitStep();
} elseif (isset($_POST['install_prefs_ok']) && $install->isGaletteInitStep()) {
    $install->atEndStep();
}

$wizard = null;
if ($install->isUpgrade() && !$install_closed && !$install->isDbStep()) {
    $install_key = hash('xxh128', GALETTE_ROOT);
    $wizard = new UpdateWizard(
        install: $install,
        container: $gapp->getContainer(),
        state: $session[$update_key] ?? [],
        persist: function (array $state) use (&$session, $install, $update_key, $install_key): void {
            $session[$update_key] = $state;
            $session[$install_key] = serialize($install);
            //written now, then locked again: another request has to wait for this one
            session_write_close(); //@phpstan-ignore theCodingMachineSafe.function
            session_start(); //@phpstan-ignore theCodingMachineSafe.function
        }
    );
    if ($use_credentials ?? false) {
        $wizard->useCredentials();
    }
    $done = $wizard->handle($_POST, $error_detected);
    $_SESSION['galette'][$session_name][$update_key] = $wizard->getState();
    if ($done) {
        //so that nothing is posted again if the page is reloaded
        $_SESSION['galette'][$session_name][$install_key] = serialize($install);
        header('Location: installer.php', replace: true, response_code: 303);
        exit;
    }
}

$i18n = $gapp->getContainer()->get(\Galette\Core\I18n::class);

//preferences do not exist yet, or may not be up to date
$theme = Themes::resolve(Themes::DEFAULT);

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="<?php echo $i18n->getWebID(); ?>"<?php echo $i18n->isRtl() ? ' dir="rtl"' : ''; ?>>
    <head>
        <title><?php echo ($install->isUpgrade() ? _T("Galette update") : _T("Galette installation")) . ' - ' . $install->getStepDetail('title'); ?></title>
        <meta charset="UTF-8"/>
        <meta name="viewport" content="width=device-width" />
<?php echo Themes::stylesheetLinks('./', $i18n->isRTL(), $theme) . "\n"; ?>
        <link rel="shortcut icon" href="./<?php echo Themes::assetUrl('images/favicon.png', $theme); ?>" />
        <script type="text/javascript" src="./<?php echo Assets::url('js/jquery.min.js'); ?>"></script>
    </head>
    <body class="installer pushable">
        <a href="#main-content" class="skiptocontent visually-hidden focusable"><?php echo _T("Skip to content"); ?></a>
        <header class="installer-header">
            <span class="title"><?php echo $install->isUpgrade() ? _T("Galette update") : _T("Galette installation"); ?></span>
            <a class="manual ui basic button" href="<?php echo $i18n->getDocumentationBaseUrl(); ?><?php echo $install->getStepDetail('documentation'); ?>" target="_blank">
                <i class="question circle icon" aria-hidden="true"></i><span class="text"><?php echo _T("Read the manual"); ?></span>
            </a>
                <div class="language ui dropdown navigation basic button">
                    <i class="icon language" aria-hidden="true"></i>
                    <span class="visually-hidden"><?php echo _T("Choose your language"); ?></span>
                    <span><?php echo $i18n->getName(); ?></span>
                    <i class="icon dropdown" aria-hidden="true"></i>
                    <div class="menu">
<?php
foreach ($i18n->getList() as $langue) {
    if ($langue->getID() === $i18n->getID()) {
        ?>
                        <a href="?ui_pref_lang=<?php echo $langue->getID(); ?>"
                           class="item tooltip"
                           data-html="<?php echo sprintf(_T('Current locale \'%1$s\''), $langue->getName()); ?>"
                           data-position="left center"
                           aria-current="true"
                        >
                            <span
                                <?php if ($langue->isRtl()) {
                                    ?>dir="rtl"<?php
                                } ?>
                                lang="<?php echo $langue->getWebID(); ?>"
                            >
                                    <?php echo $langue->getName(); ?>
                            </span>
                        </a>
        <?php
    } else {
        ?>
                        <a href="?ui_pref_lang=<?php echo $langue->getID(); ?>"
                           class="item tooltip"
                           data-html="<?php echo sprintf(_T('Switch locale to \'%1$s\''), $langue->getName()); ?>"
                           data-position="left center"
                        >
                            <span
                                <?php if ($langue->isRtl()) {
                                    ?>dir="rtl"<?php
                                } ?>
                                lang="<?php echo $langue->getWebID(); ?>"
                            >
                                    <?php echo $langue->getName(); ?>
                            </span>
                        </a>
        <?php
    }
}
?>
                    </div>
                </div>
        </header>
        <main class="pusher">
            <section id="main" class="ui wide container">
                <noscript>
                    <div class="ui error icon message" role="alert">
                        <i class="warning sign icon" aria-hidden="true"></i>
                        <div class="content">
                            <div class="header"><?php echo _T("Galette requires JavaScript"); ?></div>
                            <p><?php echo _T("JavaScript is disabled in your browser, and Galette requires it to work correctly."); ?></p>
                        </div>
                    </div>
                </noscript>
                <div class="installer-band">
                    <img width="200" alt="" src="./<?php echo Themes::assetUrl('images/galette.webp', $theme); ?>"/>
                </div>
                <a id="main-content" tabindex="-1"></a>
<?php
$steps = [
    [
        'id' => GaletteInstall::STEP_CHECK,
        'current' => $install->isCheckStep(),
        //TRANS: installation step title, where the system requirements are verified
        'title' => _Tx("installation step", "Checks")
    ],
    [
        'id' => GaletteInstall::STEP_DB,
        'current' => $install->isDbStep(),
        'title' => _T("Database")
    ],
    [
        'id' => GaletteInstall::STEP_DB_CHECKS,
        'current' => $install->isDbCheckStep(),
        'title' => _T("Database access and permissions")
    ],
    [
        'id' => GaletteInstall::STEP_DB_INSTALL,
        'current' => $install->isDbinstallStep(),
        'title' => _T("Database installation")
    ],
    [
        'id' => GaletteInstall::STEP_ADMIN,
        'current' => $install->isAdminStep(),
        'title' => _T("Admin parameters")
    ],
    [
        'id' => GaletteInstall::STEP_TELEMETRY,
        'current' => $install->isTelemetryStep(),
        'title' => _T("Telemetry")
    ],
    [
        'id' => GaletteInstall::STEP_GALETTE_INIT,
        'current' => $install->isGaletteInitStep(),
        'title' => _T("Galette initialization")
    ],
    [
        'id' => GaletteInstall::STEP_END,
        'current' => $install->isEndStep(),
        'title' => _T("End!")
    ]
];

$page_title = $install->getStepDetail('title');
if ($install_disabled) {
    $page_title = _T("The installer is disabled.");
} elseif ($install_locked) {
    $page_title = _T("Installation code");
} elseif ($install->isCheckStep() && $wizard?->getPlan() !== null && !$wizard->hasUpdates()) {
    $page_title = _T("Galette is up to date");
}

$card_class = '';
if ($install_closed) {
    $card_class = ' alone';
} elseif ($install->isUpgrade()) {
    //an update fits in a single page
    $card_class = ' single';
}

$current_step = (int)array_search(needle: true, haystack: array_column($steps, 'current'), strict: true) + 1;
?>
                <div class="installer-card<?php echo $card_class; ?>">
<?php
if (!$install_closed && !$install->isUpgrade()) {
    ?>
                    <nav class="installer-steps" aria-label="<?php echo _T("Installation steps"); ?>">
                        <p class="position">
    <?php
    //TRANS: %1$s is the current step number, %2$s the count of steps
    echo sprintf(_T('Step %1$s of %2$s'), (string)$current_step, (string)count($steps));
    ?>
                        </p>
                        <div class="progression" aria-hidden="true"><div style="width: <?php echo (int)round(100 * $current_step / count($steps)); ?>%"></div></div>
                        <ol>
    <?php
    foreach ($steps as $step) {
        $passed = !$step['current'] && $install->isStepPassed($step['id']);
        ?>
                            <li<?php echo $step['current'] ? ' aria-current="step"' : ''; ?>>
        <?php
        if ($passed) {
            ?>
                                <i class="check icon" aria-hidden="true"></i>
                                <span class="visually-hidden"><?php echo _T("Ok"); ?></span>
            <?php
        }
        ?>
                                <span><?php echo $step['title']; ?></span>
                            </li>
        <?php
    }
    ?>
                        </ol>
                    </nav>
    <?php
}
?>
                    <div class="installer-content">
                        <h1><?php echo $page_title; ?></h1>
<?php
if (count($error_detected) > 0) {
    ?>
                        <div id="errorbox" class="ui red message" role="alert">
                            <ul class="list">
    <?php
    foreach ($error_detected as $error) {
        ?>
                                <li><?php echo $error; ?></li>
        <?php
    }
    ?>
                            </ul>
                        </div>
    <?php
}
if ($install_disabled) {
    include_once __DIR__ . '/../install/steps/disabled.php';
} elseif ($install_locked) {
    include_once __DIR__ . '/../install/steps/code.php';
} elseif ($wizard !== null && $install->isCheckStep()) {
    include_once __DIR__ . '/../install/steps/update.php';
} elseif ($wizard !== null && ($install->isDbUpgradeStep() || $install->isEndStep())) {
    include_once __DIR__ . '/../install/steps/update_result.php';
} elseif ($install->isCheckStep()) {
    include_once __DIR__ . '/../install/steps/check.php';
} elseif ($install->isDbStep()) {
    include_once __DIR__ . '/../install/steps/db.php';
} elseif ($install->isDbCheckStep()) {
    include_once __DIR__ . '/../install/steps/db_checks.php';
} elseif ($install->isVersionSelectionStep()) {
    include_once __DIR__ . '/../install/steps/db_select_version.php';
} elseif ($install->isDbinstallStep()) {
    include_once __DIR__ . '/../install/steps/db_install.php';
} elseif ($install->isAdminStep()) {
    include_once __DIR__ . '/../install/steps/admin.php';
} elseif ($install->isTelemetryStep()) {
    include_once __DIR__ . '/../install/steps/telemetry.php';
} elseif ($install->isGaletteInitStep()) {
    include_once __DIR__ . '/../install/steps/galette.php';
} elseif ($install->isEndStep()) {
    include_once __DIR__ . '/../install/steps/end.php';
}
?>
                    </div>
                </div>
                <footer class="installer-footer">
                        <nav class="ui horizontal bulleted link list">
                            <a id="copyright" href="https://galette.eu/" class="item">
                                <i class="icon cookie bite" aria-hidden="true"></i>
                                Galette<?php echo $install_closed ? '' : ' ' . Galette::gitVersion(time: false); ?>
                            </a>
                            <a href="https://doc.galette.eu" class="item">
                                <i class="icon book" aria-hidden="true"></i>
                               <?php echo _T("Documentation"); ?>
                            </a>
                            <a href="https://framapiaf.org/@galette" class="item">
                                <i class="icon mastodon" aria-hidden="true"></i>
                                @galette
                            </a>
                        </nav>
                </footer>
            </section>
        </main>
        <script type="text/javascript" src="./<?php echo Assets::url('js/galette-main.bundle.min.js'); ?>"></script>
        <script type="text/javascript" src="./<?php echo Themes::assetUrl('ui/semantic.min.js', $theme); ?>"></script>
    </body>
</html>
<?php
if (!$install->isEndStep() || $install->isUpgrade()) {
    $session[hash('xxh128', GALETTE_ROOT)] = serialize($install);
}

if (isset($profiler)) {
    $profiler->stop();
}
?>
