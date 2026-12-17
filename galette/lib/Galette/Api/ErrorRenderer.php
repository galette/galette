<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api;

use Slim\Exception\HttpException;
use Slim\Interfaces\ErrorRendererInterface;
use Throwable;

/**
 * Render API errors as problem details (RFC 9457)
 *
 * Messages of unexpected exceptions may tell about the server: they are only
 * sent when details are displayed, in debug mode.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ErrorRenderer implements ErrorRendererInterface
{
    public const string CONTENT_TYPE = 'application/problem+json';

    /**
     * Render an exception
     *
     * @param Throwable $exception           Exception
     * @param bool      $displayErrorDetails Whether to display details
     */
    public function __invoke(Throwable $exception, bool $displayErrorDetails): string
    {
        if ($exception instanceof HttpException) {
            $problem = Problem::fromStatus($exception->getCode(), $exception->getDescription());
        } else {
            $problem = Problem::fromStatus(500, $displayErrorDetails ? $exception->getMessage() : null);
        }

        return $problem->toJson();
    }
}
