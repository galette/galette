<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Closure;
use Galette\OAuth\Entities\ClientEntity;
use Galette\OAuth\Entities\ScopeEntity;
use Galette\OAuth\MemberAccess;
use Galette\OAuth\ServerFactory;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Scopes applications may ask for, each within its own ones
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ScopeRepository implements ScopeRepositoryInterface
{
    /**
     * Constructor
     *
     * @param list<string>                $enabled   Scopes applications may be given
     * @param MemberAccess                $access    Who can use applications
     * @param Closure(list<string>): bool $can_issue Can an access with these scopes be given for now?
     */
    public function __construct(private array $enabled, private MemberAccess $access, private Closure $can_issue)
    {
    }

    /**
     * Get a scope
     *
     * @param string $identifier Scope
     */
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $identifier !== '' && in_array($identifier, $this->enabled, strict: true)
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
        ?string $userIdentifier = null,
        ?string $authCodeId = null //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- required by interface
    ): array {
        //things may have changed since the member signed in: dues, or who can use the application
        if ($clientEntity instanceof ClientEntity && !$this->access->isAllowed($clientEntity->client, (int)$userIdentifier)) {
            throw OAuthServerException::invalidGrant('The member can no longer use this application.');
        }
        $allowed = $clientEntity instanceof ClientEntity
            ? array_intersect($clientEntity->client->getScopes(), $this->enabled)
            : [];
        $granted = array_values(array_filter(
            $scopes,
            static fn(ScopeEntityInterface $scope): bool => in_array($scope->getIdentifier(), $allowed, strict: true)
        ));
        if ($granted === []) {
            throw OAuthServerException::invalidScope(isset($scopes[0]) ? $scopes[0]->getIdentifier() : '');
        }
        if (!($this->can_issue)(array_map(static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(), $granted))) {
            throw ServerFactory::disabled();
        }
        return $granted;
    }
}
