<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

define('GALETTE_ROOT', __DIR__ . '/../'); //@phpstan-ignore theCodingMachineSafe.function
require_once GALETTE_ROOT . 'includes/sys_config/versions.inc.php';
require_once GALETTE_ROOT . 'includes/sys_config/paths.inc.php';

$phpok = !version_compare(PHP_VERSION, GALETTE_PHP_MIN, '<');
//PHP version is only displayed when it is not supported: this page is public
$php_message = '';
if (!$phpok) {
    $php_message = sprintf('%s (%s minimum required)', PHP_VERSION, GALETTE_PHP_MIN);
} else {
    require_once GALETTE_ROOT . '/vendor/autoload.php';
    $cm = new Galette\Core\CheckModules(do: false);
    $cm->doCheck(translated: false); //do not load with translations!
}

$compat_ok = $phpok
        && isset($cm) //@phpstan-ignore isset.variable
        && $cm->isValid();

//Themes::resolve(Themes::DEFAULT) cannot be loaded by an unsupported PHP version. The manifest it
//also accepts is not enough here: this page links the stylesheet without falling back to the base one
$theme = file_exists(__DIR__ . '/themes/biscuit/ui/semantic.min.css') ? 'biscuit' : 'classic';

?>
<!DOCTYPE html>
<html lang="en">
    <head>
        <title>Galette compatibility tests</title>
        <link rel="stylesheet" type="text/css" href="./assets/css/galette-main.bundle.min.css" />
        <link rel="stylesheet" type="text/css" href="./themes/<?php echo $theme; ?>/ui/semantic.min.css" />
        <link rel="shortcut icon" href="./themes/<?php echo $theme; ?>/images/favicon.png" />
    </head>
    <body class="pushable">
        <div class="pusher">
            <main id="main" class="ui container">
                <div class="ui basic segment">
                    <div class="ui basic center aligned fitted segment">
                        <img class="icon" width="200" alt="" src="./themes/<?php echo $theme; ?>/images/galette.webp"/>
                    </div>
                    <h1 class="ui block center aligned header">Compatibility tests</h1>
                    <div class="ui segment">
                        <div class="text ui container">
                            <?php echo $compat_ok ? '<p class="ui green center aligned message">Everything is OK :)</p>' : '<p class="ui red center aligned message">Something is wrong :(</p>'; ?>
                            <ul class="leaders">
                                <li>
                                    <span>PHP <strong class="<?php echo ($phpok) ? 'Ok' : 'Missing';?>"><?php echo $php_message; ?></strong></span>
                                    <span><i class="ui <?php echo ($phpok) ? 'green check' : 'red times'; ?> icon"></i></span>
                                </li>
                <?php
                if (isset($cm)) {
                    echo $cm->toHtml(false);
                } ?>
                            </ul>
                <?php
                if ($phpok && isset($cm) && $cm->isValid()) { //@phpstan-ignore isset.variable
                    echo '<p class="ui center aligned message">You can now <a href="./installer.php">install Galette</a></p>';
                } ?>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </body>
</html>
