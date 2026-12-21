<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\EmergencyActions as Actions;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\Consents;
use Galette\OAuth\Repositories\AuthCodeRepository;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use Galette\Tests\GaletteApiTestCase;
use Safe\DateTimeImmutable;

/**
 * Emergency actions tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmergencyActions extends GaletteApiTestCase
{
    protected int $seed = 20261221150000;

    /**
     * Get the actions
     */
    private function getActions(): Actions
    {
        return $this->container->get(Actions::class);
    }

    /**
     * Count rows of a table
     *
     * @param string $table Table name, without prefix
     */
    private function countRows(string $table): int
    {
        return (int)$this->zdb->dbal->fetchOne('SELECT COUNT(*) FROM ' . PREFIX_DB . $table);
    }

    /**
     * Last history entry
     *
     * @return array{action: string, argument: string}
     */
    private function getLastHistory(): array
    {
        $row = self::notNull(
            $this->zdb->dbal->fetchAssociative(
                'SELECT action_log, text_log FROM ' . PREFIX_DB . History::TABLE . ' ORDER BY id_log DESC'
            ) ?: null
        );
        return ['action' => (string)$row['action_log'], 'argument' => (string)$row['text_log']];
    }

    /**
     * Closing every session stores when, and keeps the given one open
     */
    public function testCloseSessions(): void
    {
        $this->logSuperAdmin();
        $before = time();
        $this->assertTrue($this->getActions()->closeSessions($this->login));

        $this->preferences->load();
        $since = $this->preferences->pref_sessions_valid_from;
        $this->assertGreaterThanOrEqual($before, $since);
        $this->assertLessThanOrEqual(time(), $since);
        $this->assertSame('All sessions closed', $this->getLastHistory()['action']);

        $this->session->login = $this->login;
        $this->assertTrue(Login::fromSession($this->session, $this->zdb, $this->i18n)->isSuperAdmin());

        //from the command line, there is no session to keep
        $this->assertTrue($this->getActions()->closeSessions());
    }

    /**
     * Every API access is revoked, applications stay
     */
    public function testRevokeApiAccesses(): void
    {
        $member = $this->getMemberOne();
        $id_adh = (int)$member->id;
        $this->createToken($id_adh);
        $this->createToken($id_adh);

        $client = self::notNull(OAuthClient::findByClientId($this->zdb, 'galette-mobile'));
        $application = (new ApiToken($this->zdb))
            ->setMemberId($id_adh)
            ->setName('Galette Mobile')
            ->setScopes([ApiToken::SCOPE_READ])
            ->setClient($client);
        $this->assertTrue($application->save());
        $expiration = (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');
        $this->zdb->dbal->insert(PREFIX_DB . RefreshTokenRepository::TABLE, [
            'token_hash' => hash('sha256', 'refresh'),
            'family' => str_repeat('a', 32),
            'id_token' => $application->getId(),
            'expiration_date' => $expiration,
        ]);
        //used a few seconds ago
        $this->zdb->dbal->insert(PREFIX_DB . RefreshTokenRepository::TABLE, [
            'token_hash' => hash('sha256', 'used'),
            'family' => str_repeat('a', 32),
            'expiration_date' => $expiration,
        ]);
        $this->zdb->dbal->insert(PREFIX_DB . AuthCodeRepository::TABLE, [
            'code_hash' => hash('sha256', 'code'),
            'id_client' => $client->getId(),
            'id_adh' => $id_adh,
            'expiration_date' => $expiration,
        ]);

        //members signed in would otherwise give it a new access without being asked
        $this->zdb->dbal->insert(PREFIX_DB . Consents::TABLE, [
            'id_client' => $client->getId(),
            'id_adh' => $id_adh,
            'scopes' => ApiToken::SCOPE_READ,
            'consent_date' => $expiration,
        ]);

        $actions = $this->getActions();
        $this->assertSame(3, $actions->countApiAccesses());

        $this->logSuperAdmin();
        $this->assertSame(3, $actions->revokeApiAccesses());
        $this->assertSame(0, $actions->countApiAccesses());
        $this->assertSame(0, $this->countRows(RefreshTokenRepository::TABLE));
        $this->assertSame(0, $this->countRows(AuthCodeRepository::TABLE));
        $this->assertSame(0, $this->countRows(Consents::TABLE));
        $this->assertNotNull(OAuthClient::findByClientId($this->zdb, 'galette-mobile'));
        $this->assertSame(
            ['action' => 'All API accesses revoked', 'argument' => '3 tokens'],
            $this->getLastHistory()
        );

        //nothing left
        $this->assertSame(0, $actions->revokeApiAccesses());
    }
}
