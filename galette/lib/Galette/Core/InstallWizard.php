<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Closure;
use Throwable;

/**
 * End of a new installation from the web installer, once everything has been asked: data are
 * initialized, then the result is displayed
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type Report from Update
 * @phpstan-type State array{
 *     report?: Report,
 *     enable_file_left?: bool,
 *     telemetry?: bool
 * }
 */
class InstallWizard
{
    use InstallerTelemetry;

    /**
     * Constructor
     *
     * @param Install              $install Installer
     * @param I18n                 $i18n    Current language
     * @param State                $state   State kept from previous requests
     * @param Closure(State): void $persist Keep state right now, whatever happens next
     */
    public function __construct(
        private readonly Install $install,
        private readonly I18n $i18n,
        private array $state,
        private readonly Closure $persist
    ) {
    }

    /**
     * Do what is asked for
     *
     * @param array<string, mixed> $post Posted data
     *
     * @return bool Whether something has been done: the page can then be loaded again, without posted data
     */
    public function handle(array $post): bool
    {
        if ($this->install->isGaletteInitStep() && (isset($post['install_adminlogin']) || isset($post['install_retry']))) {
            $this->initialize();
            return true;
        }
        if ($this->install->isEndStep() && isset($post['send_telemetry'])) {
            $this->state['telemetry'] = $this->sendTelemetry();
            return true;
        }
        return false;
    }

    /**
     * Get state to keep for next requests
     *
     * @return State
     */
    public function getState(): array
    {
        return $this->state;
    }

    /**
     * Write the configuration file, and initialize data
     */
    private function initialize(): void
    {
        //server may stop PHP: there is then no report
        $this->state = [];
        ($this->persist)($this->state);

        $this->install->reinitReport();
        $failure = [];
        try {
            $zdb = $this->getDb();
            $success = $this->install->writeConfFile()
                && $this->install->initObjects($this->i18n, $zdb, new Login($zdb, $this->i18n));
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to initialize Galette data', Analog::ERROR);
            $success = false;
            $failure[] = [
                'message' => _T("Galette initialization"),
                'res' => false,
                'debug' => $e->getMessage()
            ];
        }
        $this->state['report'] = [...$this->install->getInitializationReport(), ...$failure];
        if (!$success) {
            return;
        }

        $this->state['enable_file_left'] = !$this->install->disableInstaller();
        if (PHP_SAPI !== 'cli') {
            //scripts of a previous version may still be cached, i.e. when a symlink has been switched
            (new Opcache())->reset();
        }
        $this->install->atEndStep();
    }
}
