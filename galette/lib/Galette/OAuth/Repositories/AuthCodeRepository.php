<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Galette\Core\Db;
use Galette\OAuth\Entities\AuthCodeEntity;
use Galette\OAuth\Entities\ClientEntity;
use Galette\OAuth\GrantContext;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use LogicException;
use Safe\DateTimeImmutable;

/**
 * Authorization codes that have not been used yet
 *
 * A code is removed once used, or once its member or its application is gone:
 * what is not stored is not valid.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    public const string TABLE = 'oauth_codes';

    /**
     * Seconds during which presenting a used code again is only refused: the
     * page applications get it on may be reloaded
     */
    public const int REPLAY_GRACE = 10;

    /**
     * Constructor
     *
     * @param Db           $zdb     Database instance
     * @param GrantContext $context Context of the request
     */
    public function __construct(private Db $zdb, private GrantContext $context)
    {
    }

    /**
     * Get a new authorization code
     */
    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    /**
     * Store an authorization code
     *
     * @param AuthCodeEntityInterface $authCodeEntity Code
     */
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $client = $authCodeEntity->getClient();
        if (!$client instanceof ClientEntity) {
            throw new LogicException('Unexpected application entity.');
        }

        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . PREFIX_DB . self::TABLE . ' WHERE expiration_date < ?',
            [(new DateTimeImmutable())->format('Y-m-d H:i:s')]
        );
        $this->zdb->dbal->insert(PREFIX_DB . self::TABLE, [
            'code_hash' => hash('sha256', $authCodeEntity->getIdentifier()),
            'id_client' => $client->client->getId(),
            'id_adh' => (int)$authCodeEntity->getUserIdentifier(),
            'expiration_date' => $authCodeEntity->getExpiryDateTime()
                ->setTimezone((new DateTimeImmutable())->getTimezone())
                ->format('Y-m-d H:i:s'),
            'nonce' => $this->context->nonce,
            'auth_time' => $this->context->auth_time
        ]);
    }

    /**
     * Use an authorization code up
     *
     * Two requests may have found the code valid: only the first one
     * gets its tokens, what the other one stored is rolled back. The code is kept
     * until it expires, to revoke what it gave if it is presented again.
     *
     * @param string $codeId Code identifier
     */
    public function revokeAuthCode(string $codeId): void
    {
        $row = $this->zdb->dbal->fetchAssociative(
            'SELECT nonce, auth_time FROM ' . PREFIX_DB . self::TABLE . ' WHERE code_hash = ?',
            [hash('sha256', $codeId)]
        );
        $used = $this->zdb->dbal->executeStatement(
            'UPDATE ' . PREFIX_DB . self::TABLE . ' SET family = ?, used_date = ? WHERE code_hash = ? AND family IS NULL',
            [$this->context->family, (new DateTimeImmutable())->format('Y-m-d H:i:s'), hash('sha256', $codeId)]
        );
        if ((int)$used !== 1) {
            throw OAuthServerException::invalidGrant('Authorization code has been revoked');
        }

        $this->context->from_code = true;
        $this->context->nonce = isset($row['nonce']) ? (string)$row['nonce'] : null;
        $this->context->auth_time = isset($row['auth_time']) ? (int)$row['auth_time'] : null;
    }

    /**
     * Has an authorization code been used already?
     *
     * @param string $codeId Code identifier
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        $row = $this->zdb->dbal->fetchAssociative(
            'SELECT family, used_date FROM ' . PREFIX_DB . self::TABLE . ' WHERE code_hash = ?',
            [hash('sha256', $codeId)]
        );
        if ($row === false) {
            return true;
        }
        if ($row['family'] !== null) {
            //just used: nothing more than a refusal
            $limit = (new DateTimeImmutable())->modify('-' . self::REPLAY_GRACE . ' seconds');
            if (new DateTimeImmutable((string)$row['used_date']) < $limit) {
                $this->context->replayed_family = (string)$row['family'];
                $this->context->replayed_code = true;
            }
            return true;
        }
        $this->context->family = RefreshTokenRepository::getNewFamily();
        return false;
    }
}
