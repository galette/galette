<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\UriFactory;

/**
 * Go back to the page a request comes from
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
trait RefererUrlTrait
{
    /**
     * Page the request comes from; the home page when it is unknown, or not
     * one of this instance
     *
     * @param ServerRequestInterface $request PSR7 request
     */
    private function getRefererUrl(ServerRequestInterface $request): string
    {
        $referer = $request->getHeaderLine('Referer');
        if ($referer !== '') {
            try {
                $uri = (new UriFactory())->createUri($referer);
                if (
                    $uri->getHost() === $request->getUri()->getHost()
                    && $uri->getPort() === $request->getUri()->getPort()
                ) {
                    return (string)$uri;
                }
            } catch (\InvalidArgumentException) {
                // no log: a malformed referer just sends back home
            }
        }
        return $this->routeparser->urlFor('slash');
    }
}
