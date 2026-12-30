<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

/**
 * What Galette requires from the server to be installed or updated, database aside
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-type FileStatus array{path: string, exists: bool, writable: bool}
 */
class Requirements
{
    private readonly CheckModules $modules;
    private readonly SecretBox $secret_box;
    private readonly bool $date_ok;
    private readonly bool $key_ok;
    /** @var array<string, FileStatus> */
    private readonly array $files;

    /**
     * Run checks
     *
     * The encryption key is created if it is missing: secrets are never stored in clear.
     */
    public function __construct()
    {
        $this->modules = new CheckModules();
        $this->date_ok = $this->checkDate();
        $this->files = array_map(
            static fn(string $path): array => [
                'path'      => $path,
                'exists'    => file_exists($path),
                'writable'  => is_writable($path)
            ],
            $this->getPaths()
        );
        $this->secret_box = SecretBox::fromConfig();
        $this->key_ok = $this->areFilesOk() && $this->secret_box->isAvailable();
    }

    /**
     * Are all requirements met?
     */
    public function areMet(): bool
    {
        return $this->isPhpOk()
            && $this->isDateOk()
            && $this->modules->isValid()
            && $this->areFilesOk()
            && $this->isKeyOk();
    }

    /**
     * Is PHP recent enough?
     */
    public function isPhpOk(): bool
    {
        return version_compare(PHP_VERSION, GALETTE_PHP_MIN, '>=');
    }

    /**
     * Are PHP date settings correct?
     */
    public function isDateOk(): bool
    {
        return $this->date_ok;
    }

    /**
     * Get PHP modules checks
     */
    public function getModules(): CheckModules
    {
        return $this->modules;
    }

    /**
     * Get status of directories that must be writable, by label
     *
     * @return array<string, FileStatus>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * Are all directories writable?
     */
    public function areFilesOk(): bool
    {
        return !in_array(needle: false, haystack: array_column($this->files, 'writable'), strict: true);
    }

    /**
     * Is the encryption key usable?
     *
     * It cannot be told while directories are not writable.
     */
    public function isKeyOk(): bool
    {
        return $this->key_ok;
    }

    /**
     * Get path of the encryption key file
     */
    public function getKeyFile(): string
    {
        return $this->secret_box->getKeyFile();
    }

    /**
     * Get directories that must be writable, by label
     *
     * @return array<string, string>
     */
    protected function getPaths(): array
    {
        return [
            _T("Photos")            => GALETTE_PHOTOS_PATH,
            //versioned cache directory is created at runtime; check its parent if it does not exist yet
            _T("Cache")             => file_exists(GALETTE_CACHE_DIR) ? GALETTE_CACHE_DIR : dirname(GALETTE_CACHE_DIR),
            _T("Temporary images")  => GALETTE_TEMPIMAGES_PATH,
            _T("Configuration")     => GALETTE_CONFIG_PATH,
            _T("Exports")           => GALETTE_EXPORTS_PATH,
            _T("Imports")           => GALETTE_IMPORTS_PATH,
            _T("Logs")              => GALETTE_LOGS_PATH,
            _T("Attachments")       => GALETTE_ATTACHMENTS_PATH,
            _T("Files")             => GALETTE_FILES_PATH,
            _T("Documents")         => GALETTE_DOCUMENTS_PATH,
            _T("Plugins data")      => GALETTE_PLUGINS_DATA_PATH
        ];
    }

    /**
     * Check PHP date settings
     */
    private function checkDate(): bool
    {
        try {
            new \Safe\DateTime();
            return true;
        } catch (\Exception) { // @phpstan-ignore catch.neverThrown (can be thrown depending on PHP configuration)
            // no log: reported to the user, depends on PHP configuration
            return false;
        }
    }
}
