<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Contribution;

use Galette\Access\AccessControl;
use Galette\Access\MembersScope;
use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Filters\ContributionsList;
use Galette\Repository\Contributions;
use Galette\Webhooks\Payload\ContributionNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Contributions list
 *
 * Members see their own contributions, staff and group managers those of the
 * members they can see the contributions of, as on the web list.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListContributions extends AbstractAction
{
    private const array SORTS = [
        'record_date' => ContributionsList::ORDERBY_DATE,
        'begin_date' => ContributionsList::ORDERBY_BEGIN_DATE,
        'end_date' => ContributionsList::ORDERBY_END_DATE,
        'member' => ContributionsList::ORDERBY_MEMBER,
        'type' => ContributionsList::ORDERBY_TYPE,
        'amount' => ContributionsList::ORDERBY_AMOUNT,
        'payment_type' => ContributionsList::ORDERBY_PAYMENT_TYPE,
        'id' => ContributionsList::ORDERBY_ID
    ];

    /**
     * Constructor
     *
     * @param Db                     $zdb           Database
     * @param Login                  $login         Login of the token owner
     * @param Preferences            $preferences   Preferences
     * @param AccessControl          $accessControl Access control
     * @param ObjectFactory          $factory       Objects factory
     * @param ContributionNormalizer $normalizer    Contributions normalizer
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        private readonly ContributionNormalizer $normalizer
    ) {
    }

    /**
     * List contributions, most recent first
     *
     * Query parameters: page, per_page (up to 100), member (contributions of
     * a single member).
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.contributions', pattern: '/contributions', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $pagination = $this->getPagination($request);
        if ($pagination === null) {
            return $this->invalidPagination($response);
        }
        [$page, $per_page] = $pagination;
        $fields = $this->getFields($request, ContributionNormalizer::FIELDS);
        if ($fields === false) {
            return $this->invalidFields($response, ContributionNormalizer::FIELDS);
        }

        $member = $this->getMemberFilter($request);
        if ($member === false) {
            return $this->problem($response, 400, 'member must be a member identifier.');
        }

        $filters = new ContributionsList($this->preferences);
        $this->paginate($filters, $page, $per_page);
        if (!$this->sort($request, $filters, self::SORTS)) {
            return $this->invalidSort($response, self::SORTS);
        }
        $scope = new MembersScope(
            $this->zdb,
            $this->login,
            $this->accessControl->getGroupScope('contribution:read', $this->login)
        );
        if ($member !== null) {
            //the web list falls back to one's own contributions
            if (!$scope->allows($member)) {
                return $this->problem($response, 404, 'Member not found.');
            }
            $filters->filtre_cotis_adh = $member;
        } elseif (!$scope->isGlobal()) {
            //as on the web list
            $filters->filtre_cotis_children = (int)$this->login->id;
        }

        $contributions = $this->factory->make(Contributions::class, ['filters' => $filters]);
        $data = [];
        foreach ($contributions->getList(as_contrib: true) as $contribution) {
            $data[] = $this->only(
                $this->normalizer->normalize($contribution, $this->login->getAccessLevel()),
                $fields
            );
        }

        return $this->listPage(
            response: $response,
            filters: $filters,
            data: $data,
            total: $contributions->getCount(),
            page: $page,
            per_page: $per_page
        );
    }
}
