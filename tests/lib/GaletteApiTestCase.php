<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests;

use Galette\Core\Preferences;
use Galette\Core\SlimApp;
use Galette\Entity\ApiToken;
use Psr\Http\Message\ResponseInterface;

use function Safe\json_decode;

/**
 * REST API tests case main class
 *
 * The API application is built next to the web one, on the same database
 * connection, so that it sees what tests create in their transaction.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class GaletteApiTestCase extends GaletteTestCase
{
    /** @var \Slim\App<\Psr\Container\ContainerInterface> */
    protected \Slim\App $api;
    protected \DI\Container $api_container;

    /**
     * Build the API application
     *
     * @param bool $enabled Whether the API feature flag is on
     * @param bool $setting Whether the API is enabled in the preferences
     */
    protected function buildApi(bool $enabled = true, bool $setting = true): void
    {
        $this->assertTrue($this->preferences->updateApiEnabled($setting));
        $this->assertTrue($this->preferences->storeFeatureFlags($enabled ? ['api'] : []));

        //always set by web servers, invalid tokens are counted by address
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $gapp = new SlimApp(plugins: $this->plugins, mode: SlimApp::MODE_API, zdb: $this->zdb);
        $gapp->configureApi(logger: null);
        $this->api = $gapp->getApp();
        $this->api_container = $gapp->getContainer();
    }

    /**
     * Enable or disable the API in the preferences, for both applications
     *
     * @param bool $enabled Whether the API is enabled
     */
    protected function setApiEnabled(bool $enabled): void
    {
        foreach ([$this->preferences, $this->api_container->get(Preferences::class)] as $preferences) {
            $this->assertTrue($preferences->updateApiEnabled($enabled));
        }
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        parent::tearDown();
    }

    /**
     * Create a token for a member
     *
     * @param int                 $id_adh     Member id
     * @param array<string>       $scopes     Scopes
     * @param ?\DateTimeImmutable $expiration Expiration date
     * @param string              $addresses  Allowed addresses, any when empty
     *
     * @return string The token itself
     */
    protected function createToken(
        int $id_adh,
        array $scopes = [ApiToken::SCOPE_READ],
        ?\DateTimeImmutable $expiration = null,
        string $addresses = ''
    ): string {
        $token = (new ApiToken($this->zdb))
            ->setMemberId($id_adh)
            ->setName('Tests')
            ->setScopes($scopes)
            ->setExpirationDate($expiration)
            ->setAllowedAddresses($addresses);
        $this->assertTrue($token->save());
        return self::notNull($token->getToken());
    }

    /**
     * Send a request to the API
     *
     * @param string                $path    Path, after /api/v1
     * @param ?string               $token   Bearer token, if any
     * @param string                $method  HTTP method
     * @param array<string, string> $query   Query parameters
     * @param array<string, string> $headers Additional headers
     */
    protected function apiRequest(
        string $path,
        ?string $token = null,
        string $method = 'GET',
        array $query = [],
        array $headers = []
    ): ResponseInterface {
        $uri = (new \Slim\Psr7\Factory\UriFactory())->createUri(
            SlimApp::API_PATH . SlimApp::API_VERSION_PATH . $path
            . ($query !== [] ? '?' . http_build_query($query) : '')
        );
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest($method, $uri);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $this->api->handle($request);
        $this->assertDocumented($method, $path, $response);
        return $response;
    }

    /**
     * Check an answer is the one the OpenAPI description documents
     *
     * Requests out of the description, kept for unknown routes, are not checked.
     *
     * @param string            $method   HTTP method
     * @param string            $path     Path, after /api/v1
     * @param ResponseInterface $response Response
     */
    protected function assertDocumented(string $method, string $path, ResponseInterface $response): void
    {
        $operation = OpenApiSpecification::findOperation($method, $path);
        if ($operation === null) {
            //requests to unknown routes; known ones are all documented, see Api\Specification tests
            return;
        }

        $status = $response->getStatusCode();
        $content_type = $response->getHeaderLine('Content-Type');
        $schema = OpenApiSpecification::getResponseSchema($operation, $status, $content_type);
        $this->assertNotNull(
            $schema,
            sprintf('%d %s answer of %s %s is not documented', $status, $content_type, $method, $path)
        );

        //objects are kept as such: an empty one is not an empty list
        $body = json_decode((string)$response->getBody());
        $this->assertSame(
            [],
            OpenApiSpecification::validate($body, $schema),
            sprintf('%d answer of %s %s does not match its description', $status, $method, $path)
        );
    }

    /**
     * Decode a JSON response body
     *
     * @param ResponseInterface $response Response
     *
     * @return array<string, mixed>
     */
    protected function decode(ResponseInterface $response): array
    {
        $decoded = json_decode((string)$response->getBody(), associative: true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /**
     * Assert response is a problem with given status
     *
     * @param ResponseInterface $response Response
     * @param int               $status   Expected status
     *
     * @return array<string, mixed> Problem
     */
    protected function assertProblem(ResponseInterface $response, int $status): array
    {
        $this->assertSame($status, $response->getStatusCode(), (string)$response->getBody());
        $this->assertSame(\Galette\Api\ErrorRenderer::CONTENT_TYPE, $response->getHeaderLine('Content-Type'));
        $problem = $this->decode($response);
        $this->assertSame($status, $problem['status']);
        return $problem;
    }
}
