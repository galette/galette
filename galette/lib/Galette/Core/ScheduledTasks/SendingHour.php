<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\ScheduledTasks;

use Psr\Clock\ClockInterface;

/**
 * Hour of the day from which scheduled tasks send messages
 *
 * Tasks of Galette and of plugins ask it before sending; the --now option
 * of the cron command lifts it for one run. One instance is shared through
 * the container.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class SendingHour
{
    private bool $ignored = false;

    /**
     * Constructor
     *
     * @param ClockInterface $clock Clock to read the hour from
     */
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    /**
     * Send whatever the hour, for the rest of this run
     */
    public function ignore(): void
    {
        $this->ignored = true;
    }

    /**
     * Has the hour come?
     *
     * @param int $hour Hour of the day, from 0 to 23
     */
    public function isReached(int $hour): bool
    {
        return $this->ignored || (int)$this->clock->now()->format('G') >= $hour;
    }
}
