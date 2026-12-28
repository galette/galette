<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests;

use Galette\Api\Actions\Specification;
use Galette\Api\PluginsSpecification;
use RuntimeException;
use stdClass;
use Symfony\Component\Yaml\Yaml;

use function Safe\preg_match;
use function Safe\preg_replace;

/**
 * OpenAPI description of the API, to check answers against it
 *
 * Plugins that have endpoints describe them too, see PluginsSpecification: answers
 * of the plugins an application has loaded are checked the same way.
 *
 * Only the part of JSON Schema the description uses is known: type, enum, properties,
 * required, additionalProperties, items, oneOf and local $ref. Anything else is refused,
 * so that a schema cannot silently check nothing.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class OpenApiSpecification
{
    /** Keywords that only document */
    private const array ANNOTATIONS = ['description', 'example', 'format', 'minimum', 'maximum', 'default'];
    private const array KEYWORDS = [
        '$ref', 'type', 'enum', 'properties', 'required', 'additionalProperties', 'items', 'oneOf'
    ];

    /** @var ?array<string, mixed> Description of the core */
    private static ?array $core = null;
    /** @var ?array<string, mixed> Description with what plugins add, once an application is built */
    private static ?array $specification = null;

    /**
     * Get the description
     *
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        return self::$specification ?? self::getCore();
    }

    /**
     * Get the description of the core
     *
     * @return array<string, mixed>
     */
    private static function getCore(): array
    {
        return self::$core ??= Yaml::parseFile(Specification::FILE);
    }

    /**
     * Add what plugins of an application describe, or go back to the core description
     *
     * @param ?PluginsSpecification $plugins What plugins describe, if any
     */
    public static function setPlugins(?PluginsSpecification $plugins): void
    {
        self::$specification = $plugins?->addTo(self::getCore());
    }

    /**
     * Resolve a local reference
     *
     * @param string $ref Reference, such as #/components/schemas/Member
     *
     * @return array<string, mixed>
     */
    public static function resolve(string $ref): array
    {
        if (!str_starts_with($ref, '#/')) {
            throw new RuntimeException(sprintf('Only local references are supported, not %s', $ref));
        }
        $node = self::get();
        foreach (explode('/', substr($ref, 2)) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                throw new RuntimeException(sprintf('Unresolved reference %s', $ref));
            }
            $node = $node[$part];
        }
        if (!is_array($node)) {
            throw new RuntimeException(sprintf('Reference %s is not an object', $ref));
        }
        return $node;
    }

    /**
     * Find the documented operation of a request
     *
     * @param string $method HTTP method
     * @param string $path   Requested path, under the API version one
     *
     * @return ?array<string, mixed>
     */
    public static function findOperation(string $method, string $path): ?array
    {
        foreach (self::get()['paths'] as $template => $operations) {
            $pattern = '#^' . preg_replace('/\\\{[^}]+\\\}/', '[^/]+', preg_quote((string)$template, '#')) . '$#';
            if (preg_match($pattern, $path) === 1) {
                return $operations[strtolower($method)] ?? null;
            }
        }
        return null;
    }

    /**
     * Get the documented schema of an answer
     *
     * @param array<string, mixed> $operation    Operation
     * @param int                  $status       HTTP status code
     * @param string               $content_type Content type
     *
     * @return ?array<string, mixed> Null when the answer is not documented
     */
    public static function getResponseSchema(array $operation, int $status, string $content_type): ?array
    {
        $response = $operation['responses'][$status] ?? null;
        if ($response === null) {
            return null;
        }
        if (isset($response['$ref'])) {
            $response = self::resolve($response['$ref']);
        }
        return $response['content'][$content_type]['schema'] ?? null;
    }

    /**
     * Validate a value against a schema
     *
     * @param mixed                $value  Decoded JSON value, objects as stdClass
     * @param array<string, mixed> $schema Schema
     * @param string               $path   Location of the value, for messages
     *
     * @return list<string> Errors
     */
    public static function validate(mixed $value, array $schema, string $path = '$'): array
    {
        $unknown = array_diff(array_keys($schema), self::KEYWORDS, self::ANNOTATIONS);
        if ($unknown !== []) {
            throw new RuntimeException(sprintf('Unsupported keywords at %s: %s', $path, implode(', ', $unknown)));
        }

        if (isset($schema['$ref'])) {
            return self::validate($value, self::resolve($schema['$ref']), $path);
        }
        if (isset($schema['oneOf'])) {
            return self::validateOneOf($value, $schema['oneOf'], $path);
        }

        $types = array_values((array)($schema['type'] ?? []));
        if ($types !== [] && !self::hasType($value, $types)) {
            return [sprintf('%s is %s, not %s', $path, get_debug_type($value), implode('|', $types))];
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], strict: true)) {
            return [sprintf('%s is not one of %s', $path, implode(', ', $schema['enum']))];
        }
        if (is_array($value) && isset($schema['items'])) {
            return self::validateItems(array_values($value), $schema['items'], $path);
        }
        if ($value instanceof stdClass) {
            return self::validateObject(get_object_vars($value), $schema, $path);
        }
        return [];
    }

    /**
     * Validate a value against exactly one of several schemas
     *
     * @param mixed                      $value      Decoded JSON value
     * @param list<array<string, mixed>> $candidates Schemas
     * @param string                     $path       Location of the value, for messages
     *
     * @return list<string> Errors
     */
    private static function validateOneOf(mixed $value, array $candidates, string $path): array
    {
        $matching = count(array_filter(
            $candidates,
            fn(array $candidate): bool => self::validate($value, $candidate, $path) === []
        ));
        return $matching === 1 ? [] : [sprintf('%s matches %d schemas of oneOf', $path, $matching)];
    }

    /**
     * Validate items of an array
     *
     * @param list<mixed>          $value  Decoded JSON array
     * @param array<string, mixed> $schema Items schema
     * @param string               $path   Location of the value, for messages
     *
     * @return list<string> Errors
     */
    private static function validateItems(array $value, array $schema, string $path): array
    {
        $errors = [];
        foreach ($value as $index => $item) {
            $errors = [...$errors, ...self::validate($item, $schema, $path . '[' . $index . ']')];
        }
        return $errors;
    }

    /**
     * Validate properties of an object
     *
     * @param array<mixed>         $value  Properties of a decoded JSON object
     * @param array<string, mixed> $schema Schema
     * @param string               $path   Location of the value, for messages
     *
     * @return list<string> Errors
     */
    private static function validateObject(array $value, array $schema, string $path): array
    {
        $errors = [];
        foreach (array_diff($schema['required'] ?? [], array_keys($value)) as $property) {
            $errors[] = sprintf('%s.%s is missing', $path, $property);
        }
        $properties = $schema['properties'] ?? [];
        foreach ($value as $property => $item) {
            if (isset($properties[$property])) {
                $errors = [...$errors, ...self::validate($item, $properties[$property], $path . '.' . $property)];
            } elseif (($schema['additionalProperties'] ?? true) === false) {
                $errors[] = sprintf('%s.%s is not documented', $path, $property);
            }
        }
        return $errors;
    }

    /**
     * Does a value have one of the types?
     *
     * @param mixed        $value Decoded JSON value
     * @param list<string> $types JSON Schema types
     */
    private static function hasType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'null' => $value === null,
                'boolean' => is_bool($value),
                'integer' => is_int($value),
                'number' => is_int($value) || is_float($value),
                'string' => is_string($value),
                'array' => is_array($value),
                'object' => $value instanceof stdClass,
                default => throw new RuntimeException(sprintf('Unknown type %s', $type)),
            };
            if ($matches) {
                return true;
            }
        }
        return false;
    }
}
