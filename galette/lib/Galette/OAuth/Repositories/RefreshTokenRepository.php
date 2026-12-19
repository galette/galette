<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Entity\ApiToken;
use Galette\OAuth\Entities\RefreshTokenEntity;
use Galette\OAuth\GrantContext;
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
     * Seconds during which presenting a used token again is only refused: an
     * application that did not get the answer, or sent its request twice
     */
    public const int REPLAY_GRACE = 30;
    /** Same, for an authorization code: the page applications get it on may be reloaded */
    public const int CODE_REPLAY_GRACE = 10;
    private const int FAMILY_LENGTH = 32;

    /**
     * Constructor
     *
     * @param Db           $zdb     Database instance
     * @param GrantContext $context Context of the token request
     */
    public function __construct(private Db $zdb, private GrantContext $context)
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
     * Get a new family, for an access the member has just given
     */
    public static function getNewFamily(): string
    {
        return bin2hex(random_bytes(self::FAMILY_LENGTH / 2));
    }

    /**
     * Store a refresh token
     *
     * @param RefreshTokenEntityInterface $refreshTokenEntity Token
     */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        //the family is part of the token: one used up is no longer stored
        $family = $this->context->family ?? self::getNewFamily();
        $refreshTokenEntity->setIdentifier($family . $refreshTokenEntity->getIdentifier());

        $this->zdb->dbal->insert(PREFIX_DB . self::TABLE, [
            'token_hash' => hash('sha256', $refreshTokenEntity->getIdentifier()),
            'family' => $family,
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
        $revoked = $this->zdb->dbal->fetchOne(
            'SELECT id_token FROM ' . PREFIX_DB . self::TABLE . ' WHERE token_hash = ?',
            [hash('sha256', $tokenId)]
        ) === false;

        $family = substr($tokenId, 0, self::FAMILY_LENGTH);
        if ($revoked) {
            $this->context->replayed_family = $family;
        } else {
            $this->context->family = $family;
        }
        return $revoked;
    }

    /**
     * Revoke the access a used refresh token belonged to, or a used code gave,
     * once it has been presented again: nothing tells the application from
     * whoever stole it
     */
    public function revokeReplayed(): void
    {
        if ($this->context->replayed_family === null) {
            return;
        }

        [$what, $grace] = $this->context->replayed_code
            ? ['an authorization code', self::CODE_REPLAY_GRACE]
            : ['a refresh token', self::REPLAY_GRACE];
        $ids = $this->zdb->dbal->fetchFirstColumn(
            'SELECT t.id_token FROM ' . PREFIX_DB . self::TABLE . ' r INNER JOIN ' . PREFIX_DB . ApiToken::TABLE
            . ' t ON t.id_token = r.id_token WHERE r.family = ? AND t.creation_date < ?',
            [
                $this->context->replayed_family,
                (new DateTimeImmutable())->modify('-' . $grace . ' seconds')->format('Y-m-d H:i:s')
            ]
        );
        foreach ($ids as $id) {
            $this->zdb->dbal->delete(PREFIX_DB . ApiToken::TABLE, [ApiToken::PK => (int)$id]);
            Analog::log(
                sprintf('API token #%1$d revoked: %2$s already used has been presented again.', $id, $what),
                Analog::WARNING
            );
        }
    }
}
