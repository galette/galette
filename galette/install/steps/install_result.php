<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Result of a new installation, once its data have been initialized
 *
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\I18n $i18n
 * @var \Galette\Core\InstallWizard $install_wizard
 */

$state = $install_wizard->getState();
$report = $state['report'] ?? [];

if (!$install->isEndStep()) {
    ?>
        <div class="update-outcome failed">
            <i class="times icon" aria-hidden="true"></i>
            <h2><?php echo $report === [] ? _T("The installation has been interrupted.") : _T("Galette has not been installed."); ?></h2>
        </div>
        <?php echo $install->getReportMessages($report); ?>
        <p><?php echo _T("Fix what has failed, then try again: the database does not have to be installed again."); ?></p>
    <?php
    if ($report !== []) {
        echo '<div class="update-details">' . $install->getReportDetails(_T("Initialized data"), $report) . '</div>';
    }
    ?>
        <form action="installer.php" method="post" class="ui form wait-form">
            <div class="installer-actions">
                <div>
                    <input type="hidden" name="install_retry" value="1"/>
                    <button type="submit" class="ui right labeled primary icon button"><i class="redo alternate icon" aria-hidden="true"></i> <?php echo _T("Retry"); ?></button>
                </div>
                <div>
                    <button type="submit" id="btnback" name="stepback_btn" formnovalidate class="ui labeled icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'right' : 'left'; ?> icon" aria-hidden="true"></i> <?php echo _T("Back"); ?></button>
                </div>
            </div>
        </form>
    <?php
    (require __DIR__ . '/wait.php')(
        $install,
        _T("Installation in progress"),
        [
            ['label' => _T("Database installation"), 'state' => 'done'],
            ['label' => _T("Galette initialization"), 'state' => 'current']
        ]
    );
    return;
}
?>
        <div class="update-outcome">
            <i class="check icon" aria-hidden="true"></i>
            <h2><?php echo _T("Galette has been successfully installed!"); ?></h2>
        </div>
<?php
echo $install->getReportMessages($report);

if ($state['enable_file_left'] ?? false) {
    echo '<p class="ui orange message">'
        . sprintf(
            //TRANS: parameter is the file path
            _T('Unable to remove installer enable file (%1$s)'),
            htmlspecialchars($install->getEnableInstallFilePath())
        )
        . '<br/>' . _T("Remember to remove it manually to re-secure the installer.") . '</p>';
}

(require __DIR__ . '/telemetry.php')($install_wizard, $install_wizard->getRegistrationUrl());
?>
        <div class="update-details">
            <?php echo $install->getReportDetails(_T("Initialized data"), $report); ?>
        </div>
        <div class="installer-actions">
            <div>
                <a href="<?php echo GALETTE_BASE_PATH; ?>" class="ui right labeled primary icon button"><i class="home icon" aria-hidden="true"></i> <?php echo _T("Homepage"); ?></a>
            </div>
        </div>
