<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Install;

/**
 * Cover the page once a form that takes time has been sent: those with "wait-form" class
 *
 * @param Install                                                    $install Installer
 * @param string                                                     $title   Dialog title
 * @param list<array{label: string, state: 'done'|'current'|'next'}> $steps   What is being done
 */
return static function (Install $install, string $title, array $steps): void {
    ?>
    <dialog id="installer_wait" class="update-wait" closedby="none" aria-labelledby="installer_wait_title" tabindex="-1">
        <h2 id="installer_wait_title"><?php echo $title; ?></h2>
        <ul>
    <?php
    foreach ($steps as $step) {
        ?>
            <li<?php echo $step['state'] === 'current' ? ' class="current"' : ''; ?>>
                <?php
                echo match ($step['state']) {
                    'done' => $install->getValidationImage(arg: true),
                    'current' => '<span class="ui active small inline loader" aria-hidden="true"></span>',
                    default => '<i class="outline circle icon" aria-hidden="true"></i>'
                };
        ?>
                <?php echo $step['label']; ?>
            </li>
        <?php
    }
    ?>
        </ul>
        <p><?php echo _T("It may take a few minutes. Do not close this page, the result will be displayed."); ?></p>
    </dialog>
    <script type="text/javascript">
        (function() {
            var _dialog = document.getElementById('installer_wait');
            //it cannot be closed: what has been started goes on anyway
            _dialog.addEventListener('cancel', function(event) {
                event.preventDefault();
            });
            //from the document: a form may prevent its own submission
            document.addEventListener('submit', function(event) {
                if (
                    !event.defaultPrevented
                    && event.target.matches('.wait-form')
                    && !_dialog.open
                    && !(event.submitter && event.submitter.name === 'stepback_btn')
                ) {
                    _dialog.showModal();
                }
            });
            //page may be displayed again as it was left, from the browser history
            window.addEventListener('pageshow', function(event) {
                if (event.persisted) {
                    window.location.reload();
                }
            });
        })();
    </script>
    <?php
};
