<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

/**
 * Optional PHP extensions: features that need a missing one do not exist
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class PhpExtensions
{
    /** @var list<string> */
    private static array $missing = [];

    /**
     * Is an extension loaded?
     *
     * @param string $name Extension name
     */
    public static function isLoaded(string $name): bool
    {
        return !in_array(strtolower($name), self::$missing, strict: true) && extension_loaded($name);
    }

    /**
     * Act as if extensions were missing, for tests
     *
     * @param string ...$names Extension names; none to stop
     *
     * @internal
     */
    public static function pretendMissing(string ...$names): void
    {
        self::$missing = array_values(array_map(strtolower(...), $names));
    }
}
