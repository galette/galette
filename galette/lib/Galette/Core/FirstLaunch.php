<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Access\AccessControl;
use RKA\Session;

/**
 * State of the first launch assistant
 *
 * Whether the assistant is offered to current user, and what has been done
 * with its steps during the session. Templates read it to show the header
 * button and to open the assistant on the dashboard.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FirstLaunch
{
    /** Session key holding what has been done with each step */
    public const string SESSION_STEPS = 'first_launch_steps';
    /** Session key telling the assistant has been left for later */
    public const string SESSION_LATER = 'first_launch_later';

    /** Session key holding the step to open again once the page is reloaded */
    public const string SESSION_REOPEN = 'first_launch_reopen';

    public const string STEP_IDENTITY = 'identity';
    public const string STEP_MAIL = 'mail';
    public const string STEP_MEMBERSHIP = 'membership';
    public const string STEP_FEES = 'fees';
    public const string STEP_PUBLICPAGES = 'publicpages';
    /** Comes last: name and logo are then set, a previewed theme displays them */
    public const string STEP_APPEARANCE = 'appearance';
    /** Not a step: what follows the last one */
    public const string SUMMARY = 'summary';

    /** Steps, in order */
    public const array STEPS = [
        self::STEP_IDENTITY,
        self::STEP_MAIL,
        self::STEP_MEMBERSHIP,
        self::STEP_FEES,
        self::STEP_PUBLICPAGES,
        self::STEP_APPEARANCE,
    ];

    public const string STATE_SAVED = 'saved';
    public const string STATE_SKIPPED = 'skipped';

    /**
     * Default constructor
     *
     * @param Preferences   $preferences   Preferences instance
     * @param AccessControl $accessControl Access control
     * @param Session       $session       Session
     */
    public function __construct(
        private readonly Preferences $preferences,
        private readonly AccessControl $accessControl,
        private readonly Session $session
    ) {
    }

    /**
     * Whether current user can run the assistant
     *
     * Not in demo mode, which locks part of what it sets.
     */
    public function isAvailable(): bool
    {
        return !Galette::isDemo() && $this->accessControl->can('config:preferences');
    }

    /**
     * Whether the assistant is still to be run, and offered to current user
     */
    public function isOffered(): bool
    {
        return $this->preferences->isFirstLaunchPending() && $this->isAvailable();
    }

    /**
     * Whether the assistant opens by itself, on the dashboard
     */
    public function opensItself(): bool
    {
        return $this->isOffered() && !$this->isLater();
    }

    /**
     * Whether the assistant has been left for later during this session
     */
    public function isLater(): bool
    {
        return (bool)($this->session->{self::SESSION_LATER} ?? false);
    }

    /**
     * Leave the assistant for later: it no longer opens by itself in this session
     */
    public function setLater(): void
    {
        $this->session->{self::SESSION_LATER} = true;
    }

    /**
     * Open the assistant again once the page is reloaded, to display another theme
     *
     * @param string $step Step, or self::SUMMARY
     */
    public function reopenAt(string $step): void
    {
        $this->session->{self::SESSION_REOPEN} = $step;
    }

    /**
     * Get the step the assistant opens again at, only once
     *
     * @return ?string Step, or self::SUMMARY; null if it does not open again
     */
    public function pullReopened(): ?string
    {
        $step = $this->session->{self::SESSION_REOPEN} ?? null;
        unset($this->session->{self::SESSION_REOPEN});
        return in_array($step, [...self::STEPS, self::SUMMARY], strict: true) ? $step : null;
    }

    /**
     * What has been done with the steps during this session
     *
     * @return array<string, string> One of self::STATE_*, by step
     */
    public function getStates(): array
    {
        $states = $this->session->{self::SESSION_STEPS} ?? [];
        return is_array($states) ? $states : [];
    }

    /**
     * Remember what has been done with a step
     *
     * @param string $step  Step
     * @param string $state One of self::STATE_*
     */
    public function setState(string $step, string $state): void
    {
        $states = $this->getStates();
        $states[$step] = $state;
        $this->session->{self::SESSION_STEPS} = $states;
    }

    /**
     * Number of steps saved or skipped during this session
     */
    public function getHandledCount(): int
    {
        return count(array_intersect_key($this->getStates(), array_flip(self::STEPS)));
    }

    /**
     * Number of steps
     */
    public function getStepsCount(): int
    {
        return count(self::STEPS);
    }

    /**
     * Forget the session state, once the assistant is closed
     */
    public function reset(): void
    {
        unset($this->session->{self::SESSION_STEPS});
        unset($this->session->{self::SESSION_LATER});
        unset($this->session->{self::SESSION_REOPEN});
    }
}
