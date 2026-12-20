<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Webhooks\ShutdownDispatcher;

/**
 * Settings that open Galette to the outside: the REST API, signing in on other
 * sites, and webhooks
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ServiceSwitches
{
    public const string API = 'pref_api_enabled';
    public const string OPENID = 'pref_openid_enabled';
    public const string WEBHOOKS = 'pref_webhooks_enabled';

    /** Prefix of the form fields holding the state that was displayed */
    public const string DISPLAYED = 'displayed_';

    /**
     * Constructor
     *
     * @param Db                 $zdb         Database
     * @param Preferences        $preferences Preferences
     * @param History            $history     History
     * @param ShutdownDispatcher $shutdown    Sends webhooks at the end of the request
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly History $history,
        private readonly ShutdownDispatcher $shutdown
    ) {
    }

    /**
     * Current states, to be given to applyChanges() once preferences are stored
     *
     * @return array<string, bool>
     */
    public function getStates(): array
    {
        return [
            self::API => $this->preferences->pref_api_enabled,
            self::OPENID => $this->preferences->pref_openid_enabled,
            self::WEBHOOKS => $this->preferences->pref_webhooks_enabled,
        ];
    }

    /**
     * Drop the switches that were not touched from a submitted form
     *
     * The form may have been displayed long ago: saving another setting must
     * not turn back on what has been turned off since.
     *
     * @param array<string, mixed> $post Posted values
     *
     * @return array<string, mixed>
     */
    public static function dropUntouched(array $post): array
    {
        foreach ([self::API, self::OPENID, self::WEBHOOKS] as $name) {
            $displayed = $post[self::DISPLAYED . $name] ?? null;
            unset($post[self::DISPLAYED . $name]);
            if ($displayed !== null && (bool)$displayed === (bool)($post[$name] ?? false)) {
                unset($post[$name]);
            }
        }
        return $post;
    }

    /**
     * Keep changes in the history, and send the notifications kept while
     * webhooks were disabled
     *
     * What is stored is what counts: saving preferences may fail before the
     * settings are written, or once they are.
     *
     * @param array<string, bool> $previous States before the preferences were stored
     */
    public function applyChanges(array $previous): void
    {
        foreach ($this->getStates() as $name => $enabled) {
            if ($enabled === $previous[$name] || $this->isStoredEnabled($name) !== $enabled) {
                continue;
            }
            if ($name === self::WEBHOOKS && $enabled) {
                $this->shutdown->scheduleAll();
            }
            $this->history->add(self::describeChange($name, $enabled));
        }
    }

    /**
     * Get what is kept in the history
     *
     * @param string $name    Preference name
     * @param bool   $enabled Whether it has been enabled
     */
    private static function describeChange(string $name, bool $enabled): string
    {
        return match ($name) {
            self::API => $enabled ? _T('REST API enabled') : _T('REST API disabled'),
            self::OPENID => $enabled ? _T('Sign in on other sites enabled') : _T('Sign in on other sites disabled'),
            default => $enabled ? _T('Webhooks enabled') : _T('Webhooks disabled')
        };
    }

    /**
     * Is a switch on in database?
     *
     * @param string $name Preference name
     */
    private function isStoredEnabled(string $name): bool
    {
        $stored = (string)$this->zdb->qb()
            ->select('val_pref')
            ->from(PREFIX_DB . Preferences::TABLE)
            ->where('nom_pref = :name')
            ->setParameter('name', $name)
            ->executeQuery()
            ->fetchOne();
        //PostgreSQL stores a false boolean as "f"
        return !in_array($stored, ['', '0', 'f'], strict: true);
    }
}
