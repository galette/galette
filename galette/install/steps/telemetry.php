<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\InstallWizard;
use Galette\Core\Themes;
use Galette\Core\UpdateWizard;

use function Safe\json_encode;

/**
 * Telemetry, once Galette is installed or updated: nothing is sent unless it is asked for
 *
 * @param InstallWizard|UpdateWizard $wizard           Wizard
 * @param ?string                    $registration_url Address of the page to register, null not to offer it
 */
return static function (InstallWizard|UpdateWizard $wizard, ?string $registration_url = null): void {
    $telemetry_sent = $wizard->getState()['telemetry'] ?? null;
    $theme = Themes::resolve(Themes::DEFAULT);
    if ($registration_url !== null) {
        echo '<div class="telemetry-panels">';
    }
    ?>
        <section class="telemetry-panel" id="telemetry"<?php echo $telemetry_sent ? ' role="status"' : ''; ?>>
            <img src="./<?php echo Themes::assetUrl('images/telemetry.svg', $theme); ?>" alt="" width="104" height="104"/>
            <div>
    <?php
    if ($telemetry_sent) {
        echo '<h2>' . _T("Telemetry information has been sent. Thank you!") . '</h2>';
    } else {
        $telemetry_infos = $wizard->getTelemetryInfos();
        ?>
                <h2><?php echo _T("Help us know about you!"); ?></h2>
                <p><?php echo _T("A few anonymous figures, in one click."); ?></p>
        <?php
        if ($telemetry_sent === false) {
            echo '<p class="ui red message" role="alert">' . _T("An error occurred sending telemetry information :(") . '</p>';
        }
        ?>
                <form action="installer.php#telemetry" method="post" id="send_telemetry" class="actions">
                    <input type="hidden" name="send_telemetry" value="1"/>
                    <button type="submit" class="ui blue labeled icon button"><i class="paper plane icon" aria-hidden="true"></i> <?php echo _T("Send"); ?></button>
                    <button type="button" class="more" id="show_telemetry" aria-haspopup="dialog"><?php echo _T("What will be sent?"); ?></button>
                </form>
                <dialog id="telemetry_infos" class="telemetry-infos" aria-labelledby="telemetry_infos_title">
                    <h2 id="telemetry_infos_title"><?php echo _T("What will be sent?"); ?></h2>
                    <ul>
                        <li><?php echo _T("The version of Galette, its plugins and its language"); ?></li>
                        <li><?php echo _T("The features you use, and rough figures: a range for the count of members, never the exact one"); ?></li>
                        <li><?php echo _T("What Galette runs on: system, web server, PHP and database"); ?></li>
                        <li><?php echo _T("A random identifier, not to count you twice"); ?></li>
                    </ul>
                    <p><?php echo _T("Nothing about your organization or its members. Once sent, figures are refreshed every week."); ?></p>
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
                    <div class="actions">
                        <button type="submit" form="send_telemetry" class="ui blue labeled icon button"><i class="paper plane icon" aria-hidden="true"></i> <?php echo _T("Send"); ?></button>
                        <button type="button" class="ui button" id="hide_telemetry"><?php echo _T("Close"); ?></button>
                    </div>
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
        <?php
    }
    ?>
            </div>
        </section>
    <?php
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
