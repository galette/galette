<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\InstallWizard;
use Galette\Core\Themes;
use Galette\Core\UpdateWizard;

use function Safe\json_encode;

/**
 * Telemetry, once Galette is installed or updated: it is sent on its own from the first page
 * Galette serves, unless it is refused, here or from the preferences
 *
 * @param InstallWizard|UpdateWizard $wizard           Wizard
 * @param ?string                    $registration_url Address of the page to register, null not to offer it
 */
return static function (InstallWizard|UpdateWizard $wizard, ?string $registration_url = null): void {
    $telemetry_refused = $wizard->getState()['telemetry_refused'] ?? null;
    //nothing to tell on an instance that sends telemetry already, nor on one that refused it earlier
    $pending = $telemetry_refused !== true && $wizard->isTelemetryPending();
    if ($telemetry_refused !== true && !$pending && $registration_url === null) {
        return;
    }

    $theme = Themes::resolve(Themes::DEFAULT);
    if ($registration_url !== null) {
        echo '<div class="telemetry-panels">';
    }
    if ($telemetry_refused === true) {
        ?>
        <section class="telemetry-panel" id="telemetry" role="status">
            <img src="./<?php echo Themes::assetUrl('images/telemetry.svg', $theme); ?>" alt="" width="104" height="104"/>
            <div>
                <h2><?php echo _T("Telemetry is disabled."); ?></h2>
            </div>
        </section>
        <?php
    } elseif ($pending) {
        $telemetry_infos = $wizard->getTelemetryInfos();
        ?>
        <section class="telemetry-panel" id="telemetry">
            <img src="./<?php echo Themes::assetUrl('images/telemetry.svg', $theme); ?>" alt="" width="104" height="104"/>
            <div>
                <h2><?php echo _T("Help us know about you!"); ?></h2>
                <p><?php echo _T("A few anonymous figures are sent every week."); ?></p>
        <?php
        if ($telemetry_refused === false) {
            echo '<p class="ui red message" role="alert">' . _T("An error occurred :(") . '</p>';
        }
        ?>
                <div class="actions">
                    <button type="button" class="ui labeled icon button" id="show_telemetry" aria-haspopup="dialog"><i class="info circle icon" aria-hidden="true"></i> <?php echo _T("What will be sent?"); ?></button>
                    <small><?php echo _T("To know more, or to disable it."); ?></small>
                </div>
                <dialog id="telemetry_infos" class="telemetry-infos" aria-labelledby="telemetry_infos_title">
                    <h2 id="telemetry_infos_title"><?php echo _T("What will be sent?"); ?></h2>
                    <ul>
                        <li><?php echo _T("The version of Galette, its plugins and its language"); ?></li>
                        <li><?php echo _T("The features you use, and rough figures: a range for the count of members, never the exact one"); ?></li>
                        <li><?php echo _T("What Galette runs on: system, web server, PHP and database"); ?></li>
                        <li><?php echo _T("A random identifier, not to count you twice"); ?></li>
                    </ul>
                    <p><?php echo _T("Nothing about your organization or its members. Figures are sent every week."); ?></p>
        <?php
        if ($telemetry_infos !== null) {
            ?>
                    <details>
                        <summary><?php echo _T("Raw data"); ?></summary>
                        <pre tabindex="0" dir="ltr"><?php echo htmlspecialchars(json_encode($telemetry_infos, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?></pre>
                    </details>
            <?php
        }
        ?>
                    <form action="installer.php#telemetry" method="post" class="actions">
                        <button type="submit" name="refuse_telemetry" value="1" class="ui button" id="refuse_telemetry"><?php echo _T("Do not send"); ?></button>
                        <button type="button" class="ui button" id="hide_telemetry"><?php echo _T("Close"); ?></button>
                    </form>
                </dialog>
                <script type="text/javascript">
                    (function() {
                        var _dialog = document.getElementById('telemetry_infos');
                        document.getElementById('show_telemetry').addEventListener('click', function() {
                            _dialog.showModal();
                        });
                        document.getElementById('hide_telemetry').addEventListener('click', function() {
                            _dialog.close();
                        });
                        //outside of the dialog
                        _dialog.addEventListener('click', function(event) {
                            if (event.target === _dialog) {
                                _dialog.close();
                            }
                        });
                    })();
                </script>
            </div>
        </section>
        <?php
    }
    if ($registration_url !== null) {
        ?>
        <section class="telemetry-panel" aria-labelledby="register_title">
            <img src="./<?php echo Themes::assetUrl('images/registration.svg', $theme); ?>" alt="" width="104" height="104"/>
            <div>
                <h2 id="register_title"><?php echo _T("Tell us who you are!"); ?></h2>
                <p><?php echo _T("Register your organization as a Galette user"); ?></p>
                <div class="actions">
                    <a class="ui blue labeled icon button" href="<?php echo htmlspecialchars($registration_url); ?>" id="register" target="_blank" rel="noopener"><i class="id card icon" aria-hidden="true"></i> <?php echo _T("Register"); ?></a>
                </div>
            </div>
        </section>
        </div>
        <?php
    }
};
