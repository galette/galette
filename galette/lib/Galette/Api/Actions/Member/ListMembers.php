<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Member;

use Galette\Access\AccessControl;
use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Filters\MembersList;
use Galette\Repository\Groups;
use Galette\Repository\Members;
use Galette\Webhooks\Payload\MemberNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Members list
 *
 * Same members as the web list: everyone for staff, the members of their
 * groups for groups managers. Filters and their default values are those of
 * the web list too.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListMembers extends AbstractAction
{
    /** Fields the search applies to */
    private const array FIELDS = [
        'name' => Members::FILTER_NAME,
        'number' => Members::FILTER_NUMBER,
        'company_name' => Members::FILTER_COMPANY_NAME,
        'address' => Members::FILTER_ADDRESS,
        'email' => Members::FILTER_MAIL,
        'job' => Members::FILTER_JOB,
        'info' => Members::FILTER_INFOS,
        'id' => Members::FILTER_ID
    ];

    private const array MEMBERSHIPS = [
        'all' => Members::MEMBERSHIP_ALL,
        'up_to_date' => Members::MEMBERSHIP_UP2DATE,
        'close_expiry' => Members::MEMBERSHIP_NEARLY,
        'late' => Members::MEMBERSHIP_LATE,
        'never' => Members::MEMBERSHIP_NEVER,
        'staff' => Members::MEMBERSHIP_STAFF,
        'admin' => Members::MEMBERSHIP_ADMIN,
        'none' => Members::MEMBERSHIP_NONE
    ];

    private const array ACCOUNTS = [
        'all' => Members::ALL_ACCOUNTS,
        'active' => Members::ACTIVE_ACCOUNT,
        'inactive' => Members::INACTIVE_ACCOUNT
    ];

    private const array EMAILS = [
        'any' => Members::FILTER_DC_EMAIL,
        'with' => Members::FILTER_W_EMAIL,
        'without' => Members::FILTER_WO_EMAIL
    ];

    /** Value of the group parameter for members who are in no group */
    private const string NO_GROUP = 'none';
    private const array SORTS = [
        'family_name' => Members::ORDERBY_NAME,
        'nickname' => Members::ORDERBY_NICKNAME,
        'status' => Members::ORDERBY_STATUS,
        'due_date' => Members::ORDERBY_FEE_STATUS,
        'modification_date' => Members::ORDERBY_MODIFDATE,
        'id' => Members::ORDERBY_ID
    ];

    /**
     * Constructor
     *
     * @param Db               $zdb           Database
     * @param Login            $login         Login of the token owner
     * @param Preferences      $preferences   Preferences
     * @param AccessControl    $accessControl Access control
     * @param ObjectFactory    $factory       Objects factory
     * @param MemberNormalizer $normalizer    Members normalizer
     */
    public function __construct(
        private readonly Db $zdb,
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
     * Query parameters: page, per_page (up to 100), q (search) and field (where
     * to search, the name by default), membership, account, email and group.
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

        $pagination = $this->getPagination($request);
        if ($pagination === null) {
            return $this->invalidPagination($response);
        }
        [$page, $per_page] = $pagination;
        $fields = $this->getFields($request, $this->normalizer->getFields());
        if ($fields === false) {
            return $this->invalidFields($response, $this->normalizer->getFields());
        }

        $filters = new MembersList($this->preferences);
        $this->paginate($filters, $page, $per_page);
        if (!$this->sort($request, $filters, self::SORTS)) {
            return $this->invalidSort($response, self::SORTS);
        }
        $params = $request->getQueryParams();
        $error = $this->setFilters($filters, $params);
        if ($error !== null) {
            return $this->problem($response, 400, $error);
        }
        if (!$this->setGroupFilter($filters, $params['group'] ?? null)) {
            return $this->problem($response, 404, 'Group not found.');
        }

        $members = $this->factory->make(Members::class, ['filters' => $filters]);
        $data = array_map(
            fn(array $member): array => $this->only($member, $fields),
            $this->normalizer->normalizeList($members->getVisibleMembersList(), $this->login->getAccessLevel())
        );

        return $this->listPage(
            response: $response,
            filters: $filters,
            data: $data,
            total: $members->getCount(),
            page: $page,
            per_page: $per_page
        );
    }

    /**
     * Apply query parameters, but the group existence, to filters
     *
     * Those that are not set keep the default value of the web list.
     *
     * @param MembersList          $filters Filters
     * @param array<string, mixed> $params  Query parameters
     *
     * @return ?string Explanation when a parameter is invalid
     */
    private function setFilters(MembersList $filters, array $params): ?string
    {
        $choices = [
            'field' => ['field_filter', self::FIELDS],
            'membership' => ['membership_filter', self::MEMBERSHIPS],
            'account' => ['filter_account', self::ACCOUNTS],
            'email' => ['email_filter', self::EMAILS]
        ];
        foreach ($choices as $name => [$property, $values]) {
            $value = $params[$name] ?? null;
            if ($value === null) {
                continue;
            }
            if (!is_string($value) || !isset($values[$value])) {
                return sprintf('%s must be one of: %s.', $name, implode(', ', array_keys($values)));
            }
            $filters->$property = $values[$value];
        }

        $group = $params['group'] ?? null;
        if ($group !== null && $group !== self::NO_GROUP && !$this->isIdentifier($group)) {
            return sprintf('group must be a group identifier, or %s.', self::NO_GROUP);
        }

        $search = $params['q'] ?? '';
        if (!is_string($search)) {
            return 'q must be a string.';
        }
        $search = trim($search);
        if ($search !== '') {
            if ($filters->field_filter === Members::FILTER_ID && !$this->isIdentifier($search)) {
                return 'q must be a member identifier when field is id.';
            }
            $filters->filter_str = $search;
        }

        return null;
    }

    /**
     * Apply the group parameter to filters
     *
     * Only groups the token owner sees can be chosen, as on the web list.
     *
     * @param MembersList $filters Filters
     * @param ?string     $group   Group identifier, NO_GROUP, or null when none is asked
     *
     * @return bool False when the group does not exist, or cannot be seen
     */
    private function setGroupFilter(MembersList $filters, ?string $group): bool
    {
        if ($group === null) {
            return true;
        }
        if ($group === self::NO_GROUP) {
            $filters->group_filter = Members::GROUP_NONE;
            return true;
        }

        $id = (int)$group;
        $scope = $this->accessControl->getGroupScope('group:read', $this->login);
        if (($scope !== null && !in_array($id, $scope, strict: true)) || !Groups::exists($this->zdb, $id)) {
            return false;
        }
        $filters->group_filter = $id;
        return true;
    }

    /**
     * Is value an identifier?
     *
     * @param mixed $value Value
     */
    private function isIdentifier(mixed $value): bool
    {
        return filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_ID]]
        ) !== false;
    }
}
