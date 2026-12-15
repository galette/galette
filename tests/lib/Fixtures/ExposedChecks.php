<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Fixtures;

use Galette\Helpers\ChecksHelper;

/**
 * Object exposing shared checks helpers.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ExposedChecks
{
    use ChecksHelper {
        getPostedValue as public;
        getPostedAmount as public;
        isPositiveNumber as public;
        mandatoryFieldError as public;
        getCheckResult as public;
    }

    /** @var array<string> */
    public array $errors = [];
}
