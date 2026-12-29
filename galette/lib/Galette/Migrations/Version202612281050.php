<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Analog\Analog;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Logs;
use Galette\Core\Preferences;
use Galette\Core\Themes;
use Galette\Enums\PasswordStrength;
use Galette\Util\Password;
use Safe\Exceptions\FilesystemException;

use function Safe\copy;

/**
 * Change preferences: feature flags, theme, currency and passwords
 *
 * Must remain apart from the previous migration, that still needs feature flags: see there.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612281050 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Preferences');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->dropFeatureFlags();
        $this->renameTheme();
        $this->askCurrency();
        $this->raisePasswordSettings();
    }

    /**
     * Remove feature flags
     */
    private function dropFeatureFlags(): void
    {
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_feature_flags']);
        $this->zdb->execute($delete);
    }

    /**
     * Keep the look of the instance: the former default theme is now the classic one
     *
     * @param string $themes_path Themes directory, with a trailing slash
     */
    private function renameTheme(string $themes_path = GALETTE_THEMES_PATH): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => Themes::BASE])->where(['nom_pref' => 'pref_theme']);
        $this->zdb->execute($update);
        $this->keepLocalFiles($themes_path);
    }

    /**
     * Keep files the administrator added to the former default theme directory
     *
     * @param string $themes_path Themes directory, with a trailing slash
     */
    private function keepLocalFiles(string $themes_path): void
    {
        $former = $themes_path . Themes::LEGACY . '/';
        $target = $themes_path . Themes::BASE . '/';

        $found = false;
        foreach (['galette_local.css', 'galette_print_local.css'] as $file) {
            if (file_exists($target . $file)) {
                $found = true;
                continue;
            }
            if (!file_exists($former . $file)) {
                continue;
            }
            $found = true;
            try {
                copy($former . $file, $target . $file);
                $this->report->success(
                    //TRANS: %1$s is a file name, %2$s a directory
                    sprintf(_T('%1$s has been copied to %2$s.'), $file, 'themes/' . Themes::BASE . '/')
                );
            } catch (FilesystemException | \ErrorException $e) {
                Logs::exception($e, sprintf('%1$s cannot be copied', $file), Analog::WARNING);
                $this->report->warning(
                    sprintf(
                        //TRANS: %1$s is a file name, %2$s and %3$s are directories
                        _T('%1$s cannot be copied from %2$s to %3$s: copy it, or it will not be used.'),
                        $file,
                        'themes/' . Themes::LEGACY . '/',
                        'themes/' . Themes::BASE . '/'
                    )
                );
            }
        }

        if (!$found && !is_dir($former)) {
            //new files have not been extracted over the former ones: nobody knows if there were some
            $this->report->warning(
                sprintf(
                    //TRANS: %1$s and %2$s are files names, %3$s a directory
                    _T('If you had added %1$s or %2$s to the theme, copy them from the former version to %3$s.'),
                    'galette_local.css',
                    'galette_print_local.css',
                    'themes/' . Themes::BASE . '/'
                )
            );
        }

        if (
            file_exists($former . Themes::TRACKING_SCRIPT)
            && !file_exists($themes_path . Themes::LOCAL . '/' . Themes::TRACKING_SCRIPT)
        ) {
            $this->report->warning(
                sprintf(
                    //TRANS: %1$s is a file name, %2$s and %3$s are directories
                    _T('%1$s is still used from %2$s, which is no longer part of Galette: move it to %3$s.'),
                    Themes::TRACKING_SCRIPT,
                    'themes/' . Themes::LEGACY . '/',
                    'themes/' . Themes::LOCAL . '/'
                )
            );
        }
    }

    /**
     * Ask to choose the currency of stored amounts, which cannot be guessed
     */
    private function askCurrency(): void
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_currency']);
        $currency = $this->zdb->execute($select)->current();
        if ($currency !== null && (string)$currency->val_pref !== '') {
            return;
        }

        $this->report->warning(_T('The currency of the association is not set: amounts are displayed without any until it is chosen from the preferences.'));
    }

    /**
     * Raise password settings that still are below the new defaults
     *
     * A length over what is hashed is lowered: no password could be accepted anymore.
     * Strength was the number of kinds of characters, it is now how hard a password
     * is to guess: the highest level, that meant all four kinds, is out of reach for
     * most members and becomes the default one. Stored passwords are not checked.
     */
    private function raisePasswordSettings(): void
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
