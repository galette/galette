<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Preferences;
use Galette\Enums\PasswordStrength;
use Galette\Util\Password;

/**
 * Raise password settings that still are below the new defaults
 *
 * A length over what is hashed is lowered: no password could be accepted anymore.
 * Strength was the number of kinds of characters, it is now how hard a password
 * is to guess: the highest level, that meant all four kinds, is out of reach for
 * most members and becomes the default one. Stored passwords are not checked.
 *
 * Must remain apart from the first migrations: development databases updated by the
 * script used before migrations already have them, but not this one.
 * See CoreMigrations::LAST_SCRIPTED.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612281070 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Password settings');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => ['pref_password_length', 'pref_password_strength', 'pref_password_blacklist']]);
        $stored = [];
        foreach ($this->zdb->execute($select) as $row) {
            $stored[$row->nom_pref] = (string)$row->val_pref;
        }

        $raised = [];
        $stored_length = (int)($stored['pref_password_length'] ?? Password::MIN_LENGTH);
        $length = min(max($stored_length, Password::MIN_LENGTH), Password::MAX_BYTES);
        if ($length !== $stored_length) {
            $raised['pref_password_length'] = (string)$length;
        }
        $strength = PasswordStrength::tryFrom((int)($stored['pref_password_strength'] ?? PasswordStrength::Strong->value));
        if ($strength === null || $strength === PasswordStrength::None || $strength === PasswordStrength::VeryStrong) {
            $raised['pref_password_strength'] = (string)PasswordStrength::Strong->value;
        }
        //PostgreSQL stores booleans as t and f
        $blacklist = strtolower($stored['pref_password_blacklist'] ?? '1');
        if (!in_array($blacklist, ['1', 't', 'true'], strict: true)) {
            $raised['pref_password_blacklist'] = '1';
        }

        foreach ($raised as $name => $value) {
            $update = $this->zdb->update(Preferences::TABLE);
            $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
            $this->zdb->execute($update);
        }

        if ($raised !== []) {
            $this->report->success(
                sprintf(
                    //TRANS: %1$s is the minimum number of characters
                    _T('New passwords must have at least %1$s characters, be hard to guess and not be common ones. Existing passwords still work; requirements can be changed from the security settings.'),
                    (string)$length
                )
            );
        }
    }
}
