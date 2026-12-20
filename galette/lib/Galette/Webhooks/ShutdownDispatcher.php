<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks;

use Closure;
use Galette\Core\Logs;
use Galette\Core\Preferences;
use Throwable;

use function Safe\fastcgi_finish_request;
use function Safe\session_write_close;

/**
 * Sends deliveries once the response has been sent, for instances without cron
 *
 * With PHP-FPM, the response is flushed first and due deliveries are
 * processed, retries included. Elsewhere the visitor would wait for the
 * receivers: only the deliveries of the current request are sent then, and
 * retries are left to the next requests or to the cron script. Enabling
 * webhooks is the exception: what has been kept until then is sent.
 *
 * Either way, no delivery is started after a few seconds (and, with PHP-FPM,
 * after a few deliveries), so that a slow or unreachable receiver never makes
 * the request reach its time limit; what is left waits for a later run.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ShutdownDispatcher
{
    /** Most due deliveries sent at the end of a request, with PHP-FPM */
    public const int LIMIT = 5;
    /** No delivery is started after this many seconds */
    public const int TIME_BUDGET = 10;

    private bool $scheduled = false;
    /** Send all due deliveries, rather than those of the request */
    private bool $all = false;

    /**
     * Constructor
     *
     * @param Preferences          $preferences Preferences instance
     * @param Closure():Dispatcher $dispatcher  Dispatcher provider, only built when needed
     */
    public function __construct(
        private readonly Preferences $preferences,
        private readonly Closure $dispatcher
    ) {
    }

    /**
     * Should deliveries be sent at the end of the request?
     *
     * Never from command line: cron scripts and console commands have
     * their own dispatching, and tests must not call anyone.
     */
    public function isEnabled(): bool
    {
        return PHP_SAPI !== 'cli' && !$this->preferences->pref_webhooks_cron;
    }

    /**
     * Schedule dispatching, once per request
     *
     * @param Closure():array<int> $deliveries Provides deliveries queued during the request
     */
    public function schedule(Closure $deliveries): void
    {
        if ($this->scheduled || !$this->isEnabled()) {
            return;
        }
        $this->scheduled = true;
        register_shutdown_function(fn() => $this->dispatch($this->all ? null : $deliveries()));
    }

    /**
     * Schedule dispatching of everything that is due, for the current request
     */
    public function scheduleAll(): void
    {
        $this->all = true;
        $this->schedule(fn(): array => []);
    }

    /**
     * Send deliveries
     *
     * @param ?array<int> $deliveries Deliveries queued during the request, null for all due ones
     */
    public function dispatch(?array $deliveries): void
    {
        try {
            /** @var Dispatcher $dispatcher */
            $dispatcher = ($this->dispatcher)();
            if (function_exists('fastcgi_finish_request')) {
                //session is otherwise written, and unlocked, after shutdown functions:
                //next request of the same visitor would wait for every delivery
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }
                fastcgi_finish_request();
                $dispatcher->process(limit: self::LIMIT, time_budget: self::TIME_BUDGET);
            } elseif ($deliveries === null) {
                $dispatcher->process(time_budget: self::TIME_BUDGET);
            } else {
                $dispatcher->processIds($deliveries, time_budget: self::TIME_BUDGET);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to send webhooks deliveries');
        }
    }
}
