<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Galette\Core\Db;
use Galette\Entity\Adherent;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\Repositories\AuthCodeRepository;
use Safe\DateTimeImmutable;
use Throwable;

/**
 * What members agreed to give each application, and the accesses that came out of it
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Consents
{
    public const string TABLE = 'oauth_consents';

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Has a member already agreed to give all of this to an application?
     *
     * Never for a public one: nothing proves it is the one the member agreed for.
     *
     * @param OAuthClient  $client Application
     * @param int          $id_adh Member id
     * @param list<string> $scopes Scopes
     */
    public function covers(OAuthClient $client, int $id_adh, array $scopes): bool
    {
        return $client->isConfidential() && array_diff($scopes, $this->getScopes($client, $id_adh)) === [];
    }

    /**
     * Remember that a member agreed, along with what they agreed to before
     *
     * @param OAuthClient  $client Application
     * @param int          $id_adh Member id
     * @param list<string> $scopes Scopes
     */
    public function remember(OAuthClient $client, int $id_adh, array $scopes): void
    {
        if (!$client->isConfidential()) {
            return;
        }

        $scopes = array_unique([...$this->getScopes($client, $id_adh), ...$scopes]);
        $key = [Adherent::PK => $id_adh, OAuthClient::PK => $client->getId()];
        $values = [
            'scopes' => implode(' ', $scopes),
            'consent_date' => (new DateTimeImmutable())->format('Y-m-d H:i:s')
        ];
        $table = PREFIX_DB . self::TABLE;
        $exists = $this->zdb->dbal->fetchOne(
            'SELECT COUNT(*) FROM ' . $table . ' WHERE id_adh = ? AND id_client = ?',
            array_values($key)
        );
        if ((int)$exists === 0) {
            try {
                $this->zdb->dbal->insert($table, $key + $values);
                return;
            } catch (UniqueConstraintViolationException) {
                // no log: the member clicked twice, the other answer has just been stored
            }
        }
        $this->zdb->dbal->update($table, $values, $key);
    }

    /**
     * Take everything a member gave an application back
     *
     * @param int $id_client Application id
     * @param int $id_adh    Member id
     */
    public function revoke(int $id_client, int $id_adh): void
    {
        $this->delete([OAuthClient::PK => $id_client, Adherent::PK => $id_adh]);
    }

    /**
     * Take everything an application has been given back
     *
     * @param OAuthClient $client Application
     */
    public function revokeAll(OAuthClient $client): void
    {
        $this->delete([OAuthClient::PK => $client->getId()]);
    }

    /**
     * End the accesses of all applications to the data of a member, that have to
     * ask again; what the member agreed to is kept
     *
     * @param int $id_adh Member id
     */
    public function endAccesses(int $id_adh): void
    {
        //codes that have not been exchanged yet would give a new access
        $this->zdb->dbal->delete(PREFIX_DB . AuthCodeRepository::TABLE, [Adherent::PK => $id_adh]);
        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . PREFIX_DB . ApiToken::TABLE . ' WHERE id_adh = ? AND id_client IS NOT NULL',
            [$id_adh]
        );
    }

    /**
     * Get the applications a member gave an access to, or signed in on
     *
     * @param int $id_adh Member id
     *
     * @return list<array{client: OAuthClient, scopes: list<string>, since: string, last_used: ?string}>
     */
    public function getList(int $id_adh): array
    {
        $found = [];
        $consents = $this->zdb->dbal->fetchAllAssociative(
            'SELECT id_client, scopes, consent_date FROM ' . PREFIX_DB . self::TABLE . ' WHERE id_adh = ?',
            [$id_adh]
        );
        foreach ($consents as $row) {
            $found[(int)$row['id_client']] = [
                'scopes' => explode(' ', (string)$row['scopes']),
                'since' => (string)$row['consent_date'],
                'last_used' => null
            ];
        }
        foreach (ApiToken::getList($this->zdb, $id_adh) as $token) {
            $id = $token->getApplicationId();
            if ($id === null) {
                continue;
            }
            $entry = $found[$id] ?? ['scopes' => [], 'since' => $token->getCreationDate(), 'last_used' => null];
            $entry['scopes'] = array_values(array_unique([...$entry['scopes'], ...$token->getScopes()]));
            $entry['since'] = min($entry['since'], $token->getCreationDate());
            //an application that only signs members in may never read anything afterwards
            $entry['last_used'] = max($entry['last_used'], $token->getLastUsedDate(), $token->getCreationDate());
            $found[$id] = $entry;
        }

        $list = [];
        foreach (OAuthClient::getList($this->zdb) as $id => $client) {
            if (isset($found[$id])) {
                $list[] = ['client' => $client] + $found[$id];
            }
        }
        return $list;
    }

    /**
     * Get the scopes a member agreed to
     *
     * @param OAuthClient $client Application
     * @param int         $id_adh Member id
     *
     * @return list<string>
     */
    private function getScopes(OAuthClient $client, int $id_adh): array
    {
        $scopes = $this->zdb->dbal->fetchOne(
            'SELECT scopes FROM ' . PREFIX_DB . self::TABLE . ' WHERE id_adh = ? AND id_client = ?',
            [$id_adh, $client->getId()]
        );
        return $scopes === false ? [] : explode(' ', (string)$scopes);
    }

    /**
     * Remove consents, tokens and codes
     *
     * @param array<string, int> $criteria Columns and their values
     */
    private function delete(array $criteria): void
    {
        //all or nothing: an access left behind would not be listed anymore
        $this->zdb->beginTransaction();
        try {
            foreach ([self::TABLE, AuthCodeRepository::TABLE, ApiToken::TABLE] as $table) {
                $this->zdb->dbal->delete(PREFIX_DB . $table, $criteria);
            }
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }
    }
}
