<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Galette\Core\Db;
use Galette\Entity\ApiToken;
use Galette\OAuth\Entities\AccessTokenEntity;
use Galette\OAuth\Entities\ClientEntity;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use LogicException;
use RuntimeException;
use Safe\DateTimeImmutable;

/**
 * Access tokens of applications, stored along with personal API tokens
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Get a new access token
     *
     * @param ClientEntityInterface  $clientEntity   Application
     * @param ScopeEntityInterface[] $scopes         Scopes
     * @param ?string                $userIdentifier Member id
     */
    public function getNewToken(
        ClientEntityInterface $clientEntity,
        array $scopes,
        ?string $userIdentifier = null
    ): AccessTokenEntityInterface {
        $token = new AccessTokenEntity();
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        if ($userIdentifier !== null && $userIdentifier !== '') {
            $token->setUserIdentifier($userIdentifier);
        }
        return $token;
    }

    /**
     * Store an access token
     *
     * @param AccessTokenEntityInterface $accessTokenEntity Token
     */
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $client = $accessTokenEntity->getClient();
        if (!$accessTokenEntity instanceof AccessTokenEntity || !$client instanceof ClientEntity) {
            throw new LogicException('Unexpected access token or application entity.');
        }

        $this->purge();

        $token = (new ApiToken($this->zdb))
            ->setMemberId((int)$accessTokenEntity->getUserIdentifier())
            ->setClient($client->client)
            ->setScopes(array_map(
                static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $accessTokenEntity->getScopes()
            ))
            ->setExpirationDate($accessTokenEntity->getExpiryDateTime());
        $raw = $token->save() ? $token->getToken() : null;
        if ($raw === null) {
            throw new RuntimeException('Access token cannot be stored.');
        }

        //refresh tokens are bound to this identifier
        $accessTokenEntity->setIdentifier((string)$token->getId());
        $accessTokenEntity->setToken($raw);
    }

    /**
     * Revoke an access token, along with its refresh token
     *
     * Called with the token a refresh replaces. Two requests may have found the
     * refresh token valid: only the one that removes it gets a new one.
     *
     * @param string $tokenId Token identifier
     */
    public function revokeAccessToken(string $tokenId): void
    {
        $removed = $this->zdb->dbal->delete(PREFIX_DB . ApiToken::TABLE, [ApiToken::PK => (int)$tokenId]);
        if ((int)$removed !== 1) {
            throw OAuthServerException::invalidRefreshToken('Token has been revoked');
        }
    }

    /**
     * Has an access token been revoked?
     *
     * @param string $tokenId Token identifier
     */
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return $this->zdb->dbal->fetchOne(
            'SELECT id_token FROM ' . PREFIX_DB . ApiToken::TABLE . ' WHERE id_token = ?',
            [(int)$tokenId]
        ) === false;
    }

    /**
     * Remove what can no longer be used: expired refresh tokens, then expired
     * access tokens no refresh token is bound to
     */
    private function purge(): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . PREFIX_DB . RefreshTokenRepository::TABLE . ' WHERE expiration_date < ?',
            [$now]
        );
        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . PREFIX_DB . ApiToken::TABLE
            . ' WHERE id_client IS NOT NULL AND expiration_date < ? AND id_token NOT IN ('
            . 'SELECT id_token FROM ' . PREFIX_DB . RefreshTokenRepository::TABLE . ' WHERE id_token IS NOT NULL)',
            [$now]
        );
    }
}
