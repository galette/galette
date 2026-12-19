<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth\Actions;

use Galette\Controllers\Attributes\Route;
use Galette\Entity\ApiToken;
use Galette\Entity\OAuthClient;
use Galette\OAuth\GrantContext;
use Galette\OAuth\Repositories\RefreshTokenRepository;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Safe\Exceptions\UrlException;
use stdClass;

use function Safe\base64_decode;
use function Safe\preg_match;

/**
 * Let an application give its access back, when a member signs out of it
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Revoke extends AbstractOAuthAction
{
    /**
     * Revoke the access an access token or a refresh token gives (RFC 7009)
     *
     * Also works with an expired access token. An unknown one is not an error:
     * there is nothing left to revoke.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'oauth.revoke', pattern: '/oauth/revoke', methods: ['POST'], requiresAuth: false)]
    public function __invoke(Request $request, Response $response): Response
    {
        if (!$this->factory->isEnabled()) {
            return $this->problem($response, 404);
        }
        $throttled = $this->refuseThrottled($response);
        if ($throttled !== null) {
            return $throttled;
        }

        $post = (array)$request->getParsedBody();
        $params = [];
        foreach (['token', 'client_id', 'client_secret'] as $name) {
            $params[$name] = is_string($post[$name] ?? null) ? $post[$name] : '';
        }
        //as on the token endpoint, what is posted comes first
        [$client_id, $client_secret] = $this->getBasicCredentials($request);
        $params['client_id'] = $params['client_id'] !== '' ? $params['client_id'] : $client_id;
        $params['client_secret'] = $params['client_secret'] !== '' ? $params['client_secret'] : $client_secret;

        try {
            foreach (['token', 'client_id'] as $name) {
                if ($params[$name] === '') {
                    throw OAuthServerException::invalidRequest($name);
                }
            }
            $client = OAuthClient::findByClientId($this->zdb, $params['client_id']);
            if ($client === null || $client->isConfidential() && !$client->isSecretValid($params['client_secret'])) {
                throw OAuthServerException::invalidClient($request);
            }
        } catch (OAuthServerException $e) {
            // no log: answered to the application
            return $this->refuse($e, $response);
        }

        $this->zdb->dbal->delete(PREFIX_DB . ApiToken::TABLE, [
            'token_hash' => ApiToken::hash($params['token']),
            OAuthClient::PK => $client->getId()
        ]);
        $refresh_token_id = $this->factory->getRefreshTokenId($params['token'], $client->getClientId());
        if ($refresh_token_id !== null) {
            (new RefreshTokenRepository($this->zdb, new GrantContext()))->revokeAccess($refresh_token_id);
        }
        return $this->json($response, new stdClass());
    }

    /**
     * Get the credentials an application sent in the Authorization header
     *
     * @param Request $request Request
     *
     * @return array{string, string} Identifier and secret, empty when there is none
     */
    private function getBasicCredentials(Request $request): array
    {
        if (preg_match('~^Basic +([a-z0-9+/]+=*)$~iD', $request->getHeaderLine('Authorization'), $matches) !== 1) {
            return ['', ''];
        }
        try {
            $credentials = explode(':', base64_decode($matches[1] ?? '', strict: true), 2);
        } catch (UrlException) {
            // no log: answered to the application as missing credentials
            return ['', ''];
        }
        return count($credentials) === 2 ? $credentials : ['', ''];
    }
}
