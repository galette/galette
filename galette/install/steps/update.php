<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Before the update: what is to be updated, and what prevents it
 *
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\I18n $i18n
 * @var \Galette\Core\UpdateWizard $wizard
 */

$plan = $wizard->getPlan();
$ready = $wizard->isReady();
$direction = $i18n->isRtl() ? 'left' : 'right';

$requirements = $wizard->getFailedRequirements();
if ($requirements !== null) {
    include __DIR__ . '/requirements.php';
}

if ($wizard->getConnectionError() !== null) {
    ?>
        <div class="ui red message">
            <div class="header"><?php echo _T("Unable to connect to the database"); ?></div>
            <p><?php echo htmlspecialchars($wizard->getConnectionError()); ?></p>
        </div>
    <?php
}

if ($wizard->getFailedPermissions() !== []) {
    ?>
        <p class="ui red message"><?php echo _T("GALETTE hasn't got enough permissions on the database to continue the update."); ?></p>
    <?php
    echo $install->getReportChecklist(_T("Permissions on the base"), $wizard->getFailedPermissions());
}

if ($wizard->isInterrupted()) {
    echo '<p class="ui orange message">'
        . _T("The update has been interrupted. Start it again: it goes on from where it stopped.") . '</p>';
}

if ($plan !== null) {
    if ($plan['refusal'] !== null) {
        echo '<p class="ui red message">' . htmlspecialchars($plan['refusal']) . '</p>';
    } elseif ($plan['up_to_date']) {
        echo '<p class="ui green message">'
            . sprintf(
                //TRANS: %1$s is Galette version
                _T('The database is the one of Galette %1$s: there is nothing to update for Galette itself.'),
                '<bdi dir="ltr">' . htmlspecialchars($plan['to']) . '</bdi>'
            ) . '</p>';
    } else {
        ?>
        <p><?php echo _T("Your data and settings are kept. Nothing is changed until you start the update."); ?></p>
        <dl class="update-versions">
            <div>
                <dt><?php echo _T("Installed version"); ?></dt>
                <dd><?php echo $plan['from'] === null ? _T("Unknown") : '<bdi dir="ltr">' . htmlspecialchars($plan['from']) . '</bdi>'; ?></dd>
            </div>
            <i class="arrow <?php echo $direction; ?> icon" aria-hidden="true"></i>
            <div>
                <dt><?php echo _T("New version"); ?></dt>
                <dd><bdi dir="ltr"><?php echo htmlspecialchars($plan['to']); ?></bdi></dd>
            </div>
        </dl>
        <?php
    }

    if ($plan['refusal'] === null && $plan['plugins'] !== []) {
        ?>
        <h2><?php echo _T("Plugins to update"); ?></h2>
        <ul class="update-plugins">
        <?php
        foreach ($plan['plugins'] as $plugin) {
            echo '<li>' . htmlspecialchars($plugin['name']) . '</li>';
        }
        ?>
        </ul>
        <?php
    }

    if ($plan['refusal'] === null && $plan['incompatible'] !== []) {
        ?>
        <div class="ui orange message">
            <div class="header"><?php echo _T("Incompatible plugins"); ?></div>
            <p><?php echo _T("They will be disabled until you install a version that works with this version of Galette. Their data are kept."); ?></p>
            <ul>
        <?php
        foreach ($plan['incompatible'] as $name) {
            echo '<li>' . htmlspecialchars($name) . '</li>';
        }
        ?>
            </ul>
        </div>
        <?php
    }

    if ($plan['refusal'] === null && $plan['integrated'] !== []) {
        ?>
        <div class="ui blue message">
            <div class="header"><?php echo _T("Plugins that are now part of Galette"); ?></div>
            <p><?php echo _T("Once the update is done, you can remove their directories."); ?></p>
            <ul>
        <?php
        foreach ($plan['integrated'] as $name) {
            echo '<li>' . htmlspecialchars($name) . '</li>';
        }
        ?>
            </ul>
        </div>
        <?php
    }
}

if ($ready) {
    ?>
        <div class="ui orange message">
            <div class="header"><?php echo _T("Back up your database and your files first"); ?></div>
            <p><?php echo _T("The update cannot be undone: a backup is the only way to go back to the installed version."); ?></p>
        </div>
    <?php
}
?>
    <form action="installer.php" method="post" class="ui form update-form">
        <div class="installer-actions">
            <div>
<?php
if ($ready) {
    ?>
                <input type="hidden" name="update_ok" value="1"/>
                <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $direction; ?> icon" aria-hidden="true"></i> <?php echo $plan !== null && $plan['from'] === null ? _T("Next step") : _T("Update"); ?></button>
    <?php
} elseif ($plan !== null && $plan['refusal'] === null && !$wizard->hasUpdates() && $requirements === null) {
    ?>
                <a href="<?php echo GALETTE_BASE_PATH; ?>" class="ui right labeled primary icon button"><i class="home icon" aria-hidden="true"></i> <?php echo _T("Homepage"); ?></a>
    <?php
} else {
    ?>
                <button type="submit" class="ui right labeled primary icon button"><i class="sync alt icon" aria-hidden="true"></i> <?php echo _T("Retry"); ?></button>
    <?php
}
?>
            </div>
        </div>
    </form>
<?php
if ($ready && $plan !== null && $plan['from'] !== null) {
    include __DIR__ . '/update_wait.php';
}
