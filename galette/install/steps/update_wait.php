<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Cover the page while the update is running, that may be long
 *
 * @var \Galette\Core\Install $install
 * @var \Galette\Core\UpdateWizard $wizard
 */

$wait_state = $wizard->getState();
$core_done = $wait_state['core']['success'] ?? false;
//Galette has just been updated, plugins are going to be
$is_going_on = $core_done && !isset($wait_state['plugins']);
$plugins_only = !$is_going_on && ($core_done || ($wizard->getPlan()['up_to_date'] ?? false));
?>
    <dialog id="update_wait" class="update-wait" closedby="none" aria-labelledby="update_wait_title" tabindex="-1">
        <h2 id="update_wait_title"><?php echo _T("Update in progress"); ?></h2>
        <ul>
<?php
if (!$plugins_only) {
    ?>
            <li<?php echo $core_done ? '' : ' class="current"'; ?>>
                <?php echo $core_done ? $install->getValidationImage(arg: true) : '<span class="ui active small inline loader" aria-hidden="true"></span>'; ?>
                Galette
            </li>
    <?php
}
$is_current = $plugins_only || $is_going_on;
?>
            <li<?php echo $is_current ? ' class="current"' : ''; ?>>
                <?php echo $is_current ? '<span class="ui active small inline loader" aria-hidden="true"></span>' : '<i class="outline circle icon" aria-hidden="true"></i>'; ?>
                <?php echo _T("Plugins"); ?>
            </li>
        </ul>
        <p><?php echo _T("It may take a few minutes. Do not close this page, the result will be displayed."); ?></p>
    </dialog>
    <script type="text/javascript">
        (function() {
            var _dialog = document.getElementById('update_wait');
            //it cannot be closed: the update goes on anyway
            _dialog.addEventListener('cancel', function(event) {
                event.preventDefault();
            });
            document.querySelectorAll('.update-form').forEach(function(form) {
                form.addEventListener('submit', function(event) {
                    if (!_dialog.open && !(event.submitter && event.submitter.name === 'stepback_btn')) {
                        _dialog.showModal();
                    }
                });
            });
            //page may be displayed again as it was left, from the browser history
            window.addEventListener('pageshow', function(event) {
                if (event.persisted) {
                    window.location.reload();
                }
            });
<?php
if ($is_going_on) {
    ?>
            //sent on its own, once the page is displayed; the button is only there in case it is not
            _dialog.showModal();
            window.addEventListener('load', function() {
                document.getElementById('update_plugins').submit();
            });
    <?php
}
?>
        })();
    </script>
