<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Member;

use Galette\Access\AccessControl;
use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Filters\MembersList;
use Galette\Repository\Members;
use Galette\Webhooks\Payload\MemberNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Members list
 *
 * Same members as the web list: everyone for staff, the members of their
 * groups for groups managers.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListMembers extends AbstractAction
{
    public const int DEFAULT_PER_PAGE = 20;
    public const int MAX_PER_PAGE = 100;

    /**
     * Constructor
     *
     * @param Login            $login         Login of the token owner
     * @param Preferences      $preferences   Preferences
     * @param AccessControl    $accessControl Access control
     * @param ObjectFactory    $factory       Objects factory
     * @param MemberNormalizer $normalizer    Members normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        private readonly MemberNormalizer $normalizer
    ) {
    }

    /**
     * List members
     *
     * Query parameters: page, per_page (up to 100), q (search on name,
     * surname and nickname).
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.members', pattern: '/members', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        if (!$this->accessControl->can('member:read')) {
            return $this->problem($response, 403, 'You are not allowed to list members.');
        }

        $params = $request->getQueryParams();
        $page = filter_var($params['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $per_page = filter_var(
            $params['per_page'] ?? self::DEFAULT_PER_PAGE,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_PER_PAGE]]
        );
        if ($page === false || $per_page === false) {
            return $this->problem(
                $response,
                400,
                sprintf('page must be a positive integer, per_page an integer from 1 to %d.', self::MAX_PER_PAGE)
            );
        }

        $filters = new MembersList($this->preferences);
        //whatever the instance shows by default on its web list
        $filters->filter_account = Members::ALL_ACCOUNTS;
        $filters->current_page = $page;
        $filters->show = $per_page;
        $search = trim((string)($params['q'] ?? ''));
        if ($search !== '') {
            $filters->filter_str = $search;
        }

        $members = $this->factory->make(Members::class, ['filters' => $filters]);
        $data = [];
        foreach ($members->getVisibleMembersList() as $row) {
            $data[] = $this->normalizer->normalize($row, $this->login->getAccessLevel());
        }

        return $this->json(
            $response,
            [
                'data' => $data,
                'meta' => [
                    'total' => $members->getCount(),
                    'page' => $page,
                    'per_page' => $per_page
                ]
            ]
        );
    }
}
