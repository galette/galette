<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Details of requirements checks
 *
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\Requirements $requirements
 */

$modules = $requirements->getModules();
//displayed paths are directories ones, they end with a separator
$key_path = fn(bool $full = false): string => htmlspecialchars(
    $install->getDisplayPath(dirname($requirements->getKeyFile()), full: $full) . basename($requirements->getKeyFile())
);

if (!$requirements->isDateOk()) {
    echo '<p class="ui red message">' . _T("Your PHP date settings are not correct. Maybe you've missed the timezone settings that is mandatory since PHP 5.3?") . '</p>';
}

$php_checks = [
    [
        'message' => _T("PHP version") . ' (' . PHP_VERSION . ' >= ' . GALETTE_PHP_MIN . ')',
        'res' => $requirements->isPhpOk()
    ],
    [
        'message' => _T("Date settings"),
        'res' => $requirements->isDateOk()
    ]
];
echo $install->getChecklist(
    title: 'PHP',
    items: $install->getReportItems($php_checks),
    passed: (int)$requirements->isPhpOk() + (int)$requirements->isDateOk(),
    total: count($php_checks)
);

if (!$modules->isValid()) {
    echo '<p class="ui red message">' . _T("Some PHP modules are missing. Please install them or contact your support.<br/>More information on required modules may be found in the documentation.") . '</p>';
}
$modules_count = count($modules->getGoods());
echo $install->getChecklist(
    title: _T("PHP Modules"),
    items: $modules->toHtml(),
    passed: $modules_count,
    total: $modules_count + count($modules->getMissings())
);

//paths are formatted, items cannot come from a report
$files_items = '';
foreach ($requirements->getFiles() as $label => $status) {
    $files_items .= '<li><span>' . $label . '<code>' . htmlspecialchars($install->getDisplayPath($status['path'])) . '</code></span>'
        . '<span>' . $install->getValidationImage($status['writable']) . '</span></li>';
}
$files_items .= '<li><span>' . _T("Encryption key") . '<code>' . $key_path() . '</code></span>'
    . '<span>' . $install->getValidationImage($requirements->isKeyOk()) . '</span></li>';
echo $install->getChecklist(
    title: _T("Files permissions"),
    items: $files_items,
    passed: count(array_filter(array_column($requirements->getFiles(), 'writable'))) + (int)$requirements->isKeyOk(),
    total: count($requirements->getFiles()) + 1
);

if ($requirements->areFilesOk() && !$requirements->isKeyOk()) {
    $key_message = sprintf(
        //TRANS: %1$s is the path of the encryption key file
        _T('Encryption key %1$s is not valid. Restore it from a backup; or remove it for a new one to be created, the secrets it encrypted (such as the SMTP password) will then have to be entered again.'),
        '<code>' . $key_path(full: true) . '</code>'
    );
    echo '<p class="ui red message">' . $key_message . '</p>';
}

if (!$requirements->areFilesOk()) {
    ?>
        <article id="files_perms" class="ui orange message">
            <p class="ui small header"><?php echo _T("Files permissions are not OK!"); ?></p>
            <p>
    <?php
    if ($install->isInstall()) {
        echo _T("To work as excpected, Galette needs write permission on files listed above.");
    } elseif ($install->isUpgrade()) {
        echo _T("In order to be updated, Galette needs write permission on files listed above.");
    }
    ?>
            </p>
            <ul>
    <?php
    foreach ($requirements->getFiles() as $status) {
        if ($status['writable']) {
            continue;
        }
        $full_path = '<code>' . htmlspecialchars($install->getDisplayPath($status['path'], full: true)) . '</code>';
        if (!$status['exists']) {
            //TRANS: %1$s is the directory path
            $reason = _T('%1$s does not exist');
        } else {
            //TRANS: %1$s is the directory path
            $reason = _T('%1$s is not writable');
        }
        ?>
                <li><?php echo sprintf($reason, $full_path); ?></li>
        <?php
    }
    ?>
            </ul>
            <p><?php echo _T("Under UNIX/Linux, you can give the permissions using those commands"); ?><br />
                <code>chown <em><?php echo _T("apache_user"); ?></em> <em><?php echo _T("file_name"); ?></em><br />chmod 700 <em><?php echo _T("directory_name"); ?></em></code>
            </p>
            <p><?php echo _T("Under Windows, check these directories are not in Read-Only mode in their property panel."); ?></p>
        </article>
    <?php
}
?>
