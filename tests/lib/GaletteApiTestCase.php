<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests;

use Galette\Api\PluginsSpecification;
use Galette\Core\Plugins\ApiProviderInterface;
use Galette\Core\Preferences;
use Galette\Core\Routing\RouteLoader;
use Galette\Core\SlimApp;
use Galette\Entity\ApiToken;
use Psr\Http\Message\ResponseInterface;

use function Safe\json_decode;
use function Safe\preg_match;
use function Safe\preg_replace;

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
     * @param bool $setting Whether the API is enabled in the preferences
     */
    protected function buildApi(bool $setting = true): void
    {
        $this->assertTrue($this->preferences->updateApiEnabled($setting));

        //always set by web servers, invalid tokens are counted by address
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $gapp = new SlimApp(plugins: $this->plugins, mode: SlimApp::MODE_API, zdb: $this->zdb);
        $gapp->configureApi(logger: null);
        $this->api = $gapp->getApp();
        $this->api_container = $gapp->getContainer();
        //answers of plugins are checked against what they describe
        OpenApiSpecification::setPlugins($this->api_container->get(PluginsSpecification::class));
    }

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        OpenApiSpecification::setPlugins(plugins: null);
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
        $this->assertDocumented(
            method: $method,
            path: $path,
            response: $response,
            partial: isset($query['fields'])
        );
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
     * @param bool              $partial  Only some fields have been asked for: required ones may miss, but the identifier
     */
    protected function assertDocumented(
        string $method,
        string $path,
        ResponseInterface $response,
        bool $partial = false
    ): void {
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
        $errors = OpenApiSpecification::validate($body, $schema);
        if ($partial) {
            $errors = array_values(array_filter(
                $errors,
                static fn(string $error): bool => preg_match('/^\$\.data(\[\d+\])?\.(?!id )\w+ is missing$/', $error) !== 1
            ));
        }
        $this->assertSame(
            [],
            $errors,
            sprintf('%d answer of %s %s does not match its description', $status, $method, $path)
        );
    }

    /**
     * Get the operations routes serve, as the description names them
     *
     * @param array<array{class: class-string, method: string, route: \Galette\Controllers\Attributes\Route}> $routes Routes
     * @param string                                                                                          $under  Path they are served under
     *
     * @return list<string> Such as "get /members/{id}"
     */
    protected function getRoutesOperations(array $routes, string $under = ''): array
    {
        $operations = [];
        foreach ($routes as $entry) {
            //path parameters are documented without their pattern
            $path = preg_replace('/\{(\w+):(?:[^{}]|\{[^}]*\})+\}/', '{$1}', $entry['route']->pattern);
            foreach ($entry['route']->getMethods() as $method) {
                $operations[] = strtolower($method) . ' ' . $under . $path;
            }
        }
        sort($operations);
        return $operations;
    }

    /**
     * Get the operations the description documents
     *
     * @param string $under Only those under this path
     *
     * @return list<string> Such as "get /members/{id}"
     */
    protected function getDocumentedOperations(string $under = ''): array
    {
        $operations = [];
        foreach (OpenApiSpecification::get()['paths'] as $path => $documented) {
            if (!str_starts_with((string)$path, $under)) {
                continue;
            }
            //a path also has what its operations share, such as parameters
            foreach (array_intersect(array_keys($documented), PluginsSpecification::METHODS) as $method) {
                $operations[] = $method . ' ' . $path;
            }
        }
        sort($operations);
        return $operations;
    }

    /**
     * Get the paths plugins endpoints are served under
     *
     * The application must have been built.
     *
     * @return array<string, string> Paths, by module identifier
     */
    protected function getPluginsPaths(): array
    {
        $paths = [];
        foreach (array_keys($this->plugins->getProviders(ApiProviderInterface::class)) as $module_id) {
            $paths[$module_id] = '/plugins/' . $this->plugins->getModule($module_id)['route'];
        }
        return $paths;
    }

    /**
     * Check every endpoint of a plugin is documented, and every operation it documents is an endpoint
     *
     * The application must have been built.
     *
     * @param string $module_id Module identifier
     */
    protected function assertPluginDocumented(string $module_id): void
    {
        $module = $this->plugins->getModule($module_id);
        $under = $this->getPluginsPaths()[$module_id] ?? null;
        $this->assertNotNull($under, $module_id . ' has no endpoint');
        $routes = (new RouteLoader())->collectPluginApi($module['root'], (string)$module['route']);
        $this->assertNotSame([], $routes);
        $this->assertSame(
            $this->getRoutesOperations($routes, $under),
            $this->getDocumentedOperations($under . '/')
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
