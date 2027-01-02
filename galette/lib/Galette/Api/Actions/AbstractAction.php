<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions;

use Galette\Api\Middleware\TokenAuthentication;
use Galette\Api\Problem;
use Galette\Core\Pagination;
use Galette\Entity\ApiToken;
use Galette\Enums\SQLOrder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;

use function Safe\json_encode;

/**
 * Base API action
 *
 * One class per endpoint, its route declared on __invoke().
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
abstract class AbstractAction
{
    public const string CONTENT_TYPE = 'application/json';
    public const int DEFAULT_PER_PAGE = 20;
    public const int MAX_PER_PAGE = 100;

    /** Highest identifier databases accept */
    protected const int MAX_ID = 2147483647;
    /** Identifiers in paths: a longer one does not exist, and databases would not accept it */
    protected const string ID_PATTERN = '\d{1,9}';

    /**
     * Write data as JSON to the response
     *
     * Labels found under the data key are sent translated as well.
     *
     * @param Response $response Response
     * @param mixed    $data     Data to send
     * @param int      $status   HTTP status code
     */
    protected function json(Response $response, mixed $data, int $status = 200): Response
    {
        if (is_array($data) && is_array($data['data'] ?? null)) {
            $data['data'] = $this->translateLabels($data['data']);
        }
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $response
            ->withStatus($status)
            ->withHeader('Content-Type', self::CONTENT_TYPE);
    }

    /**
     * Add translated labels, in the language of the token owner, next to original ones
     *
     * Done here rather than in normalizers: they are shared with webhooks, whose
     * payloads must not depend on a language.
     *
     * @param array<mixed> $data Normalized data
     *
     * @return array<mixed>
     */
    private function translateLabels(array $data): array
    {
        if (array_keys($data) === ['id', 'label']) {
            $data['translated_label'] = _T((string)$data['label'], nt: false);
            return $data;
        }
        return array_map(
            fn(mixed $value): mixed => is_array($value) ? $this->translateLabels($value) : $value,
            $data
        );
    }

    /**
     * Write a problem to the response
     *
     * @param Response $response Response
     * @param int      $status   HTTP status code
     * @param ?string  $detail   Explanation
     */
    protected function problem(Response $response, int $status, ?string $detail = null): Response
    {
        return Problem::fromStatus($status, $detail)->toResponse($response);
    }

    /**
     * Get the token the request has been authenticated with
     *
     * @param Request $request Request
     */
    protected function getToken(Request $request): ApiToken
    {
        $token = $request->getAttribute(TokenAuthentication::ATTRIBUTE);
        if (!$token instanceof ApiToken) {
            throw new RuntimeException('Request has not been authenticated.');
        }
        return $token;
    }

    /**
     * Read page and per_page query parameters
     *
     * @param Request $request Request
     *
     * @return ?array{int<1, max>, int<1, max>} Page and number of entries per page, null when invalid
     */
    protected function getPagination(Request $request): ?array
    {
        $params = $request->getQueryParams();
        $page = filter_var($params['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $per_page = filter_var(
            $params['per_page'] ?? self::DEFAULT_PER_PAGE,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_PER_PAGE]]
        );
        if ($page === false || $per_page === false) {
            return null;
        }
        return [$page, $per_page];
    }

    /**
     * Answer invalid pagination parameters
     *
     * @param Response $response Response
     */
    protected function invalidPagination(Response $response): Response
    {
        return $this->problem(
            $response,
            400,
            sprintf('page must be a positive integer, per_page an integer from 1 to %d.', self::MAX_PER_PAGE)
        );
    }

    /**
     * Apply page and number of entries per page to filters
     *
     * @param Pagination $filters  Filters
     * @param int        $page     Page
     * @param int        $per_page Entries per page
     */
    protected function paginate(Pagination $filters, int $page, int $per_page): void
    {
        $filters->current_page = $page;
        $filters->show = $per_page;
    }

    /**
     * Write a page of a list
     *
     * @param Response                   $response Response
     * @param Pagination                 $filters  Filters the list has been read with
     * @param list<array<string, mixed>> $data     Entries
     * @param int                        $total    Number of entries of the whole list
     * @param int                        $page     Requested page
     * @param int                        $per_page Entries per page
     */
    protected function listPage(
        Response $response,
        Pagination $filters,
        array $data,
        int $total,
        int $page,
        int $per_page
    ): Response {
        return $this->json(
            $response,
            [
                //lists bring a page past the last one back to the last one
                'data' => $filters->current_page === $page ? $data : [],
                'meta' => [
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $per_page
                ]
            ]
        );
    }

    /**
     * Get the fields asked for
     *
     * @param Request       $request Request
     * @param array<string> $known   Names of the fields of the object
     *
     * @return array<string>|false|null Null when all fields are wanted, false on an invalid value
     */
    protected function getFields(Request $request, array $known): array|false|null
    {
        $fields = $request->getQueryParams()['fields'] ?? null;
        if ($fields === null) {
            return null;
        }
        if (!is_string($fields)) {
            return false;
        }
        $names = array_map(trim(...), explode(',', $fields));
        if (array_diff($names, $known) !== []) {
            return false;
        }
        //one has to know which object it is
        return array_values(array_unique(['id', ...$names]));
    }

    /**
     * Refuse the fields asked for
     *
     * @param Response      $response Response
     * @param array<string> $known    Names of the fields of the object
     */
    protected function invalidFields(Response $response, array $known): Response
    {
        return $this->problem(
            $response,
            400,
            sprintf('fields must be a comma separated list of: %s.', implode(', ', $known))
        );
    }

    /**
     * Keep the fields asked for
     *
     * Fields the token owner is not allowed to see are not in data: asking for them changes nothing.
     *
     * @param array<string, mixed> $data   Normalized object
     * @param ?array<string>       $fields Fields asked for, null for all of them
     *
     * @return array<string, mixed>
     */
    protected function only(array $data, ?array $fields): array
    {
        return $fields === null ? $data : array_intersect_key($data, array_flip($fields));
    }

    /**
     * Sort a list as asked for
     *
     * @param Request                   $request Request
     * @param Pagination                $filters List filters
     * @param array<string, int|string> $sorts   What the list can be sorted on, with the value filters know
     *
     * @return bool False on an invalid value
     */
    protected function sort(Request $request, Pagination $filters, array $sorts): bool
    {
        $sort = $request->getQueryParams()['sort'] ?? null;
        if ($sort === null) {
            return true;
        }
        if (!is_string($sort)) {
            return false;
        }
        $descending = str_starts_with($sort, '-');
        $name = $descending ? substr($sort, 1) : $sort;
        if (!isset($sorts[$name])) {
            return false;
        }
        $filters->orderby = $sorts[$name];
        //set last: changing the order resets the direction, and asking again for the current one inverts it
        $filters->setDirection($descending ? SQLOrder::DESC : SQLOrder::ASC);
        return true;
    }

    /**
     * Refuse the sort asked for
     *
     * @param Response                  $response Response
     * @param array<string, int|string> $sorts    What the list can be sorted on
     */
    protected function invalidSort(Response $response, array $sorts): Response
    {
        $values = [];
        foreach (array_keys($sorts) as $name) {
            //descending order
            array_push($values, $name, '-' . $name);
        }
        return $this->problem($response, 400, sprintf('sort must be one of: %s.', implode(', ', $values)));
    }

    /**
     * Read the member query parameter of a list
     *
     * @param Request $request Request
     *
     * @return int|false|null Member identifier, null when none is asked, false when invalid
     */
    protected function getMemberFilter(Request $request): int|false|null
    {
        $member = $request->getQueryParams()['member'] ?? null;
        if ($member === null) {
            return null;
        }
        return filter_var(
            $member,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_ID]]
        );
    }
}
