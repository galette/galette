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
use Safe\Exceptions\FilesystemException;

use function Safe\copy;

/**
 * Change preferences: feature flags, theme and currency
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
     */
    private function renameTheme(): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => Themes::BASE])->where(['nom_pref' => 'pref_theme']);
        $this->zdb->execute($update);
        $this->keepLocalFiles(GALETTE_THEMES_PATH);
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
}
