<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Db as GaletteDb;
use Galette\Core\Install as GaletteInstall;

/**
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\I18n $i18n
 */

try {
    $db_connected = $install->testDbConnexion();
} catch (Throwable $e) {
    $db_connected = $e;
}
$conndb_ok = true;
$permsdb_ok = true;
$supported_db = true;
$result = [];

if ($db_connected === true) {
    $zdb ??= new GaletteDb();
    $db_checks = $install->checkDbPermissions($zdb);
    $supported_db = $db_checks['supported'];
    $permsdb_ok = $db_checks['ok'];
    $result = $db_checks['checks'];
}

if ($supported_db === false) {
    echo '<p class="ui red message">' . _T("Incompatible database version.")
        . '<br/>' . $zdb->getUnsupportedMessage() . '</p>';
} elseif ($db_connected === true && $permsdb_ok === true) {
    echo '<p class="ui green message">' . _T("Connection to database successfull")
        . '<br/>' . _T("Permissions to database are OK.") . '</p>';
}
if ($db_connected !== true) {
    $conndb_ok = false;
    echo '<div class="ui red message">';
    echo '<div class="ui small header">' . _T("Unable to connect to the database") . '</div>';
    echo '<p>' . ($db_connected instanceof Throwable ? $db_connected->getMessage() : '') . '</p>';
    echo '</div>';
}

if (!$conndb_ok) {
    ?>
        <p><?php echo _T("Database can't be reached. Please go back to enter the connection parameters again."); ?></p>
    <?php
} elseif ($supported_db === true) {
    if (!$permsdb_ok) {
        echo '<div class="ui red message">';
        echo '<p>';
        if ($install->isInstall()) {
            echo _T("GALETTE hasn't got enough permissions on the database to continue the installation.");
        } elseif ($install->isUpgrade()) {
            echo _T("GALETTE hasn't got enough permissions on the database to continue the update.");
        }
        echo '</p>';
        echo '</div>';
    }
    echo $install->getReportChecklist(_T("Permissions on the base"), $result);
}

//an update starts as soon as this step is passed, if installed version is known
$update_from = false;
$to_update = false;
$refusal = null;
if ($install->isUpgrade() && $db_connected === true && $supported_db && $permsdb_ok) {
    $detected = $install->getCurrentVersion($zdb);
    $refusal = $install->getRefusal($zdb);
    if ($refusal !== null) {
        echo '<p class="ui red message">' . htmlspecialchars($refusal) . '</p>';
    } elseif ($detected !== false && !$zdb->isUpToDate()) {
        $to_update = true;
        if ((float)$detected >= 0.70) {
            //older databases do not store their version, it is asked on next step
            $update_from = GaletteInstall::getReleaseName($detected);
        }
    }
}
if ($update_from !== false) {
    ?>
        <dl class="update-versions">
            <div>
                <dt><?php echo _T("Installed version"); ?></dt>
                <dd><?php echo htmlspecialchars($update_from); ?></dd>
            </div>
            <i class="arrow <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i>
            <div>
                <dt><?php echo _T("New version"); ?></dt>
                <dd><?php echo htmlspecialchars(ltrim(GALETTE_VERSION, 'v')); ?></dd>
            </div>
        </dl>
    <?php
}
if ($to_update) {
    ?>
        <div class="ui orange message">
            <div class="header"><?php echo _T("Back up your database and your files first"); ?></div>
            <p><?php echo _T("The update cannot be undone: a backup is the only way to go back to the installed version."); ?></p>
        </div>
    <?php
}
?>

    <form action="installer.php" method="POST" class="ui form">
        <div class="installer-actions">
            <div>
                <button type="submit"<?php echo (!$conndb_ok || !$permsdb_ok || $refusal !== null) ? ' disabled="disabled"' : ''; ?> class="ui right labeled primary icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i> <?php echo $update_from !== false ? _T("Update the database") : _T("Next step"); ?></button>
                <?php echo ($conndb_ok && $permsdb_ok && $refusal === null) ? '<input type="hidden" name="install_dbperms_ok" value="1"/>' : ''; ?>
            </div>
            <div>
                <button type="submit" id="btnback" name="stepback_btn" formnovalidate class="ui labeled icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'right' : 'left'; ?> icon" aria-hidden="true"></i> <?php echo _T("Back"); ?></button>
            </div>
        </div>
    </form>
