<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteTestsUnprefixedApi\Api\Actions;

use Galette\Controllers\Attributes\Route;

/**
 * Declares an API route that is not named after its plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Unprefixed
{
    /**
     * Route handler
     */
    #[Route(name: 'api.members', pattern: '/members')]
    public function __invoke(): void
    {
    }
}
