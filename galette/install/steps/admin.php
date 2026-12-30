<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Util\Password;

/**
 * @var \Galette\Core\I18n $i18n
 * @var \Galette\Core\Install $install
 */
?>
<form id="adminform" action="installer.php" method="post" class="ui form wait-form">
    <h2><?php echo _T("Please chose the parameters of the admin account on Galette"); ?></h2>
    <div class="required field">
        <label for="install_adminlogin"><?php echo _T("Username:"); ?></label>
        <input type="text" name="install_adminlogin" id="install_adminlogin" value="<?php echo isset($_POST['install_adminlogin']) ? htmlspecialchars((string)$_POST['install_adminlogin']) : ''; ?>" required autofocus/>
    </div>
    <div class="two fields">
        <div class="required field">
            <label for="install_adminpass"><?php echo _T("Password:"); ?></label>
            <input type="password" name="install_adminpass" id="install_adminpass" value="" minlength="<?php echo Password::MIN_LENGTH; ?>" aria-describedby="install_adminpass-description" autocomplete="new-password" required/>
        </div>
        <div class="required field">
            <label for="install_adminpass_verif"><?php echo _T("Retype password:"); ?></label>
            <input type="password" name="install_adminpass_verif" id="install_adminpass_verif" value="" autocomplete="new-password" required/>
        </div>
    </div>
    <div class="field-description" id="install_adminpass-description">
        <?php echo sprintf(_T('(at least %1$s characters)'), Password::MIN_LENGTH); ?>
        <?php echo _T("A few uncommon words make a strong password that is easy to remember; common passwords, names and dates are refused."); ?>
    </div>
    <div id="install_adminpass-strength"></div>
    <div id="install_adminpass-mismatch" class="ui negative message" role="alert" hidden><?php echo _T("Password mismatch!"); ?></div>

    <div class="installer-actions">
        <div>
            <button type="submit" class="ui right labeled primary icon button"><i class="angle double <?php echo $i18n->isRtl() ? 'left' : 'right'; ?> icon" aria-hidden="true"></i> <?php echo _T("Install"); ?></button>
        </div>
    </div>
</form>
<script type="text/javascript">
    $(function(){
        galettePasswordStrength({
            input: '#install_adminpass',
            container: '#install_adminpass-strength',
            url: 'installer.php',
            confirm: '#install_adminpass_verif',
            data: function() {
                return {check_password: 1, login: $('#install_adminlogin').val()};
            },
            labels: <?php echo \Safe\json_encode([
                'accepted' => _T("Password accepted."),
                'show' => _T("Show password")
            ], JSON_HEX_TAG); ?>
        });
        var _mismatch = $('#install_adminpass-mismatch');
        $('#install_adminpass, #install_adminpass_verif').on('input', function() {
            _mismatch.prop('hidden', true);
        });
        $('#adminform').on('submit', function() {
            if ($('#install_adminpass').val() == $('#install_adminpass_verif').val()) {
                return true;
            }
            _mismatch.prop('hidden', false);
            $('#install_adminpass_verif').trigger('focus');
            return false;
        });
    });
</script>
<?php
(require __DIR__ . '/wait.php')(
    $install,
    _T("Installation in progress"),
    [
        ['label' => _T("Database installation"), 'state' => 'done'],
        ['label' => _T("Galette initialization"), 'state' => 'current']
    ]
);
