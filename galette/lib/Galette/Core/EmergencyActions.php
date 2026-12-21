<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Entity\ApiToken;
use Galette\OAuth\Consents;
use Galette\OAuth\Repositories\AuthCodeRepository;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use Throwable;

/**
 * What cannot wait once an account or an access is compromised
 *
 * Both actions cannot be undone; applications stay declared.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmergencyActions
{
    /**
     * Constructor
     *
     * @param Db          $zdb         Database
     * @param Preferences $preferences Preferences
     * @param History     $history     History
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly History $history
    ) {
    }

    /**
     * Close every session at its next request, but the given one
     *
     * Session files are not removed: that works whatever they are stored in,
     * on shared hostings too.
     *
     * @param ?Login $current Session to keep open, if any
     */
    public function closeSessions(?Login $current = null): bool
    {
        $now = time();
        if (!$this->preferences->updateSessionsValidFrom($now)) {
            return false;
        }
        $current?->keepOpenSince($now);
        $this->record(_T('All sessions closed'));
        return true;
    }

    /**
     * Number of API accesses, personal tokens and applications ones
     */
    public function countApiAccesses(): int
    {
        return (int)$this->zdb->qb()
            ->select('COUNT(*)')
            ->from(PREFIX_DB . ApiToken::TABLE)
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * Revoke every API access: personal tokens, applications accesses, their
     * refresh tokens, authorization codes not used yet, and what members agreed to
     *
     * @return int Number of revoked tokens
     *
     * @throws Throwable When nothing could be revoked
     */
    public function revokeApiAccesses(): int
    {
        $this->zdb->beginTransaction();
        try {
            //refresh tokens go along with their access
            $count = $this->zdb->dbal->executeStatement('DELETE FROM ' . PREFIX_DB . ApiToken::TABLE);
            //the ones kept a few seconds once used, to detect a replay
            $this->zdb->dbal->executeStatement('DELETE FROM ' . PREFIX_DB . RefreshTokenRepository::TABLE);
            $this->zdb->dbal->executeStatement('DELETE FROM ' . PREFIX_DB . AuthCodeRepository::TABLE);
            //applications would otherwise silently get a new access from members still signed in
            $this->zdb->dbal->executeStatement('DELETE FROM ' . PREFIX_DB . Consents::TABLE);
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }

        $count = (int)$count;
        $this->record(
            _T('All API accesses revoked'),
            sprintf(_Tn('%1$d token', '%1$d tokens', $count), $count)
        );
        return $count;
    }

    /**
     * Keep track of an action, that is done whatever happens here
     *
     * @param string $action   Action
     * @param string $argument Argument
     */
    private function record(string $action, string $argument = ''): void
    {
        try {
            $this->history->add($action, $argument);
        } catch (Throwable) {
            //no log: History::add() has logged it before rethrowing
        }
    }
}
