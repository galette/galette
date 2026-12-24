<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\IO;

use Slim\Psr7\Response;
use Slim\Psr7\Stream;

use function Safe\fopen;
use function Safe\preg_replace;

/**
 * Uploaded files, as they are sent back to the browser
 *
 * The type sent only depends on the extension: what is found in the contents
 * may differ from what the file is known to be.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class ServedFile
{
    public const string DEFAULT_TYPE = 'application/octet-stream';

    /** @var array<string,string> */
    private const array TYPES = [
        'csv'  => 'text/csv',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'gif'  => 'image/gif',
        'jpeg' => 'image/jpeg',
        'jpg'  => 'image/jpeg',
        'odp'  => 'application/vnd.oasis.opendocument.presentation',
        'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
        'odt'  => 'application/vnd.oasis.opendocument.text',
        'pdf'  => 'application/pdf',
        'png'  => 'image/png',
        'ppt'  => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'txt'  => 'text/plain',
        'webp' => 'image/webp',
        'xls'  => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'zip'  => 'application/zip',
    ];

    /**
     * Get the type to send for a file name
     *
     * @param string $filename File name
     */
    public static function getMimeType(string $filename): string
    {
        return self::TYPES[strtolower(pathinfo($filename, PATHINFO_EXTENSION))] ?? self::DEFAULT_TYPE;
    }

    /**
     * Send a file as a download
     *
     * @param Response $response Response
     * @param string   $path     Path to the file
     * @param string   $filename Name to give to the downloaded file
     */
    public static function download(Response $response, string $path, string $filename): Response
    {
        $name = addcslashes(preg_replace('/[\x00-\x1F\x7F]/', '', $filename), '"\\');

        return $response
            ->withHeader('Content-Description', 'File Transfer')
            ->withHeader('Content-Type', self::getMimeType($filename))
            //never let the browser guess another type than the one sent
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Disposition', 'attachment;filename="' . $name . '"')
            ->withHeader('Pragma', 'public')
            ->withHeader('Content-Transfer-Encoding', 'binary')
            ->withHeader('Expires', '0')
            ->withHeader('Cache-Control', 'must-revalidate')
            ->withBody(new Stream(fopen($path, 'r')));
    }
}
