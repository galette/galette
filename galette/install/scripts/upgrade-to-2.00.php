<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Updates;

use Analog\Analog;
use Galette\Access\Permissions;
use Galette\Access\Roles;
use Galette\Core\StoredSecrets;
use Galette\Core\L10n;
use Galette\Core\Logs;
use Galette\Core\Preferences;
use Galette\Core\I18n;
use Galette\Core\Themes;
use Galette\Core\TwoFactorAuth;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use Galette\Enums\PasswordStrength;
use Galette\Maps\Coordinates;
use Galette\Maps\Positions;
use Galette\Updater\AbstractUpdater;
use Galette\Util\Password;
use Galette\Util\Text;
use Laminas\Db\Adapter\Adapter;
use Safe\Exceptions\FilesystemException;

use function Safe\copy;

/**
 * Galette 2.0.0 upgrade script
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo200 extends AbstractUpdater
{
    /** Members positions, created by the maps plugin before it became part of Galette */
    private const string MAPS_TABLE = 'maps_coordinates';
    /** Id the custom logo was stored under in the pictures table */
    private const int LOGO_ID = 0;
    /** Id the custom print logo was stored under in the pictures table */
    private const int PRINT_LOGO_ID = 999999;

    protected ?string $db_version = '2.00';

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts($this->getUpgradeVersion());
    }

    /**
     * Update instructions
     */
    protected function update(): bool
    {
        $this->rehashL10nKeys();

        //pictures are no longer stored in the database, which is dropped by the SQL script:
        //write those missing on disk first. On failure, the table is kept and update can be run again.
        return $this->restorePictures(
            table: 'pictures',
            pk: 'id_adh',
            store_path: GALETTE_PHOTOS_PATH,
            filename: fn(int|string $id): string => match ((int)$id) {
                self::LOGO_ID => 'custom_logo',
                self::PRINT_LOGO_ID => 'custom_print_logo',
                default => (string)$id
            }
        );
    }

    /**
     * Labels translations are stored under a hash of their text: md5 gave way
     * to a non cryptographic one, as fast and not reported as a weak hash
     */
    private function rehashL10nKeys(): void
    {
        $select = $this->zdb->select(L10n::TABLE);
        $select->columns(['text_orig_sum', 'text_locale', 'text_orig']);
        //read at once: rows are changed while going through them
        $rows = $this->zdb->execute($select)->toArray();

        foreach ($rows as $row) {
            $sum = L10n::sum($row['text_orig']);
            if ($sum === $row['text_orig_sum']) {
                continue;
            }
            $update = $this->zdb->update(L10n::TABLE);
            $update->set(['text_orig_sum' => $sum])->where([
                'text_orig_sum' => $row['text_orig_sum'],
                'text_locale'   => $row['text_locale']
            ]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Post stuff, if any.
     * Will be executed at the end.
     */
    protected function postUpdate(): bool
    {
        //after the SQL script, which makes room for encrypted second factors
        $this->encryptSecrets();
        $this->takeOverMapsPositions();
        $this->fillNameKeys();
        $this->releaseDefaultTexts();

        //system roles get what rights settings allowed; settings are then removed
        $rights = Roles::LEGACY_RIGHTS;
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => array_keys($rights)]);
        foreach ($this->zdb->execute($select) as $row) {
            $rights[$row->nom_pref] = (bool)$row->val_pref;
        }

        $roles = new Roles($this->zdb, new Permissions());
        $roles->installInit($rights);

        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => array_keys($rights)]);
        $this->zdb->execute($delete);

        $this->addReportEntry(_T('System roles have been created.'), self::REPORT_SUCCESS);

        $this->askForCurrency();
        $this->dropFeatureFlags();
        $this->keepTheme();
        $this->keepLocalFiles();
        $this->raisePasswordSettings();

        return true;
    }

    /**
     * Drop feature flags, and keep the two-factor policy that applied
     *
     * Mandatory policies were held back by a flag: stored without it, they read
     * as "optional" and must not start to apply because of the upgrade.
     */
    private function dropFeatureFlags(): void
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => ['pref_feature_flags', 'pref_2fa_mode']]);
        $stored = [];
        foreach ($this->zdb->execute($select) as $row) {
            $stored[$row->nom_pref] = (string)$row->val_pref;
        }

        $mandatory = (int)($stored['pref_2fa_mode'] ?? 0) > TwoFactorAuth::MODE_OPTIONAL;
        if ($mandatory && !$this->hadMandatoryTwoFactor($stored['pref_feature_flags'] ?? '')) {
            $update = $this->zdb->update(Preferences::TABLE);
            $update
                ->set(['val_pref' => (string)TwoFactorAuth::MODE_OPTIONAL])
                ->where(['nom_pref' => 'pref_2fa_mode']);
            $this->zdb->execute($update);
            $this->addReportEntry(
                _T('Two-factor authentication remains optional: the mandatory policy that was stored did not apply. It can be chosen from the security settings.'),
                self::REPORT_WARNING
            );
        }

        //last: an interrupted upgrade still knows which flags were on
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_feature_flags']);
        $this->zdb->execute($delete);
    }

    /**
     * Was the flag allowing mandatory two-factor policies on?
     *
     * It came from the environment, from the GALETTE_FEATURE_FLAGS constant, or
     * from the database when that constant was not declared.
     *
     * @param string $stored Flags stored in database, comma separated
     */
    private function hadMandatoryTwoFactor(string $stored): bool
    {
        $environment = array_merge(getenv(), $_ENV);
        foreach (['GALETTE_FEATURE_TWO_FACTOR_REQUIRED', 'GALETTE_FEATURE_TWO-FACTOR-REQUIRED'] as $name) {
            if (in_array($environment[$name] ?? null, ['1', 'true', 'on'], strict: true)) {
                return true;
            }
        }

        $flags = defined('GALETTE_FEATURE_FLAGS') ? constant('GALETTE_FEATURE_FLAGS') : explode(',', $stored);
        return is_array($flags)
            && in_array(
                'two-factor-required',
                array_map(static fn(mixed $flag): string => strtolower(trim((string)$flag)), $flags),
                strict: true
            );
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
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s is the minimum number of characters
                    _T('New passwords must have at least %1$s characters, be hard to guess and not be common ones. Existing passwords still work; requirements can be changed from the security settings.'),
                    (string)$length
                ),
                self::REPORT_SUCCESS
            );
        }
    }

    /**
     * Keep the look of the instance: the former default theme is now the classic one
     */
    private function keepTheme(): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => Themes::BASE])->where(['nom_pref' => 'pref_theme']);
        $this->zdb->execute($update);
    }

    /**
     * Keep files the administrator added to the former default theme directory
     *
     * @param string $themes_path Themes directory, with a trailing slash
     */
    private function keepLocalFiles(string $themes_path = GALETTE_THEMES_PATH): void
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
                $this->addReportEntry(
                    //TRANS: %1$s is a file name, %2$s a directory
                    sprintf(_T('%1$s has been copied to %2$s.'), $file, 'themes/' . Themes::BASE . '/'),
                    self::REPORT_SUCCESS
                );
            } catch (FilesystemException | \ErrorException $e) {
                Logs::exception($e, sprintf('%1$s cannot be copied', $file), Analog::WARNING);
                $this->addReportEntry(
                    sprintf(
                        //TRANS: %1$s is a file name, %2$s and %3$s are directories
                        _T('%1$s cannot be copied from %2$s to %3$s: copy it, or it will not be used.'),
                        $file,
                        'themes/' . Themes::LEGACY . '/',
                        'themes/' . Themes::BASE . '/'
                    ),
                    self::REPORT_WARNING
                );
            }
        }

        if (!$found && !is_dir($former)) {
            //new files have not been extracted over the former ones: nobody knows if there were some
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s and %2$s are files names, %3$s a directory
                    _T('If you had added %1$s or %2$s to the theme, copy them from the former version to %3$s.'),
                    'galette_local.css',
                    'galette_print_local.css',
                    'themes/' . Themes::BASE . '/'
                ),
                self::REPORT_WARNING
            );
        }

        if (
            file_exists($former . Themes::TRACKING_SCRIPT)
            && !file_exists($themes_path . Themes::LOCAL . '/' . Themes::TRACKING_SCRIPT)
        ) {
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s is a file name, %2$s and %3$s are directories
                    _T('%1$s is still used from %2$s, which is no longer part of Galette: move it to %3$s.'),
                    Themes::TRACKING_SCRIPT,
                    'themes/' . Themes::LEGACY . '/',
                    'themes/' . Themes::LOCAL . '/'
                ),
                self::REPORT_WARNING
            );
        }
    }

    /**
     * Remove emails texts that were copied at installation and never customized
     *
     * They follow translations from now on. A text is removed only when both its
     * subject and its body have been released as default ones for its reference, in
     * its language or in English (untranslated ones were copied as is). Any other is kept.
     *
     * @param string $file Hashes of released texts; bin/mail-texts-sums writes it, it is not versioned
     */
    private function releaseDefaultTexts(string $file = __DIR__ . '/mail-texts-sums.php'): void
    {
        $known = file_exists($file);
        $released = $known ? require $file : [];
        $available = array_map(static fn(I18n $lang): string => $lang->getID(), (new I18n(I18n::DEFAULT_LANG))->getList());

        $select = $this->zdb->select(Texts::TABLE);
        $select->columns([Texts::PK, 'tref', 'tsubject', 'tbody', 'tlang']);
        $defaults = [];
        $kept = 0;
        foreach ($this->zdb->execute($select) as $row) {
            $is_default = true;
            foreach (['tsubject', 'tbody'] as $field) {
                $sums = array_merge(
                    $released[$row->tref][$row->tlang][$field] ?? [],
                    $released[$row->tref][I18n::DEFAULT_LANG][$field] ?? []
                );
                $is_default = $is_default && in_array(Texts::sum((string)$row->$field), $sums, strict: true);
            }
            if ($is_default) {
                $defaults[] = (int)$row->{Texts::PK};
            } elseif (in_array($row->tlang, $available, strict: true)) {
                //former languages codes are kept as well, but are not used: do not count them
                $kept++;
            }
        }

        if ($defaults !== []) {
            $delete = $this->zdb->delete(Texts::TABLE);
            $delete->where([Texts::PK => $defaults]);
            $this->zdb->execute($delete);
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s is a number of texts, all languages included
                    _T('Emails texts that were not customized now follow translations updates: %1$s.'),
                    (string)count($defaults)
                ),
                self::REPORT_SUCCESS
            );
        }
        if ($kept > 0 && !$known) {
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s is a file path
                    _T('Emails texts are all kept as customized ones: default ones of former versions are unknown, %1$s is missing.'),
                    $file
                ),
                self::REPORT_WARNING
            );
        }
        if ($kept > 0) {
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s is a number of texts, all languages included
                    _T('Customized emails texts, kept as they are: %1$s.'),
                    (string)$kept
                ),
                self::REPORT_SUCCESS
            );
        }
    }

    /**
     * Ask to choose the currency of stored amounts, which cannot be guessed
     */
    private function askForCurrency(): void
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_currency']);
        $currency = $this->zdb->execute($select)->current();
        if ($currency !== null && (string)$currency->val_pref !== '') {
            return;
        }

        $this->addReportEntry(
            _T('The currency of the association is not set: amounts are displayed without any until it is chosen from the preferences.'),
            self::REPORT_WARNING
        );
    }

    /**
     * Encrypt the secrets stored in clear until now, such as the SMTP password
     */
    private function encryptSecrets(): void
    {
        $encrypted = (new StoredSecrets($this->zdb))->encrypt();
        if ($encrypted === null) {
            $this->addReportEntry(
                sprintf(
                    //TRANS: %1$s is a file path, %2$s a command
                    _T('Secrets such as the SMTP password are still stored in clear: encryption key %1$s cannot be created. Make its directory writable, then run %2$s.'),
                    GALETTE_CONFIG_PATH . \Galette\Core\SecretBox::KEY_FILE,
                    'bin/console secrets:encrypt'
                ),
                self::REPORT_WARNING
            );
            return;
        }

        if (array_sum($encrypted) > 0) {
            $this->addReportEntry(_T('Stored secrets have been encrypted.'), self::REPORT_SUCCESS);
        }
    }

    /**
     * Compute the key members with the same name share, added by the SQL script
     *
     * Only members without one are keyed: an interrupted upgrade goes on where it stopped.
     */
    private function fillNameKeys(): void
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'nom_adh', 'prenom_adh']);
        $select->where->isNull(Adherent::NAME_KEY);
        //compute all keys first: rows are changed while going through them
        $keys = [];
        foreach ($this->zdb->execute($select) as $row) {
            $key = Text::nameKey((string)$row->nom_adh, (string)$row->prenom_adh);
            if ($key !== '') {
                $keys[(int)$row->{Adherent::PK}] = $key;
            }
        }

        foreach ($keys as $id => $key) {
            $update = $this->zdb->update(Adherent::TABLE);
            $update
                ->set([Adherent::NAME_KEY => $key])
                ->where([Adherent::PK => $id]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Take over positions the maps plugin stored
     *
     * The plugin table is removed only once its rows are taken over: an
     * interrupted upgrade takes them over again.
     */
    private function takeOverMapsPositions(): void
    {
        //no query on a missing table: pgsql would abort a running transaction
        $plugin_table = PREFIX_DB . self::MAPS_TABLE;
        if (!in_array($plugin_table, $this->zdb->getTables($plugin_table), strict: true)) {
            return;
        }

        $delete = $this->zdb->delete(Positions::TABLE);
        $delete->where([Positions::TYPE => Coordinates::TYPE]);
        $this->zdb->execute($delete);

        //positions of members that no longer exist are not taken over
        $this->zdb->db->query(
            sprintf(
                'INSERT INTO %1$s (%2$s, %3$s, latitude, longitude)'
                . ' SELECT \'%4$s\', o.id_adh, o.latitude, o.longitude FROM %5$s o'
                . ' INNER JOIN %6$s a ON a.id_adh = o.id_adh',
                PREFIX_DB . Positions::TABLE,
                Positions::TYPE,
                Positions::ID,
                Coordinates::TYPE,
                PREFIX_DB . self::MAPS_TABLE,
                PREFIX_DB . 'adherents'
            ),
            Adapter::QUERY_MODE_EXECUTE
        );
        $this->zdb->drop(self::MAPS_TABLE);

        //maps were in use: keep them displayed
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_maps_enabled']);
        $this->zdb->execute($delete);
        $insert = $this->zdb->insert(Preferences::TABLE);
        $insert->values([
            'nom_pref' => 'pref_maps_enabled',
            'val_pref' => '1'
        ]);
        $this->zdb->execute($insert);

        $this->addReportEntry(
            _T('Members positions from the maps plugin have been taken over, the plugin can be removed.'),
            self::REPORT_SUCCESS
        );
    }
}
