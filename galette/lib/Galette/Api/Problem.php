<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api;

use Fig\Http\Message\StatusCodeInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Response;

use function Safe\json_encode;

/**
 * Problem details (RFC 9457) answered by the API on errors
 *
 * Title is the HTTP reason phrase, unless the problem has its own type; both are
 * stable and in English, so clients can rely on them. Detail explains this
 * occurrence.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Problem
{
    /** The status code says it all */
    public const string TYPE_BLANK = 'about:blank';
    /**
     * The API is disabled in the preferences
     *
     * Tells it from a missing right, for applications to keep their access. An
     * identifier, not a page: a published value, never to be changed.
     */
    public const string TYPE_DISABLED = 'tag:galette.eu,2026:api-disabled';

    /**
     * Constructor
     *
     * @param int     $status HTTP status code
     * @param string  $title  Short summary of the problem type
     * @param ?string $detail Explanation of this occurrence
     * @param string  $type   Problem type, one of self::TYPE_*
     */
    public function __construct(
        public int $status,
        public string $title,
        public ?string $detail = null,
        public string $type = self::TYPE_BLANK
    ) {
    }

    /**
     * Build a problem from a HTTP status code
     *
     * @param int     $status HTTP status code; anything that is not an error becomes 500
     * @param ?string $detail Explanation of this occurrence
     */
    public static function fromStatus(int $status, ?string $detail = null): self
    {
        if ($status < 400 || $status > 599) {
            $status = StatusCodeInterface::STATUS_INTERNAL_SERVER_ERROR;
        }
        $title = (new Response($status))->getReasonPhrase();
        return new self($status, $title !== '' ? $title : 'Error', $detail);
    }

    /**
     * Build the problem answered while the API is disabled in the preferences
     */
    public static function disabled(): self
    {
        return new self(
            status: StatusCodeInterface::STATUS_FORBIDDEN,
            title: 'API disabled',
            detail: 'The API is disabled on this instance.',
            type: self::TYPE_DISABLED
        );
    }

    /**
     * Get problem as JSON
     */
    public function toJson(): string
    {
        $problem = [
            'type' => $this->type,
            'title' => $this->title,
            'status' => $this->status
        ];
        if ($this->detail !== null && $this->detail !== '') {
            $problem['detail'] = $this->detail;
        }
        return json_encode($problem, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Write problem to a response
     *
     * @param ResponseInterface $response Response
     */
    public function toResponse(ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write($this->toJson());
        return $response
            ->withStatus($this->status)
            ->withHeader('Content-Type', ErrorRenderer::CONTENT_TYPE);
    }
}
