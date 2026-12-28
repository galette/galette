<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Contribution;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Contribution;
use Galette\Webhooks\Payload\ContributionNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * One contribution
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetContribution extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login                  $login      Login of the token owner
     * @param ObjectFactory          $factory    Objects factory
     * @param ContributionNormalizer $normalizer Contributions normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly ObjectFactory $factory,
        private readonly ContributionNormalizer $normalizer
    ) {
    }

    /**
     * Get a contribution
     *
     * One that cannot be displayed is not found either, so that identifiers
     * cannot be probed.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param int      $id       Contribution identifier
     */
    #[Route(name: 'api.contribution', pattern: '/contributions/{id:' . self::ID_PATTERN . '}', methods: ['GET'])]
    public function __invoke(Request $request, Response $response, int $id): Response
    {
        $fields = $this->getFields($request, ContributionNormalizer::FIELDS);
        if ($fields === false) {
            return $this->invalidFields($response, ContributionNormalizer::FIELDS);
        }

        $contribution = $this->factory->make(Contribution::class);
        //quiet: clients must not be able to fill logs with errors
        if (!$contribution->load($id, quiet: true) || !$contribution->canShow($this->login)) {
            return $this->problem($response, 404, 'Contribution not found.');
        }

        return $this->json(
            $response,
            ['data' => $this->only($this->normalizer->normalize($contribution, $this->login->getAccessLevel()), $fields)]
        );
    }
}
