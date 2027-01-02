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
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\Webhooks\Payload\MemberNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * One member
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetMember extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login            $login         Login of the token owner
     * @param AccessControl    $accessControl Access control
     * @param ObjectFactory    $factory       Objects factory
     * @param MemberNormalizer $normalizer    Members normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        private readonly MemberNormalizer $normalizer
    ) {
    }

    /**
     * Show a member
     *
     * A member that exists but cannot be shown answers 404 as well: whether
     * an identifier is in use is none of the client's business.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param int      $id       Member id
     */
    #[Route(name: 'api.member', pattern: '/members/{id:' . self::ID_PATTERN . '}', methods: ['GET'])]
    public function __invoke(Request $request, Response $response, int $id): Response
    {
        $fields = $this->getFields($request, $this->normalizer->getFields());
        if ($fields === false) {
            return $this->invalidFields($response, $this->normalizer->getFields());
        }

        //looked up first: loading a member that does not exist logs an error,
        //which clients must not be able to fill logs with
        $data = $this->normalizer->normalizeById($id, $this->login->getAccessLevel());
        $member = $this->factory->make(Adherent::class, ['deps' => false]);
        if ($data === null || !$member->load($id) || !$this->accessControl->can('member:read', $member)) {
            return $this->problem($response, 404, 'Member not found.');
        }

        return $this->json($response, ['data' => $this->only($data, $fields)]);
    }
}
