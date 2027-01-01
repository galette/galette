<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Galette\Util\Telemetry;
use Throwable;

/**
 * Telemetry from the installer, once Galette has been installed or updated: it is
 * sent on its own from then on, unless it is refused
 *
 * A failure is logged, and never prevents the result from being displayed.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
trait InstallerTelemetry
{
    private ?Db $zdb = null;

    /**
     * Get telemetry data, for them to be reviewed before they are sent
     *
     * @return ?array<string, mixed>
     */
    public function getTelemetryInfos(): ?array
    {
        try {
            return $this->getTelemetry()->getTelemetryInfos();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to get telemetry data', Analog::ERROR);
            return null;
        }
    }

    /**
     * Get address of the page to register as a user of Galette
     *
     * @return ?string Null if it is already done
     */
    public function getRegistrationUrl(): ?string
    {
        try {
            $telemetry = $this->getTelemetry();
            return $telemetry->isRegistered()
                ? null
                : GALETTE_TELEMETRY_URI . 'reference?showmodal&uuid=' . rawurlencode($telemetry->getRegistrationUuid());
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to get registration state', Analog::ERROR);
            return null;
        }
    }

    /**
     * Is telemetry about to be sent for the first time? It is then told, and can be refused;
     * nothing changes for an instance that sends it already
     */
    public function isTelemetryPending(): bool
    {
        try {
            $telemetry = $this->getTelemetry();
            return $telemetry->isEnabled() && !$telemetry->isSent();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to get telemetry state', Analog::ERROR);
            return false;
        }
    }

    /**
     * Refuse telemetry: it is sent on its own otherwise
     */
    private function refuseTelemetry(): bool
    {
        try {
            return $this->getTelemetry()->disable();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to refuse telemetry', Analog::ERROR);
            return false;
        }
    }

    /**
     * Refuse telemetry, if it is asked for
     *
     * @param array<string, mixed> $post Posted data
     *
     * @return bool Whether something has been done
     */
    private function handleTelemetry(array $post): bool
    {
        if (!isset($post['refuse_telemetry'])) {
            return false;
        }

        $this->state['telemetry_refused'] = $this->refuseTelemetry();
        return true;
    }

    /**
     * Get telemetry
     */
    protected function getTelemetry(): Telemetry
    {
        $zdb = $this->getDb();
        $plugins = new Plugins();
        $plugins->readModules($zdb, GALETTE_PLUGINS_PATH);
        return new Telemetry($zdb, new Preferences($zdb), $plugins);
    }

    /**
     * Get database instance
     */
    private function getDb(): Db
    {
        if ($this->zdb === null) {
            $this->install->initDbConstants();
            $this->zdb = new Db();
        }
        return $this->zdb;
    }
}
