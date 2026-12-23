<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

?>
<?php
$php_ok = true;
$class = 'install-';
$files_perms_class = '';

/**
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\I18n $i18n
 */

// check required PHP version...
if (version_compare(PHP_VERSION, GALETTE_PHP_MIN, '<')) {
    $php_ok = false;
}

// check date settings
$date_ok = false;
try {
    new \Safe\DateTime();
    $date_ok = true;
} catch (\Exception) { // @phpstan-ignore catch.neverThrown (can be thrown depending on PHP configuration)
    //do nothing
}

// check PHP modules
$cm = new Galette\Core\CheckModules();
$modules_ok = $cm->isValid();

// check file permissions
$perms_ok = true;
$files_need_rw = [
    _T("Photos")            => GALETTE_PHOTOS_PATH,
    //versioned cache directory is created at runtime; check its parent if it does not exist yet
    _T("Cache")             => file_exists(GALETTE_CACHE_DIR) ? GALETTE_CACHE_DIR : dirname(GALETTE_CACHE_DIR),
    _T("Temporary images")  => GALETTE_TEMPIMAGES_PATH,
    _T("Configuration")     => GALETTE_CONFIG_PATH,
    _T("Exports")           => GALETTE_EXPORTS_PATH,
    _T("Imports")           => GALETTE_IMPORTS_PATH,
    _T("Logs")              => GALETTE_LOGS_PATH,
    _T("Attachments")       => GALETTE_ATTACHMENTS_PATH,
    _T("Files")             => GALETTE_FILES_PATH,
    _T("Documents")         => GALETTE_DOCUMENTS_PATH,
    _T("Plugins data")      => GALETTE_PLUGINS_DATA_PATH
];

$files_perms_class = $class . 'ok';

$files_status = [];
foreach ($files_need_rw as $label => $file) {
    $files_status[$label] = [
        'path'      => $file,
        'exists'    => file_exists($file),
        'writable'  => is_writable($file)
    ];
    if (!$files_status[$label]['writable']) {
        $perms_ok = false;
    }
}
// encryption key, created here: secrets are never stored in clear
$secret_box = \Galette\Core\SecretBox::fromConfig();
$key_ok = $perms_ok && $secret_box->isAvailable();
//displayed paths are directories ones, they end with a separator
$key_path = fn(bool $full = false): string => htmlspecialchars(
    $install->getDisplayPath(dirname($secret_box->getKeyFile()), full: $full) . basename($secret_box->getKeyFile())
);
?>
<?php
if ($install->isUpgrade()) {
    echo '<p>' . _T("Galette is already installed here: it will be updated, and your data and settings kept.")
        . '<br/>' . _T("The database is not changed until you confirm the update, on next step.") . '</p>';
} else {
    echo '<h2>' . _T("Welcome to the Galette Install!") . '</h2>';
}
?>
<?php
if ($perms_ok && $key_ok && $modules_ok && $php_ok && $date_ok) { //@phpstan-ignore booleanAnd.rightAlwaysTrue
    echo '<p class="ui green message">' . _T("Galette requirements are met :)") . '</p>';
}

if (!$date_ok) { // @phpstan-ignore booleanNot.alwaysFalse
    echo '<p class="ui red message">' . _T("Your PHP date settings are not correct. Maybe you've missed the timezone settings that is mandatory since PHP 5.3?") . '</p>';
}
?>
<?php
$php_checks = [
    [
        'message' => _T("PHP version") . ' (' . PHP_VERSION . ' >= ' . GALETTE_PHP_MIN . ')',
        'res' => $php_ok
    ],
    [
        'message' => _T("Date settings"),
        'res' => $date_ok
    ]
];
echo $install->getChecklist(
    title: 'PHP',
    items: $install->getReportItems($php_checks),
    passed: (int)$php_ok + (int)$date_ok,
    total: count($php_checks)
);

if (!$modules_ok) {
    echo '<p class="ui red message">' . _T("Some PHP modules are missing. Please install them or contact your support.<br/>More information on required modules may be found in the documentation.") . '</p>';
}
$modules_count = count($cm->getGoods());
echo $install->getChecklist(
    title: _T("PHP Modules"),
    items: $cm->toHtml(),
    passed: $modules_count,
    total: $modules_count + count($cm->getMissings())
);

//paths are formatted, items cannot come from a report
$files_items = '';
foreach ($files_status as $label => $status) {
    $files_items .= '<li><span>' . $label . '<code>' . htmlspecialchars($install->getDisplayPath($status['path'])) . '</code></span>'
        . '<span>' . $install->getValidationImage($status['writable']) . '</span></li>';
}
$files_items .= '<li><span>' . _T("Encryption key") . '<code>' . $key_path() . '</code></span>'
    . '<span>' . $install->getValidationImage($key_ok) . '</span></li>';
echo $install->getChecklist(
    title: _T("Files permissions"),
    items: $files_items,
    passed: count(array_filter(array_column($files_status, 'writable'))) + (int)$key_ok,
    total: count($files_status) + 1
);

if ($perms_ok && !$key_ok) {
    $key_message = sprintf(
        //TRANS: %1$s is the path of the encryption key file
        _T('Encryption key %1$s is not valid. Restore it from a backup; or remove it for a new one to be created, the secrets it encrypted (such as the SMTP password) will then have to be entered again.'),
        '<code>' . $key_path(full: true) . '</code>'
    );
    echo '<p class="ui red message">' . $key_message . '</p>';
}
?>
<?php
if (!$perms_ok) {
    ?>
        <article id="files_perms" class="ui orange message <?php echo $files_perms_class; ?>">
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
    foreach ($files_status as $status) {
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
    <div class="installer-actions">
        <div>
    <?php
    if (!$perms_ok || !$key_ok || !$modules_ok || !$php_ok || !$date_ok) { //@phpstan-ignore booleanNot.alwaysFalse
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
