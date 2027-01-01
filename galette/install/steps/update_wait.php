<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * What is displayed while the update is running
 *
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\UpdateWizard $wizard
 */

$wait_state = $wizard->getState();
$core_done = $wait_state['core']['success'] ?? false;
//Galette has just been updated, plugins are going to be
$is_going_on = $core_done && !isset($wait_state['plugins']);
$plugins_only = !$is_going_on && ($core_done || ($wizard->getPlan()['up_to_date'] ?? false));

$wait_steps = [];
if (!$plugins_only) {
    $wait_steps[] = ['label' => 'Galette', 'state' => $core_done ? 'done' : 'current'];
}
$wait_steps[] = ['label' => _T("Plugins"), 'state' => $plugins_only || $is_going_on ? 'current' : 'next'];
(require __DIR__ . '/wait.php')($install, _T("Update in progress"), $wait_steps);

if ($is_going_on) {
    ?>
    <script type="text/javascript">
        //sent on its own, once the page is displayed; the button is only there in case it is not
        document.getElementById('installer_wait').showModal();
        window.addEventListener('load', function() {
            document.getElementById('update_plugins').submit();
        });
    </script>
    <?php
}
