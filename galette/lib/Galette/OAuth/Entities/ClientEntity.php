<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Entities;

use Galette\Entity\OAuthClient;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * Application, as league/oauth2-server handles it
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class ClientEntity implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    /**
     * Constructor
     *
     * @param OAuthClient $client Stored application
     */
    public function __construct(public readonly OAuthClient $client)
    {
        $identifier = $client->getClientId();
        if ($identifier === '') {
            throw new \InvalidArgumentException('Application has no identifier.');
        }
        $this->setIdentifier($identifier);
        $this->name = $client->getName();
        $this->redirectUri = $client->getRedirectUris();
        $this->isConfidential = $client->isConfidential();
    }
}
