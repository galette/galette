<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks\Payload;

use Galette\Core\Authentication;
use Galette\Entity\Transaction;
use Galette\Util\Currency;
use InvalidArgumentException;
use LogicException;

/**
 * Transactions normalizer
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TransactionNormalizer implements Normalizer
{
    /** Names of the fields, whoever they are sent to */
    public const array FIELDS = ['id', 'date', 'amount', 'currency', 'payment_type', 'member', 'description'];

    /**
     * Constructor
     *
     * @param MemberNormalizer $members  Members normalizer, for the transaction member
     * @param Currency         $currency Currency of the instance
     */
    public function __construct(
        private readonly MemberNormalizer $members,
        private readonly Currency $currency
    ) {
    }

    /**
     * Can this normalizer handle given object?
     *
     * @param object $subject Object carried by the event
     */
    public function supports(object $subject): bool
    {
        return $subject instanceof Transaction;
    }

    /**
     * Normalize transaction
     *
     * @param object $subject      Transaction
     * @param int    $access_level Webhook access level
     *
     * @return array<string, mixed>
     */
    public function normalize(object $subject, int $access_level): array
    {
        if (!$subject instanceof Transaction) {
            throw new InvalidArgumentException('Unsupported subject ' . $subject::class);
        }

        $member_id = $subject->member;
        $data = [
            'id' => $subject->id,
            'date' => $subject->getDate('date', translated: false),
            //as stored: the object keeps the amount as it has been posted
            'amount' => round($subject->amount ?? throw new LogicException('Transaction has no amount'), 2),
            //the one of the instance, null when it is not set
            'currency' => $this->currency->getCode(),
            'payment_type' => $subject->payment_type !== null
                //original label: payloads must not depend on the language of whoever triggered the event
                ? ['id' => (int)$subject->payment_type, 'label' => $subject->getPaymentType(translated: false)]
                : null,
            'member' => $member_id !== null ? $this->members->summarize((int)$member_id, $access_level) : null,
        ];
        if ($access_level >= Authentication::ACCESS_STAFF) {
            $data['description'] = $subject->description;
        }
        return $data;
    }
}
