<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks;

use RuntimeException;

/**
 * A webhook URL targets an address that is not allowed
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UnsafeTargetException extends RuntimeException
{
}
