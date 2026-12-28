<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api;

use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ApiProviderInterface;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * What plugins add to the OpenAPI description of the API
 *
 * A plugin that has endpoints describes them in a fragment, the
 * Api/openapi.yaml file of its namespace directory: tags, paths relative to
 * its own group, and schemas. Nothing else is read from it.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PluginsSpecification
{
    /** Fragment, in the namespace directory of a plugin */
    public const string FILE = 'Api/openapi.yaml';

    private const string SCHEMAS = '#/components/schemas/';
    public const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /**
     * Constructor
     *
     * @param Plugins $plugins Plugins
     */
    public function __construct(private readonly Plugins $plugins)
    {
    }

    /**
     * Get the fragments of the plugins that have endpoints
     *
     * @return array<string, string> Files, by plugin route
     */
    public function getFiles(): array
    {
        $files = [];
        foreach (array_keys($this->plugins->getProviders(ApiProviderInterface::class)) as $module_id) {
            $module = $this->plugins->getModule($module_id);
            if ($module['route'] === null) {
                continue;
            }
            $file = sprintf(
                '%1$s/lib/%2$s/%3$s',
                $module['root'],
                $this->plugins->getNamespace($module_id),
                self::FILE
            );
            if (is_file($file)) {
                $files[$module['route']] = $file;
            }
        }
        return $files;
    }

    /**
     * Add what plugins describe to the description
     *
     * A fragment that cannot be read is left out, and logged: the description
     * of the instance does not depend on a plugin.
     *
     * @param array<string, mixed> $specification OpenAPI description
     *
     * @return array<string, mixed>
     */
    public function addTo(array $specification): array
    {
        foreach ($this->getFiles() as $route => $file) {
            try {
                $fragment = Yaml::parseFile($file);
                if (!is_array($fragment)) {
                    throw new RuntimeException('it is not a mapping');
                }
                $specification = self::merge($specification, $route, $fragment);
            } catch (Throwable $e) {
                Logs::exception(
                    $e,
                    sprintf('OpenAPI description of plugin "%1$s" is ignored', $route),
                    Analog::WARNING
                );
            }
        }
        return $specification;
    }

    /**
     * Merge the fragment of a plugin into the description
     *
     * Paths go under the group of the plugin. Schemas and operations
     * identifiers are named after the plugin, not to clash with others;
     * references to a schema the fragment does not define are left as they
     * are, for the core one (problems, pagination, common answers).
     *
     * @param array<string, mixed> $specification OpenAPI description
     * @param string               $route         Plugin route
     * @param array<mixed>         $fragment      Fragment of the plugin
     *
     * @return array<string, mixed>
     */
    public static function merge(array $specification, string $route, array $fragment): array
    {
        $schemas = $fragment['components']['schemas'] ?? [];
        $renamed = [];
        foreach (array_keys($schemas) as $name) {
            $renamed[$name] = $route . '.' . $name;
        }

        $tags = array_column($specification['tags'] ?? [], 'name');
        foreach ($fragment['tags'] ?? [] as $tag) {
            if (!in_array($tag['name'], $tags, strict: true)) {
                $specification['tags'][] = $tag;
                $tags[] = $tag['name'];
            }
        }

        foreach ($fragment['paths'] ?? [] as $path => $item) {
            foreach (self::METHODS as $method) {
                if (!isset($item[$method])) {
                    continue;
                }
                //plugins endpoints all need a token
                unset($item[$method]['security']);
                if (isset($item[$method]['operationId'])) {
                    $item[$method]['operationId'] = $route . '.' . $item[$method]['operationId'];
                }
            }
            $specification['paths']['/plugins/' . $route . $path] = self::renameReferences($item, $renamed);
        }

        foreach ($schemas as $name => $schema) {
            $specification['components']['schemas'][$route . '.' . $name] = self::renameReferences($schema, $renamed);
        }

        return $specification;
    }

    /**
     * Rename references to the schemas of a plugin, discriminators ones included
     *
     * @param array<mixed>              $node    Part of the fragment
     * @param array<int|string, string> $renamed New names of schemas, by former ones
     *
     * @return array<mixed>
     */
    private static function renameReferences(array $node, array $renamed): array
    {
        foreach ($node as $key => $value) {
            if (is_array($value)) {
                $node[$key] = self::renameReferences($value, $renamed);
                if ($key === 'discriminator' && is_array($value['mapping'] ?? null)) {
                    //a mapping gives either a reference, or the name of a schema
                    $node[$key]['mapping'] = array_map(
                        static fn(string $target): string => $renamed[$target] ?? self::renameReference($target, $renamed),
                        $value['mapping']
                    );
                }
            } elseif ($key === '$ref' && is_string($value)) {
                $node[$key] = self::renameReference($value, $renamed);
            }
        }
        return $node;
    }

    /**
     * Rename a reference to a schema of a plugin, or to a part of it
     *
     * @param string                    $reference Reference, such as #/components/schemas/Thing/properties/id
     * @param array<int|string, string> $renamed   New names of schemas, by former ones
     */
    private static function renameReference(string $reference, array $renamed): string
    {
        if (!str_starts_with($reference, self::SCHEMAS)) {
            return $reference;
        }
        $parts = explode('/', substr($reference, strlen(self::SCHEMAS)), 2);
        $parts[0] = $renamed[$parts[0]] ?? $parts[0];
        return self::SCHEMAS . implode('/', $parts);
    }
}
