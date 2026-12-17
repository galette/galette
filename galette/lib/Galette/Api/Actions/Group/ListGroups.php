<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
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
 * web list. Not paginated: instances have a few groups.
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
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.groups', pattern: '/groups', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $data = [];
        foreach ($this->factory->make(Groups::class)->getList() as $group) {
            $data[] = $this->normalizer->normalize($group, $this->login->getAccessLevel());
        }

        return $this->json($response, ['data' => $data, 'meta' => ['total' => count($data)]]);
    }
}
