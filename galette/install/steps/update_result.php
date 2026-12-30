<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Result of the update: Galette itself, then plugins once they have been updated
 *
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\I18n $i18n
 * @var \Galette\Core\UpdateWizard $wizard
 */

$state = $wizard->getState();
$core = $state['core'] ?? ['success' => false, 'report' => []];
$plugins = $state['plugins'] ?? null;
$direction = $i18n->isRtl() ? 'left' : 'right';
$release = 'Galette <bdi dir="ltr">' . htmlspecialchars(ltrim(GALETTE_VERSION, 'v')) . '</bdi>';

if (!$core['success']) {
    ?>
        <div class="update-outcome failed">
            <i class="times icon" aria-hidden="true"></i>
            <h2><?php echo _T("Galette has not been updated."); ?></h2>
        </div>
        <?php echo $install->getReportMessages($core['report']); ?>
        <p><?php echo _T("Fix what has failed, then try again: the update goes on from where it stopped."); ?></p>
        <div class="update-details">
            <?php echo $install->getReportDetails($release, $core['report']); ?>
        </div>
        <form action="installer.php" method="post" class="ui form update-form">
            <div class="installer-actions">
                <div>
                    <input type="hidden" name="update_retry" value="1"/>
                    <button type="submit" class="ui right labeled primary icon button"><i class="redo alternate icon" aria-hidden="true"></i> <?php echo _T("Retry"); ?></button>
                </div>
            </div>
        </form>
    <?php
    include __DIR__ . '/update_wait.php';
    return;
}

if ($plugins === null) {
    ?>
        <form action="installer.php" method="post" class="ui form update-form" id="update_plugins">
            <p><?php echo _T("Galette has been updated, its plugins remain to be."); ?></p>
            <div class="installer-actions">
                <div>
                    <input type="hidden" name="update_plugins" value="1"/>
                    <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $direction; ?> icon" aria-hidden="true"></i> <?php echo _T("Update plugins"); ?></button>
                </div>
            </div>
        </form>
    <?php
    include __DIR__ . '/update_wait.php';
    return;
}

//what has failed comes first
uasort($plugins['plugins'], static fn(array $a, array $b): int => $a['success'] <=> $b['success']);

if ($wizard->hasFailedPlugins()) {
    ?>
        <div class="update-outcome partial">
            <i class="exclamation icon" aria-hidden="true"></i>
            <h2><?php echo $core['report'] !== [] ? _T("Galette has been updated, but some plugins have not.") : _T("Some plugins have not been updated."); ?></h2>
        </div>
    <?php
} else {
    ?>
        <div class="update-outcome">
            <i class="check icon" aria-hidden="true"></i>
            <h2><?php echo _T("The update is successful!"); ?></h2>
        </div>
    <?php
}

echo $install->getReportMessages($core['report'], 'Galette');
foreach ($plugins['plugins'] as $plugin) {
    echo $install->getReportMessages($plugin['report'], $plugin['name']);
}

//Galette does not start at all while a plugin cannot be loaded, its plugins page neither
$is_blocked = $plugins['error'] !== null && !($state['plugins_interrupted'] ?? false);
if ($is_blocked) {
    ?>
        <div class="ui red message">
            <div class="header"><?php echo _T("A plugin prevents Galette from starting"); ?></div>
            <p><?php echo htmlspecialchars((string)$plugins['error']); ?></p>
            <p><?php echo _T("Install a version of this plugin that works, or remove its directory, then try again. Its data are kept."); ?></p>
        </div>
    <?php
} elseif ($plugins['error'] !== null) {
    echo '<p class="ui red message">' . htmlspecialchars($plugins['error']) . '</p>';
}
if ($wizard->hasFailedPlugins()) {
    ?>
        <form action="installer.php" method="post" class="ui form update-form">
    <?php
    if (!$is_blocked) {
        echo '<p>' . _T("You can try again now, or later from the plugins page of Galette.") . '</p>';
    }
    ?>
            <p>
                <input type="hidden" name="update_plugins" value="1"/>
                <button type="submit" class="ui labeled icon button"><i class="redo alternate icon" aria-hidden="true"></i> <?php echo _T("Retry"); ?></button>
    <?php
    if (!$is_blocked) {
        ?>
                <a class="ui labeled icon button" href="./plugins"><i class="puzzle piece icon" aria-hidden="true"></i> <?php echo _T("Plugins"); ?></a>
        <?php
    }
    ?>
            </p>
        </form>
    <?php
    include __DIR__ . '/update_wait.php';
}

if ($state['enable_file_left'] ?? false) {
    echo '<p class="ui orange message">'
        . sprintf(
            //TRANS: parameter is the file path
            _T('Unable to remove installer enable file (%1$s)'),
            htmlspecialchars($install->getEnableInstallFilePath())
        )
        . '<br/>' . _T("Remember to remove it manually to re-secure the installer.") . '</p>';
}

include __DIR__ . '/update_telemetry.php';

//when only plugins had to be updated, there is nothing to tell about Galette
if ($core['report'] !== [] || $plugins['plugins'] !== []) {
    ?>
        <div class="update-details">
    <?php
    if ($core['report'] !== []) {
        echo $install->getReportDetails($release, $core['report']);
    }
    foreach ($plugins['plugins'] as $plugin) {
        echo $install->getReportDetails(htmlspecialchars($plugin['name']), $plugin['report']);
    }
    ?>
        </div>
    <?php
}

?>
        <div class="installer-actions">
            <div>
                <a href="<?php echo GALETTE_BASE_PATH; ?>" class="ui right labeled primary icon button"><i class="home icon" aria-hidden="true"></i> <?php echo _T("Homepage"); ?></a>
            </div>
        </div>
