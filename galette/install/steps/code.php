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
    <form action="installer.php" method="post" class="ui form">
<?php
if ($install->getEnableCode() === null) {
    ?>
        <p class="ui orange message">
    <?php
    //TRANS: %1$s is the name of the file
    echo sprintf(_T('Galette is unable to write a code in the %1$s file.'), $displayed_file);
    ?>
        </p>
    <?php
}
?>
        <p>
<?php
//TRANS: %1$s is the name of the file
echo sprintf(
    _T('To go on, enter the code written in the %1$s file of Galette data directory.'),
    $displayed_file
);
?>
        </p>
        <p>
<?php
//TRANS: %1$s is a number of characters
echo sprintf(
    _T('If you cannot read it, replace it with a code of your own, at least %1$s characters long.'),
    (string)GaletteInstall::ENABLE_CODE_MIN_LENGTH
);
?>
        </p>
        <div class="field required">
            <label for="install_code"><?php echo _T("Installation code"); ?></label>
            <input type="text" name="install_code" id="install_code" autocomplete="off" autocapitalize="none" spellcheck="false" required/>
        </div>

        <div class="ui section divider"></div>

        <div class="ui mobile reversed tablet reversed computer reversed equal width grid">
            <div class="right aligned column">
                <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i> <?php echo _T("Next step"); ?></button>
            </div>
            <div class="left aligned column">
                <a href="<?php echo GALETTE_BASE_PATH; ?>" class="ui labeled icon button"><i class="home icon" aria-hidden="true"></i> <?php echo _T("Homepage"); ?></a>
            </div>
        </div>
    </form>
