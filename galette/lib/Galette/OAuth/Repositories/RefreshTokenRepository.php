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
use Galette\Entity\OAuthClient;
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
     * The access token it was bound to has just been removed, and it went along.
     * It is remembered, bound to nothing, as long as presenting it again is only
     * refused: the delay runs from here, whatever happens to the next ones.
     *
     * @param string $tokenId Token identifier
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        $hash = hash('sha256', $tokenId);
        $this->zdb->dbal->delete(PREFIX_DB . self::TABLE, ['token_hash' => $hash]);
        $this->zdb->dbal->insert(PREFIX_DB . self::TABLE, [
            'token_hash' => $hash,
            'family' => self::getFamily($tokenId),
            'expiration_date' => (new DateTimeImmutable())
                ->modify('+' . self::REPLAY_GRACE . ' seconds')
                ->format('Y-m-d H:i:s')
        ]);
    }

    /**
     * Get the family a refresh token belongs to
     *
     * @param string $tokenId Token identifier
     */
    private static function getFamily(string $tokenId): string
    {
        return substr($tokenId, 0, self::FAMILY_LENGTH);
    }

    /**
     * Has a refresh token been used already?
     *
     * @param string $tokenId Token identifier
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $row = $this->zdb->dbal->fetchAssociative(
            'SELECT id_token, expiration_date FROM ' . PREFIX_DB . self::TABLE . ' WHERE token_hash = ?',
            [hash('sha256', $tokenId)]
        );
        if ($row !== false && $row['id_token'] !== null) {
            $this->context->family = self::getFamily($tokenId);
            return false;
        }
        //used a few seconds ago: nothing more than a refusal
        if ($row === false || new DateTimeImmutable((string)$row['expiration_date']) < new DateTimeImmutable()) {
            $this->context->replayed_family = self::getFamily($tokenId);
        }
        return true;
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

        $what = $this->context->replayed_code ? 'an authorization code' : 'a refresh token';
        foreach ($this->revokeFamily($this->context->replayed_family) as $id) {
            Analog::log(
                sprintf('API token #%1$d revoked: %2$s already used has been presented again.', $id, $what),
                Analog::WARNING
            );
        }
    }

    /**
     * Is a refresh token stored, for an access given to an application?
     *
     * @param string $tokenId   Token identifier
     * @param string $client_id Identifier of the application
     */
    public function belongsTo(string $tokenId, string $client_id): bool
    {
        //one that has just been used is bound to nothing, the next one of its family is
        return $this->zdb->dbal->fetchOne(
            'SELECT 1 FROM ' . PREFIX_DB . self::TABLE . ' presented'
            . ' INNER JOIN ' . PREFIX_DB . self::TABLE . ' usable ON usable.family = presented.family'
            . ' INNER JOIN ' . PREFIX_DB . ApiToken::TABLE . ' token ON token.' . ApiToken::PK . ' = usable.id_token'
            . ' INNER JOIN ' . PREFIX_DB . OAuthClient::TABLE . ' client ON client.' . OAuthClient::PK . ' = token.' . OAuthClient::PK
            . ' WHERE presented.token_hash = ? AND client.client_id = ?',
            [hash('sha256', $tokenId), $client_id]
        ) !== false;
    }

    /**
     * Revoke the access a refresh token gives, or gave before it was used
     *
     * @param string $tokenId Token identifier
     */
    public function revokeAccess(string $tokenId): void
    {
        $this->revokeFamily(self::getFamily($tokenId));
    }

    /**
     * Revoke what is left of a family
     *
     * A refresh running meanwhile replaces the access token read here by a new
     * one, stored by the time the old one is found missing: look again until
     * nothing new shows up.
     *
     * @param string $family Family
     *
     * @return list<int> Identifiers of the access tokens removed, refresh tokens go along
     */
    private function revokeFamily(string $family): array
    {
        $seen = [];
        $removed = [];
        do {
            $ids = array_diff(
                array_map(
                    static fn(mixed $id): int => (int)$id,
                    $this->zdb->dbal->fetchFirstColumn(
                        'SELECT id_token FROM ' . PREFIX_DB . self::TABLE . ' WHERE family = ? AND id_token IS NOT NULL',
                        [$family]
                    )
                ),
                $seen
            );
            foreach ($ids as $id) {
                $seen[] = $id;
                //waits for the refresh that is replacing it, if any
                if ((int)$this->zdb->dbal->delete(PREFIX_DB . ApiToken::TABLE, [ApiToken::PK => $id]) > 0) {
                    $removed[] = $id;
                }
            }
        } while ($ids !== []);
        return $removed;
    }
}
