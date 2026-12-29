<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\Core\LocalFiles;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Slim\Psr7\Stream;

use function Safe\fopen;

/**
 * Public files the administrator adds to the instance
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class LocalFilesController extends AbstractController
{
    /** Address with the version of the file: it changes along with the file */
    private const int VERSIONED_LIFETIME = 31536000;

    /** Any other address, such as those found in stylesheets */
    private const int LIFETIME = 3600;

    /**
     * Serve a local file
     *
     * @param string $path File path, relative to the local files directory
     */
    #[Route(
        name: 'localFile',
        pattern: '/local/{path:.*}',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function file(Request $request, Response $response, string $path): Response
    {
        $file = LocalFiles::getPath($path);
        if ($file === null) {
            throw new HttpNotFoundException($request);
        }

        $lifetime = isset($request->getQueryParams()['v']) ? self::VERSIONED_LIFETIME : self::LIFETIME;

        return $response
            ->withHeader('Content-Type', (string)LocalFiles::getMimeType($file))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            //replace headers PHP sends along with sessions, that prevent any cache.
            //Private: the session cookie may be sent too, proxies must not keep it.
            ->withHeader('Cache-Control', 'private, max-age=' . $lifetime)
            ->withHeader('Expires', gmdate('D, d M Y H:i:s', time() + $lifetime) . ' GMT')
            ->withHeader('Pragma', 'private')
            ->withBody(new Stream(fopen($file, 'r')));
    }
}
