<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api;

use Galette\Core\Routing\RouteLoader;
use Galette\Tests\GaletteApiTestCase;
use Galette\Tests\OpenApiSpecification;

use function Safe\json_decode;
use function Safe\preg_replace;

/**
 * OpenAPI description tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Specification extends GaletteApiTestCase
{
    protected int $seed = 20261217180000;

    /**
     * Description is served without any token, with the instance URL
     */
    public function testServed(): void
    {
        $this->buildApi();

        $response = $this->apiRequest('/openapi.json');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $specification = $this->decode($response);
        $this->assertSame('3.1.0', $specification['openapi']);
        $this->assertSame([['url' => '/api/v1']], $specification['servers']);
        $this->assertSame([['url' => '/']], $specification['paths']['/oauth/token']['post']['servers']);
        //YAML keys are kept as JSON object keys
        $this->assertArrayHasKey('200', $specification['paths']['/me']['get']['responses']);
        $this->assertSame([], $specification['paths']['/openapi.json']['get']['security']);
    }

    /**
     * Description is not served while the API is disabled
     */
    public function testDisabled(): void
    {
        $this->buildApi(enabled: false);
        $this->assertProblem($this->apiRequest('/openapi.json'), 404);
    }

    /**
     * Every route is documented, and every documented operation is a route
     *
     * The explorer is a page for people, out of the description.
     */
    public function testRoutesDocumented(): void
    {
        $routes = [];
        $loader = new RouteLoader();
        $entries = [
            ...$loader->collect(GALETTE_ROOT . 'lib/Galette/Api/Actions', 'Galette\\Api\\Actions'),
            ...$loader->collect(GALETTE_ROOT . 'lib/Galette/OAuth/Actions', 'Galette\\OAuth\\Actions')
        ];
        foreach ($entries as $entry) {
            if ($entry['route']->name === 'api.explorer') {
                continue;
            }
            //path parameters are documented without their pattern
            $path = preg_replace('/\{(\w+):(?:[^{}]|\{[^}]*\})+\}/', '{$1}', $entry['route']->pattern);
            foreach ($entry['route']->getMethods() as $method) {
                $routes[] = strtolower($method) . ' ' . $path;
            }
        }

        $documented = [];
        foreach (OpenApiSpecification::get()['paths'] as $path => $operations) {
            foreach (array_keys($operations) as $method) {
                $documented[] = $method . ' ' . $path;
            }
        }

        sort($routes);
        sort($documented);
        $this->assertSame($routes, $documented);
    }

    /**
     * Operations are complete, references are all resolved and schemas all supported
     */
    public function testOperations(): void
    {
        $operation_ids = [];
        foreach (OpenApiSpecification::get()['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $operation_ids[] = $operation['operationId'];
                $this->assertOperation($method . ' ' . $path, $operation);
            }
        }
        $this->assertSame(array_unique($operation_ids), $operation_ids);

        foreach (OpenApiSpecification::get()['components']['schemas'] as $schema) {
            $this->assertSchema($schema);
        }
    }

    /**
     * Check an operation documents its answers and parameters
     *
     * @param string               $where     Method and path, for messages
     * @param array<string, mixed> $operation Operation
     */
    private function assertOperation(string $where, array $operation): void
    {
        $this->assertNotEmpty($operation['summary'] ?? null, $where);

        $statuses = array_keys($operation['responses']);
        //the API answers 404 everywhere without its flag, and 403 while it is disabled
        $always = ['post /oauth/revoke', 'get /oauth/keys', 'get /.well-known/openid-configuration'];
        $expected = in_array($where, $always, strict: true) ? [200, 404] : [200, 403, 404];
        if (($operation['security'] ?? null) !== []) {
            $expected = [...$expected, 401, 429];
        }
        $this->assertSame([], array_diff($expected, $statuses), $where);

        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (isset($parameter['$ref'])) {
                $parameter = OpenApiSpecification::resolve($parameter['$ref']);
            }
            $this->assertSchema($parameter['schema']);
        }

        foreach ($operation['responses'] as $status => $response) {
            if (isset($response['$ref'])) {
                $response = OpenApiSpecification::resolve($response['$ref']);
            }
            $this->assertNotEmpty($response['description'] ?? null, $where . ' ' . $status);
            //OAuth libraries expect the errors of RFC 6749
            $oauth = in_array($status, [400, 401, 403], strict: true)
                && in_array($where, ['post /oauth/token', 'post /oauth/revoke'], strict: true);
            $this->assertSame(
                [$status === 200 || $oauth ? 'application/json' : 'application/problem+json'],
                array_keys($response['content']),
                $where . ' ' . $status
            );
            foreach ($response['content'] as $content) {
                $this->assertSchema($content['schema']);
            }
        }
    }

    /**
     * An empty object is not an empty list
     */
    public function testEmptyObjectsAndLists(): void
    {
        foreach (['array' => '[]', 'object' => '{}'] as $type => $json) {
            foreach (['array', 'object'] as $expected) {
                $this->assertSame(
                    $type === $expected,
                    OpenApiSpecification::validate(json_decode($json), ['type' => $expected]) === [],
                    $json . ' as ' . $expected
                );
            }
        }
    }

    /**
     * Check a schema only uses what answers are checked with, and resolves
     *
     * @param array<string, mixed> $schema Schema
     */
    private function assertSchema(array $schema): void
    {
        //throws on an unsupported keyword or an unresolved reference
        OpenApiSpecification::validate(value: null, schema: $schema);
        if (isset($schema['$ref'])) {
            OpenApiSpecification::resolve($schema['$ref']);
        }
        foreach ([...array_values($schema['properties'] ?? []), ...($schema['oneOf'] ?? [])] as $child) {
            $this->assertSchema($child);
        }
        if (isset($schema['items'])) {
            $this->assertSchema($schema['items']);
        }
    }
}
