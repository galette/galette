<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Install as GaletteInstall;
use Galette\Core\Db as GaletteDb;

/**
 * @var GaletteInstall $install
 * @var GaletteDb $zdb
 * @var \Galette\Core\I18n $i18n
 */

$versions = array_keys($install->getScripts());
if ($versions !== []) {
    //migrations follow the last script
    $versions[] = GALETTE_DB_VERSION;
}
$current = $install->getCurrentVersion($zdb);
$last = '0.00';
?>
    <form action="installer.php" method="post" class="ui form update-form">
        <p class="ui blue message"><?php echo _T("Select your previous Galette version below, and then click next."); ?></p>
<?php
if (count($versions) == 0) {
    ?>
        <p class="ui red message"><?php echo _T("No update script found!"); ?></p>
    <?php
} else {
    if ($current !== false) {
        ?>
            <p class="ui orange message"><?php echo _T("Previous version is older than 0.7. <strong>Make sure you select the right version</strong>."); ?></p>
        <?php
    }
    ?>
        <h2><?php echo _T("Your current Galette version is..."); ?></h2>

        <ul class="leaders">
    <?php
    $is_current = false;
    $i = 0;
    foreach ($versions as $version) {
        $version = (float)$version;
        $previous = $versions[$i - 1] ?? null;
        ?>
            <li>
        <?php
        if ($is_current) {
            echo '<strong>';
        }
        ?>
                <span>
        <?php
        if ($last === '0.00') {
            $label = sprintf(
                //TRANS: parameter is the version
                _T('older than %1$s'),
                number_format($version, 2)
            );
            $title = "< $version";
        } elseif ($i == count($versions) - 1) {
            $label = $last;
            $title = "= $version";
        } elseif ($last != number_format($version - 0.01, 2)) {
            $label = _T("comprised between") . " "
                . $previous . " " . _T("and") . " " . $version;
            $title = ">= $previous & < $version";
        } else {
            $label = $previous;
            $title = "= $previous";
        }
        $last = $version;
        ?>
                <label for="upgrade-<?php echo $version; ?>" class="tooltip" title="<?php echo $title; ?>"><?php echo $label; ?></label>
                </span>
                <span class="ui radio checkbox">
                    <input type="radio" name="previous_version" value="<?php echo $previous ?? 0; ?>" id="upgrade-<?php echo $version; ?>"<?php echo $is_current ? ' checked="checked"' : ''; ?> required/>
                </span>
        <?php
        if ($is_current) {
            echo '</strong>';
        }
        $is_current = $current == $version;
        ?>

            </li>
        <?php
        ++$i;
    }
    ?>
        </ul>
    <?php
}
?>
        <div class="installer-actions">
            <div>
<?php
if ($versions !== []) {
    ?>
                <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i> <?php echo _T("Update"); ?></button>
    <?php
}
?>
            </div>
            <div>
                <button type="submit" id="btnback" name="stepback_btn" formnovalidate class="ui labeled icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'right' : 'left'; ?> icon" aria-hidden="true"></i> <?php echo _T("Back"); ?></button>
            </div>
        </div>
    </form>
<?php
include __DIR__ . '/update_wait.php';
