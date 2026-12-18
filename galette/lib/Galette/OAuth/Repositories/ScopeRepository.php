<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Galette\Entity\OAuthClient;
use Galette\OAuth\Entities\ClientEntity;
use Galette\OAuth\Entities\ScopeEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Scopes applications may ask for, each within its own ones
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class ScopeRepository implements ScopeRepositoryInterface
{
    /**
     * Get a scope
     *
     * @param string $identifier Scope
     */
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $identifier !== '' && in_array($identifier, OAuthClient::SCOPES, strict: true)
            ? new ScopeEntity($identifier)
            : null;
    }

    /**
     * Get the scopes of a token: the ones the member has agreed to, as long as
     * the application can still have them
     *
     * @param ScopeEntityInterface[] $scopes         Scopes
     * @param string                 $grantType      Grant type
     * @param ClientEntityInterface  $clientEntity   Application
     * @param ?string                $userIdentifier Member id
     * @param ?string                $authCodeId     Authorization code identifier
     *
     * @return ScopeEntityInterface[]
     */
    public function finalizeScopes(
        array $scopes,
        string $grantType, //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- required by interface
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null, //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- required by interface
        ?string $authCodeId = null //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- required by interface
    ): array {
        $allowed = $clientEntity instanceof ClientEntity ? $clientEntity->client->getScopes() : [];
        $granted = array_values(array_filter(
            $scopes,
            static fn(ScopeEntityInterface $scope): bool => in_array($scope->getIdentifier(), $allowed, strict: true)
        ));
        if ($granted === []) {
            throw OAuthServerException::invalidScope(isset($scopes[0]) ? $scopes[0]->getIdentifier() : '');
        }
        return $granted;
    }
}
