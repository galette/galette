<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\Db;
use Galette\Entity\OAuthClient;
use RKA\Session;
use Safe\Exceptions\UrlException;
use Slim\Routing\RouteParser;

use function Safe\parse_url;

/**
 * Application a member is signing in for, while they are on the login page
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class PendingAuthorization
{
    /**
     * Constructor
     *
     * @param Db            $zdb         Database instance
     * @param Session       $session     Session
     * @param RouteParser   $routeparser Route parser
     * @param ServerFactory $factory     Authorization server factory
     */
    public function __construct(
        private Db $zdb,
        private Session $session,
        private RouteParser $routeparser,
        private ServerFactory $factory
    ) {
    }

    /**
     * Is the member signing in for an application?
     */
    public function isWaiting(): bool
    {
        return $this->getClient() !== null;
    }

    /**
     * Get the application that sent the member here
     */
    private function getClient(): ?OAuthClient
    {
        $page = $this->session->urlRedirect ?? null;
        if (!is_string($page) || !$this->factory->isEnabled()) {
            return null;
        }
        try {
            /** @var array{path?: string, query?: string} $parts */
            $parts = parse_url($page);
        } catch (UrlException) {
            // no log: not the address of the page we look for
            return null;
        }
        if (($parts['path'] ?? '') !== $this->routeparser->urlFor('oauthAuthorize')) {
            return null;
        }
        parse_str((string)($parts['query'] ?? ''), $query);
        $client_id = $query['client_id'] ?? null;
        $client = is_string($client_id) ? OAuthClient::findByClientId($this->zdb, $client_id) : null;
        return $client?->isActive() === true ? $client : null;
    }
}
