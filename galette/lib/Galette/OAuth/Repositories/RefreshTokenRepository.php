<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Galette\Core\Db;
use Galette\OAuth\Entities\RefreshTokenEntity;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use Safe\DateTimeImmutable;

/**
 * Refresh tokens that have not been used yet
 *
 * Each one is bound to an access token, and goes away with it: revoking the
 * access from the interface revokes both.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public const string TABLE = 'oauth_refresh_tokens';

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Get a new refresh token
     */
    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    /**
     * Store a refresh token
     *
     * @param RefreshTokenEntityInterface $refreshTokenEntity Token
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->zdb->dbal->insert(PREFIX_DB . self::TABLE, [
            'token_hash' => hash('sha256', $refreshTokenEntity->getIdentifier()),
            'id_token' => (int)$refreshTokenEntity->getAccessToken()->getIdentifier(),
            'expiration_date' => $refreshTokenEntity->getExpiryDateTime()
                ->setTimezone((new DateTimeImmutable())->getTimezone())
                ->format('Y-m-d H:i:s')
        ]);
    }

    /**
     * Use a refresh token up
     *
     * @param string $tokenId Token identifier
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->zdb->dbal->delete(PREFIX_DB . self::TABLE, ['token_hash' => hash('sha256', $tokenId)]);
    }

    /**
     * Has a refresh token been used already?
     *
     * @param string $tokenId Token identifier
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->zdb->dbal->fetchOne(
            'SELECT id_token FROM ' . PREFIX_DB . self::TABLE . ' WHERE token_hash = ?',
            [hash('sha256', $tokenId)]
        ) === false;
    }
}
