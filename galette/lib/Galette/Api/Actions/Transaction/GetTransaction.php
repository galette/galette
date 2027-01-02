<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Transaction;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Entity\Transaction;
use Galette\Webhooks\Payload\TransactionNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * One transaction
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class GetTransaction extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Login                 $login      Login of the token owner
     * @param ObjectFactory         $factory    Objects factory
     * @param TransactionNormalizer $normalizer Transactions normalizer
     */
    public function __construct(
        private readonly Login $login,
        private readonly ObjectFactory $factory,
        private readonly TransactionNormalizer $normalizer
    ) {
    }

    /**
     * Get a transaction
     *
     * One that cannot be displayed is not found either, so that identifiers
     * cannot be probed.
     *
     * @param Request  $request  Request
     * @param Response $response Response
     * @param int      $id       Transaction identifier
     */
    #[Route(name: 'api.transaction', pattern: '/transactions/{id:' . self::ID_PATTERN . '}', methods: ['GET'])]
    public function __invoke(Request $request, Response $response, int $id): Response
    {
        $fields = $this->getFields($request, TransactionNormalizer::FIELDS);
        if ($fields === false) {
            return $this->invalidFields($response, TransactionNormalizer::FIELDS);
        }

        $transaction = $this->factory->make(Transaction::class);
        //quiet: clients must not be able to fill logs with errors
        if (!$transaction->load($id, quiet: true) || !$transaction->canShow($this->login)) {
            return $this->problem($response, 404, 'Transaction not found.');
        }

        return $this->json(
            $response,
            ['data' => $this->only($this->normalizer->normalize($transaction, $this->login->getAccessLevel()), $fields)]
        );
    }
}
