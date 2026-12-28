<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions;

use Galette\Access\AccessControl;
use Galette\Access\Permissions;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\OAuth\ClaimsBuilder;
use Galette\Webhooks\Payload\MemberNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Safe\DateTimeImmutable;

/**
 * Member the token belongs to, and the token itself
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Me extends AbstractAction
{
    /** Dues state, that members always see on their own card, and on their children ones */
    public const array DUES = ['date_echeance', 'bool_exempt_adh'];

    /**
     * Constructor
     *
     * @param Login            $login         Login of the token owner
     * @param MemberNormalizer $normalizer    Members normalizer
     * @param Permissions      $permissions   Permissions registry
     * @param AccessControl    $accessControl Access control
     * @param ObjectFactory    $factory       Objects factory
     */
    public function __construct(
        private readonly Login $login,
        private readonly MemberNormalizer $normalizer,
        private readonly Permissions $permissions,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory
    ) {
    }

    /**
     * Show token owner
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.me', pattern: '/me', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $fields = $this->getFields($request, $this->normalizer->getFields());
        if ($fields === false) {
            return $this->invalidFields($response, $this->normalizer->getFields());
        }

        $token = $this->getToken($request);
        $member = $this->normalizer->normalizeById(
            id: (int)$this->login->id,
            access_level: $this->login->getAccessLevel(),
            granted: self::DUES
        );
        if ($member === null) {
            return $this->problem($response, 404);
        }

        $expiration = $token->getExpirationDate();
        return $this->json(
            $response,
            [
                'data' => $this->only($member, $fields),
                'meta' => [
                    'token' => [
                        'id' => $token->getId(),
                        'name' => $token->getName(),
                        'scopes' => $token->getScopes(),
                        //with its time zone, clients may be in another one
                        'expires_at' => $expiration === null
                            ? null
                            : (new DateTimeImmutable($expiration))->format(DATE_ATOM)
                    ],
                    'roles' => $this->getRoles(),
                    'permissions' => $this->getPermissions()
                ]
            ]
        );
    }

    /**
     * Get roles of the token owner, named as the OpenID Connect claim does
     *
     * @return list<string>
     */
    private function getRoles(): array
    {
        //not from the login: it forgets the groups staff members manage
        $member = $this->factory->make(Adherent::class, ['deps' => false]);
        return $member->load((int)$this->login->id) ? ClaimsBuilder::getRoles($member) : [];
    }

    /**
     * Get permissions of the token owner, beyond what they own
     *
     * @return list<array{name: string, scope: string}>
     */
    private function getPermissions(): array
    {
        $permissions = [];
        foreach (array_keys($this->permissions->getAll()) as $name) {
            $groups = $this->accessControl->getGroupScope($name);
            if ($groups !== []) {
                $permissions[] = ['name' => $name, 'scope' => $groups === null ? 'all' : 'groups'];
            }
        }
        return $permissions;
    }
}
