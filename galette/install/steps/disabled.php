<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\I18n;
use Galette\Core\Install as GaletteInstall;

/**
 * @var GaletteInstall $install
 * @var I18n $i18n
 */

//Data path can be moved out of Galette directory; only the file name is
//displayed - this page is public, it must not disclose server paths.
$displayed_file = '<code>' . htmlentities(
    basename($install->getEnableInstallFilePath())
) . '</code>';

?>
    <div class="ui orange message">
        <p><?php echo _T("For security reasons, Galette installer is disabled by default."); ?></p>
        <p>
<?php
//TRANS: %1$s is the name of the file to create
echo sprintf(
    _T('To enable installer, create the empty %1$s file in Galette data directory, then reload this page:'),
    $displayed_file
);
?>
        </p>
    </div>

    <div class="installer-actions">
        <div>
            <a href="installer.php" class="ui right labeled primary icon button"><i class="sync alt icon" aria-hidden="true"></i> <?php echo _T("I have created the file, reload"); ?></a>
        </div>
        <div>
            <a href="<?php echo GALETTE_BASE_PATH; ?>" class="ui labeled icon button"><i class="home icon" aria-hidden="true"></i> <?php echo _T("Homepage"); ?></a>
        </div>
    </div>
