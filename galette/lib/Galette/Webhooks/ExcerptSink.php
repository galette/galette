<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * Keeps only the start of an answer
 *
 * Only an excerpt of a webhook receiver answer is stored: the rest is dropped
 * as it is received, instead of being buffered whatever its size.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class ExcerptSink implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    /**
     * Constructor
     *
     * @param int $length Bytes kept
     */
    public function __construct(private readonly int $length)
    {
        $this->stream = Utils::streamFor('');
    }

    /**
     * Write data, dropping what goes beyond the excerpt
     *
     * @param string $string Data
     *
     * @return int Bytes received, kept or not: anything else would abort the transfer
     */
    public function write(string $string): int
    {
        $room = $this->length - (int)$this->stream->getSize();
        if ($room > 0) {
            $this->stream->write(substr($string, 0, $room));
        }
        return strlen($string);
    }
}
