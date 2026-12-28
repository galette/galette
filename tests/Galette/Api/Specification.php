<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api;

use Galette\Api\PluginsSpecification;
use Galette\Core\Routing\RouteLoader;
use Galette\Tests\GaletteApiTestCase;
use Galette\Tests\OpenApiSpecification;

use function Safe\json_decode;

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

        //plugins endpoints are described under their group, with schemas named after them
        $operation = $specification['paths']['/plugins/plugin1/things']['get'];
        $this->assertSame('plugin1.listThings', $operation['operationId']);
        $this->assertSame(
            ['$ref' => '#/components/schemas/plugin1.Thing'],
            $operation['responses']['200']['content']['application/json']['schema']['properties']['data']['items']
        );
        $this->assertSame(['$ref' => '#/components/responses/Unauthorized'], $operation['responses']['401']);
        $this->assertArrayHasKey('plugin1.Thing', $specification['components']['schemas']);
        $this->assertContains('things', array_column($specification['tags'], 'name'));
    }

    /**
     * Fragments of plugins are merged without clashing with the core description, nor with each other
     */
    public function testPluginFragment(): void
    {
        $core = [
            'tags' => [['name' => 'members', 'description' => 'Members']],
            'paths' => ['/members' => ['get' => ['operationId' => 'listMembers']]],
            'components' => ['schemas' => ['Member' => ['type' => 'object'], 'Label' => ['type' => 'object']]]
        ];
        $fragment = [
            'openapi' => '3.1.0',
            'tags' => [['name' => 'members', 'description' => 'Other'], ['name' => 'items', 'description' => 'Items']],
            'paths' => [
                '/members/{id}' => [
                    'parameters' => [['$ref' => '#/components/parameters/id']],
                    'get' => [
                        'operationId' => 'getMember',
                        'security' => [],
                        'responses' => [
                            200 => ['content' => ['application/json' => ['schema' => [
                                'oneOf' => [
                                    ['$ref' => '#/components/schemas/Member'],
                                    ['$ref' => '#/components/schemas/Label']
                                ]
                            ]]]]
                        ]
                    ]
                ]
            ],
            'components' => [
                'schemas' => [
                    'Member' => ['type' => 'object', 'properties' => ['item' => ['$ref' => '#/components/schemas/Item']]],
                    'Item' => ['type' => 'object', 'properties' => ['status' => ['$ref' => '#/components/schemas/Label']]]
                ],
                'responses' => ['Ignored' => ['description' => 'Only schemas are read']]
            ]
        ];

        $merged = PluginsSpecification::merge($core, 'myplugin', $fragment);
        $this->assertSame($core['paths']['/members'], $merged['paths']['/members']);
        $this->assertSame(['/members', '/plugins/myplugin/members/{id}'], array_keys($merged['paths']));
        $this->assertSame(['members', 'items'], array_column($merged['tags'], 'name'));
        $this->assertSame('Members', $merged['tags'][0]['description']);
        $this->assertArrayNotHasKey('openapi', $merged);
        $this->assertSame(['schemas'], array_keys($merged['components']));
        $this->assertSame(['Member', 'Label', 'myplugin.Member', 'myplugin.Item'], array_keys($merged['components']['schemas']));
        $this->assertSame($core['components']['schemas']['Member'], $merged['components']['schemas']['Member']);

        $path = $merged['paths']['/plugins/myplugin/members/{id}'];
        $this->assertSame([['$ref' => '#/components/parameters/id']], $path['parameters']);
        $this->assertSame('myplugin.getMember', $path['get']['operationId']);
        //plugins endpoints all need a token
        $this->assertArrayNotHasKey('security', $path['get']);
        //references to schemas the plugin defines follow them, others stay the core ones
        $this->assertSame(
            [['$ref' => '#/components/schemas/myplugin.Member'], ['$ref' => '#/components/schemas/Label']],
            $path['get']['responses'][200]['content']['application/json']['schema']['oneOf']
        );
        $this->assertSame(
            ['$ref' => '#/components/schemas/myplugin.Item'],
            $merged['components']['schemas']['myplugin.Member']['properties']['item']
        );
        $this->assertSame(
            ['$ref' => '#/components/schemas/Label'],
            $merged['components']['schemas']['myplugin.Item']['properties']['status']
        );
    }

    /**
     * References to a part of a schema, and the ones of discriminators, follow renamed schemas
     */
    public function testPluginReferences(): void
    {
        $fragment = [
            'components' => ['schemas' => [
                'Cat' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
                'Pet' => [
                    'oneOf' => [['$ref' => '#/components/schemas/Cat'], ['$ref' => '#/components/schemas/Label']],
                    'discriminator' => [
                        'propertyName' => 'kind',
                        'mapping' => [
                            'cat' => '#/components/schemas/Cat',
                            'kitten' => 'Cat',
                            'label' => '#/components/schemas/Label',
                            'other' => 'Label'
                        ]
                    ]
                ],
                'Ids' => ['type' => 'object', 'properties' => [
                    'cat' => ['$ref' => '#/components/schemas/Cat/properties/id'],
                    'category' => ['$ref' => '#/components/schemas/Category'],
                    'label' => ['$ref' => '#/components/schemas/Label/properties/id']
                ]]
            ]]
        ];

        $schemas = PluginsSpecification::merge([], 'myplugin', $fragment)['components']['schemas'];
        $this->assertSame(
            [
                'propertyName' => 'kind',
                'mapping' => [
                    'cat' => '#/components/schemas/myplugin.Cat',
                    'kitten' => 'myplugin.Cat',
                    'label' => '#/components/schemas/Label',
                    'other' => 'Label'
                ]
            ],
            $schemas['myplugin.Pet']['discriminator']
        );
        $this->assertSame(
            [
                'cat' => ['$ref' => '#/components/schemas/myplugin.Cat/properties/id'],
                //not the schema whose name starts the same
                'category' => ['$ref' => '#/components/schemas/Category'],
                'label' => ['$ref' => '#/components/schemas/Label/properties/id']
            ],
            $schemas['myplugin.Ids']['properties']
        );
    }

    /**
     * A fragment that cannot be read is left out
     */
    public function testInvalidPluginFragment(): void
    {
        $core = ['paths' => ['/members' => []]];
        foreach (['unparsable.yaml', 'scalar.yaml', 'paths.yaml'] as $file) {
            $plugins = new class ($this->plugins, GALETTE_TESTS_PATH . '/fixtures/openapi/' . $file) extends PluginsSpecification {
                /**
                 * Constructor
                 *
                 * @param \Galette\Core\Plugins $plugins Plugins
                 * @param string                $file    Fragment
                 */
                public function __construct(\Galette\Core\Plugins $plugins, private readonly string $file)
                {
                    parent::__construct($plugins);
                }

                /**
                 * Get the fragments of the plugins that have endpoints
                 *
                 * @return array<string, string>
                 */
                public function getFiles(): array
                {
                    return ['broken' => $this->file];
                }
            };
            $this->assertFileExists(GALETTE_TESTS_PATH . '/fixtures/openapi/' . $file);
            $this->assertSame($core, $plugins->addTo($core), $file);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'OpenAPI description of plugin "broken" is ignored');
        }
    }

    /**
     * Description is not served while the API is disabled
     */
    public function testDisabled(): void
    {
        $this->buildApi(setting: false);
        $this->assertProblem($this->apiRequest('/openapi.json'), 403);
    }

    /**
     * Every route is documented, and every documented operation is a route
     *
     * The explorer is a page for people, out of the description.
     */
    public function testRoutesDocumented(): void
    {
        $this->buildApi();

        $loader = new RouteLoader();
        $entries = array_filter(
            [
                ...$loader->collect(GALETTE_ROOT . 'lib/Galette/Api/Actions', 'Galette\\Api\\Actions'),
                ...$loader->collect(GALETTE_ROOT . 'lib/Galette/OAuth/Actions', 'Galette\\OAuth\\Actions')
            ],
            static fn(array $entry): bool => $entry['route']->name !== 'api.explorer'
        );
        $routes = $this->getRoutesOperations($entries);

        //plugins describe their own endpoints
        $plugins = $this->getPluginsPaths();
        $this->assertSame(['plugin-test1' => '/plugins/plugin1'], $plugins);
        foreach ($plugins as $module_id => $under) {
            $module = $this->plugins->getModule($module_id);
            $routes = [
                ...$routes,
                ...$this->getRoutesOperations($loader->collectPluginApi($module['root'], (string)$module['route']), $under)
            ];
            $this->assertPluginDocumented($module_id);
        }

        sort($routes);
        $this->assertSame($routes, $this->getDocumentedOperations());
    }

    /**
     * Operations are complete, references are all resolved and schemas all supported
     */
    public function testOperations(): void
    {
        $this->buildApi();
        $paths = OpenApiSpecification::get()['paths'];
        $this->assertIsArray($paths);
        $this->assertArrayHasKey('/plugins/plugin1/things', $paths);

        $operation_ids = [];
        foreach ($paths as $path => $item) {
            //a path also has what its operations share, such as parameters
            $operations = array_intersect_key($item, array_flip(PluginsSpecification::METHODS));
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
        //the API answers 403 everywhere while it is disabled
        $expected = $where === 'post /oauth/revoke' ? [200, 404] : [200, 403, 404];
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
