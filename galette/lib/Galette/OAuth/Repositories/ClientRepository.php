<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Repositories;

use Galette\Core\Db;
use Galette\Entity\OAuthClient;
use Galette\OAuth\Entities\ClientEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/**
 * Applications allowed to ask members for an access
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ClientRepository implements ClientRepositoryInterface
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
     * Get an application, unless it has been turned off
     *
     * @param string $clientIdentifier Application identifier
     */
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $client = OAuthClient::findByClientId($this->zdb, $clientIdentifier);
        return $client?->isActive() === true ? new ClientEntity($client) : null;
    }

    /**
     * Check the secret of an application
     *
     * @param string  $clientIdentifier Application identifier
     * @param ?string $clientSecret     Secret
     * @param ?string $grantType        Grant type
     */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool //phpcs:ignore SlevomatCodingStandard.Functions.UnusedParameter.UnusedParameter -- required by interface
    {
        $client = OAuthClient::findByClientId($this->zdb, $clientIdentifier);
        return $client?->isActive() === true && $client->isSecretValid($clientSecret ?? '');
    }
}
