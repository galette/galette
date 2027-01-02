<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteTestsPublicApi\Api\Actions;

use Galette\Controllers\Attributes\Route;

/**
 * Declares an API route that does not need a token
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Open
{
    /**
     * Route handler
     */
    #[Route(name: 'api.publicapi.open', pattern: '/open', requiresAuth: false)]
    public function __invoke(): void
    {
    }
}
