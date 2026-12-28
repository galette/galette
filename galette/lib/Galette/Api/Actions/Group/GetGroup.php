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
use Galette\Entity\Group;
use Galette\Webhooks\Payload\GroupNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * One group
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetGroup extends AbstractAction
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
     * Get a group
     *
     * One that cannot be displayed is not found either, so that identifiers
     * cannot be probed.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param int      $id       Group identifier
     */
    #[Route(name: 'api.group', pattern: '/groups/{id:' . self::ID_PATTERN . '}', methods: ['GET'])]
    public function __invoke(Request $request, Response $response, int $id): Response
    {
        $fields = $this->getFields($request, GroupNormalizer::FIELDS);
        if ($fields === false) {
            return $this->invalidFields($response, GroupNormalizer::FIELDS);
        }

        $group = $this->factory->make(Group::class);
        if (!$group->load($id) || !$group->canShow($this->login)) {
            return $this->problem($response, 404, 'Group not found.');
        }

        return $this->json(
            $response,
            ['data' => $this->only($this->normalizer->normalize($group, $this->login->getAccessLevel()), $fields)]
        );
    }
}
