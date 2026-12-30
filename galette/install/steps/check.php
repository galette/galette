<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Requirements;

/**
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\I18n $i18n
 */

$requirements = new Requirements();

echo '<h2>' . _T("Welcome to the Galette Install!") . '</h2>';
if ($requirements->areMet()) {
    echo '<p class="ui green message">' . _T("Galette requirements are met :)") . '</p>';
}

include __DIR__ . '/requirements.php';
?>
    <div class="installer-actions">
        <div>
    <?php
    if (!$requirements->areMet()) {
        ?>
        <form action="installer.php" method="post" class="ui form">
            <button type="submit" class="ui right labeled primary icon button"><i class="sync alt icon" aria-hidden="true"></i> <?php echo _T("Retry"); ?></button>
        </form>
        <?php
    } else {
        ?>
        <form action="installer.php" method="POST" class="ui form">
            <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i> <?php echo _T("Next step"); ?></button>
            <input type="hidden" name="install_permsok" value="1"/>
        </form>
        <?php
    } ?>
        </div>
    </div>
