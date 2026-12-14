<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Updates;

use Galette\Updater\AbstractUpdater;

/**
 * Galette 0.8 upgrade script
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo08 extends AbstractUpdater
{
    protected ?string $db_version = '0.80';

    /**
     * Main constructor
     */
    public function __construct()
    {
        parent::__construct();
        $this->setSqlScripts('0.80');
    }

    /**
     * Update instructions
     */
    protected function update(): bool
    {
        $dirs = [
            'logs',
            'templates_c',
            'cache',
            'exports',
            'imports',
            'photos',
            'attachments',
            'tempimages',
            'files'
        ];

        if (!file_exists(GALETTE_ROOT . 'data')) {
            $created = @mkdir(GALETTE_ROOT . 'data'); //@phpstan-ignore theCodingMachineSafe.function
            if (!$created) {
                $this->addError(
                    sprintf(
                        //TRANS: parameter is the path
                        _T('Unable to create main datadir in %1$s!'),
                        GALETTE_ROOT . 'data'
                    )
                );
                return false;
            }
        }

        foreach ($dirs as $dir) {
            $path = GALETTE_ROOT . 'data/' . $dir;
            if (!file_exists($path)) {
                $created = @mkdir($path); //@phpstan-ignore theCodingMachineSafe.function
                if (!$created) {
                    $this->addError(
                        sprintf(
                            //TRANS: parameter is the directory
                            _T('Unable to create datadir in %1$s!'),
                            $path
                        )
                    );
                }
            }
            $this->moveDataDir($dir);
        }

        return !$this->hasErrors();
    }

    /**
     * Move data directory
     *
     * @param string $dirname Directory name to move
     */
    private function moveDataDir(string $dirname): void
    {
        //all directories should not be moved
        $nomove = [
            'templates_c',
            'cache',
            'tempimages'
        ];

        if (in_array($dirname, $nomove)) {
            return;
        }

        $origdir = GALETTE_ROOT . $dirname . '/';
        $destdir = GALETTE_DATA_PATH . $dirname . '/';

        if (!$this->canMoveDataDir($dirname, $origdir, $destdir)) {
            $this->addReportEntry(
                sprintf(
                    //TRANS: parameter is the directory
                    _T('Directory %1$s is not in its original path and will not be moved.'),
                    $dirname
                ),
                self::REPORT_WARNING
            );
            return;
        }

        if ($this->moveDirContents($origdir, $destdir)) {
            $this->addReportEntry(
                sprintf(
                    //TRANS: parameter is the directory
                    _T('Directory %1$s has been moved!'),
                    $dirname
                ),
                self::REPORT_SUCCESS
            );

            //remove old directory?
            //maybe it would be done by the user
        } else {
            $this->addError(
                sprintf(
                    //TRANS: parameter is the directory
                    _T('Directory %1$s has not been moved :('),
                    $dirname
                )
            );
        }
    }

    /**
     * Can a data directory be moved: it must still be in its original path,
     * and configured to its new one
     *
     * @param string $dirname Directory name
     * @param string $origdir Original path
     * @param string $destdir New path
     */
    private function canMoveDataDir(string $dirname, string $origdir, string $destdir): bool
    {
        $path = match ($dirname) {
            'logs' => GALETTE_LOGS_PATH,
            'exports' => GALETTE_EXPORTS_PATH,
            'imports' => GALETTE_IMPORTS_PATH,
            'photos' => GALETTE_PHOTOS_PATH,
            'attachments' => GALETTE_ATTACHMENTS_PATH,
            'files' => GALETTE_FILES_PATH,
            default => null
        };
        return $path === $destdir && file_exists($origdir);
    }

    /**
     * Move directory contents
     *
     * @param string $origdir Original path
     * @param string $destdir New path
     *
     * @return bool Whether the last entry has been moved
     */
    private function moveDirContents(string $origdir, string $destdir): bool
    {
        $moved = true;
        foreach (\Safe\scandir($origdir) as $entry) {
            if ($entry != '.' && $entry != '..') {
                $moved = @rename($origdir . $entry, $destdir . $entry); //@phpstan-ignore theCodingMachineSafe.function
                if (!$moved) {
                    $moved = false;
                    $this->addError(
                        sprintf(
                            _T('File %1$s has not been moved :-/'),
                            $entry
                        )
                    );
                }
            }
        }
        return $moved;
    }
}
