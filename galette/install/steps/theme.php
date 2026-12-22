<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Themes;

/**
 * @var \Galette\Core\I18n $i18n
 */

$selected = Themes::resolve(Themes::DEFAULT);
?>
<form action="installer.php" method="post" class="ui form">
    <h2 id="install_theme_label"><?php echo _T("Choose the theme of Galette"); ?></h2>
    <p><?php echo _T("It applies to everyone, public pages included, and can be changed later from the settings."); ?></p>
    <div class="ui two stackable cards" role="radiogroup" aria-labelledby="install_theme_label">
<?php
foreach (Themes::getList() as $theme => $name) {
    $theme = (string)$theme;
    ?>
        <div class="card">
    <?php
    if (Themes::hasAsset(Themes::PREVIEW, $theme, fallback: false)) {
        ?>
            <label class="image" for="install_theme_<?php echo $theme; ?>">
                <img src="./<?php echo Themes::assetUrl(Themes::PREVIEW, $theme, fallback: false); ?>" alt="<?php echo htmlspecialchars($name); ?>"/>
            </label>
        <?php
    }
    ?>
            <div class="content">
                <div class="ui radio checkbox">
                    <input type="radio" name="install_theme" id="install_theme_<?php echo $theme; ?>" value="<?php echo $theme; ?>" aria-labelledby="install_theme_<?php echo $theme; ?>_name"<?php echo $theme === $selected ? ' checked="checked"' : ''; ?>/>
                    <label for="install_theme_<?php echo $theme; ?>" id="install_theme_<?php echo $theme; ?>_name"><?php echo htmlspecialchars($name); ?></label>
                </div>
            </div>
        </div>
    <?php
}
?>
    </div>

    <div class="ui section divider"></div>

    <div class="ui equal width grid">
        <div class="right aligned column">
            <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i> <?php echo _T("Next step"); ?></button>
        </div>
    </div>
</form>
