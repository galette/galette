<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use DI\FactoryInterface;
use UnexpectedValueException;

/**
 * Builds new objects through the container
 *
 * Services the object needs are injected from its constructor signature;
 * only runtime values (an identifier, a database row...) are given.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ObjectFactory
{
    /**
     * Constructor
     *
     * @param FactoryInterface $factory Container factory
     */
    public function __construct(private FactoryInterface $factory)
    {
    }

    /**
     * Build a new instance of a class
     *
     * @template T of object
     *
     * @param class-string<T>     $class      Class to build
     * @param array<string,mixed> $parameters Constructor parameters that are not services, by name
     *
     * @return T
     */
    public function make(string $class, array $parameters = []): object
    {
        $object = $this->factory->make($class, $parameters);
        if (!$object instanceof $class) {
            throw new UnexpectedValueException(sprintf('Container did not build a %s instance', $class));
        }
        return $object;
    }
}
