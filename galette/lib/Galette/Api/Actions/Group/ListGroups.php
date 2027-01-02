<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Group;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Repository\Groups;
use Galette\Webhooks\Payload\GroupNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Groups list
 *
 * Staff see every group, group managers the groups they manage, as on the
 * web list.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListGroups extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login           $login      Login of the token owner
     * @param ObjectFactory   $factory    Objects factory
     * @param GroupNormalizer $normalizer Groups normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly ObjectFactory $factory,
        private readonly GroupNormalizer $normalizer
    ) {
    }

    /**
     * List groups, sorted on their full name
     *
     * Query parameters: page, per_page (up to 100).
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.groups', pattern: '/groups', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $pagination = $this->getPagination($request);
        if ($pagination === null) {
            return $this->invalidPagination($response);
        }
        [$page, $per_page] = $pagination;
        $fields = $this->getFields($request, GroupNormalizer::FIELDS);
        if ($fields === false) {
            return $this->invalidFields($response, GroupNormalizer::FIELDS);
        }

        //full names are built from parents: the list is sorted once read, it
        //cannot be split by the database
        $groups = $this->factory->make(Groups::class)->getList();
        $data = [];
        foreach (array_chunk($groups, $per_page)[$page - 1] ?? [] as $group) {
            $data[] = $this->only($this->normalizer->normalize($group, $this->login->getAccessLevel()), $fields);
        }

        return $this->json(
            $response,
            [
                'data' => $data,
                'meta' => [
                    'total' => count($groups),
                    'page' => $page,
                    'per_page' => $per_page
                ]
            ]
        );
    }
}
