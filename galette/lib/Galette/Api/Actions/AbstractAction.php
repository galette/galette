<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions;

use Galette\Api\Middleware\TokenAuthentication;
use Galette\Api\Problem;
use Galette\Entity\ApiToken;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

use function Safe\json_encode;

/**
 * Base API action
 *
 * One class per endpoint, its route declared on __invoke().
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractAction
{
    public const string CONTENT_TYPE = 'application/json';

    /** Highest identifier databases accept */
    protected const int MAX_ID = 2147483647;
    /** Identifiers in paths: a longer one does not exist, and databases would not accept it */
    protected const string ID_PATTERN = '\d{1,9}';

    /**
     * Write data as JSON to the response
     *
     * @param Response $response Response
     * @param mixed    $data     Data to send
     * @param int      $status   HTTP status code
     */
    protected function json(Response $response, mixed $data, int $status = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE);
    }

    /**
     * Write a problem to the response
     *
     * @param Response $response Response
     * @param int      $status   HTTP status code
     * @param ?string  $detail   Explanation
     */
    protected function problem(Response $response, int $status, ?string $detail = null): Response
    {
        return Problem::fromStatus($status, $detail)->toResponse($response);
    }

    /**
     * Get the token the request has been authenticated with
     *
     * @param Request $request Request
     */
    protected function getToken(Request $request): ApiToken
    {
        $token = $request->getAttribute(TokenAuthentication::ATTRIBUTE);
        if (!$token instanceof ApiToken) {
            throw new RuntimeException('Request has not been authenticated.');
        }
        return $token;
    }
}
