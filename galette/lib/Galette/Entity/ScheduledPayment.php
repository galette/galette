<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Safe\DateTime;
use Galette\Helpers\ChecksHelper;
use Galette\Helpers\EntityHelper;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\IsNull;
use Laminas\Db\Sql\Predicate\Operator;
use Laminas\Db\Sql\Predicate\PredicateSet;
use Throwable;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Util\Currency;

/**
 * Scheduled payment
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class ScheduledPayment
{
    use ChecksHelper;
    use EntityHelper;

    public const string TABLE = 'payments_schedules';
    public const string PK = 'id_schedule';
    private int $id;
    private Contribution $contribution;
    private PaymentType $payment_type;
    private string $creation_date;
    private string $scheduled_date;
    private float $amount;
    private bool $is_paid = false;
    private ?string $comment = null;
    /** @var string[] */
    private array $errors = [];

    /**
     * Main constructor
     *
     * @param Db                                      $zdb          Database instance
     * @param Login                                   $login        Login instance
     * @param Preferences                             $preferences  Preferences instance
     * @param ObjectFactory                           $factory      Objects factory
     * @param Currency                                $currency     Currency of the instance
     * @param ArrayObject<string,int|string>|int|null $args         Arguments
     * @param ?Contribution                           $contribution Contribution already loaded, from a list
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly ObjectFactory $factory,
        private readonly Currency $currency,
        ArrayObject|int|null $args = null,
        ?Contribution $contribution = null
    ) {
        $now = new DateTime();
        $this->creation_date = $now->format('Y-m-d');
        $this->scheduled_date = $now->format('Y-m-d');

        $this->setFields();

        if (is_int($args)) {
            $this->load($args);
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args, $contribution);
        }
    }

    /**
     * Load a scheduled payment from its identifier
     *
     * @param int $id Identifier
     */
    public function load(int $id): bool
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->limit(1)->where([self::PK => $id]);

            $results = $this->zdb->execute($select);
            $rs = $results->current();

            if (!$rs) {
                Analog::log('Load scheduled payment #' . $id . ': not found', Analog::INFO);
                return false;
            }
            $this->loadFromRS($rs);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred loading scheduled payment #' . $id);
            throw $e;
        }
    }

    /**
     * Load scheduled payment from a db ResultSet
     *
     * @param ArrayObject<string, int|string> $rs           ResultSet
     * @param ?Contribution                   $contribution Contribution already loaded, from a list
     */
    private function loadFromRS(ArrayObject $rs, ?Contribution $contribution = null): void
    {
        $pk = self::PK;
        $this->id = (int)$rs->$pk;
        $this->contribution = $contribution !== null && $contribution->id === (int)$rs->{Contribution::PK}
            ? $contribution
            : $this->factory->make(
                Contribution::class,
                ['login' => $this->login, 'args' => (int)$rs->{Contribution::PK}]
            );
        $this->payment_type = new PaymentType($this->zdb, (int)$rs->id_paymenttype);
        $this->creation_date = $rs->creation_date;
        $this->scheduled_date = $rs->scheduled_date;
        $this->amount = (float)$rs->amount;
        $this->is_paid = (bool)$rs->paid;
        $this->comment = $rs->comment;
    }

    /**
     * Check data
     *
     * @param array<string,mixed> $data Data
     */
    public function check(array $data): bool
    {
        $this->errors = [];
        if (isset($data['amount'])) {
            $data['amount'] = $this->getPostedAmount($data['amount']);
        }
        $this->contribution = $this->factory->make(Contribution::class, ['login' => $this->login]);

        if (!isset($data[Contribution::PK]) || !is_numeric($data[Contribution::PK])) {
            $this->errors[] = _T('Contribution is required');
        } elseif (
            !$this->contribution->load((int)$data[Contribution::PK])
            //permission may be granted on some groups only
            || !$this->contribution->canSchedule($this->login)
        ) {
            $this->errors[] = _T('Unable to load contribution');
        } else {
            if (isset($data['amount'])) {
                //Amount is not required (will defaults to contribution amount)
                $this->checkAmount($data['amount']);
            }
            if ($this->contribution->payment_type !== PaymentType::SCHEDULED) {
                $this->errors[] = _T('Payment type for contribution must be set to scheduled');
            }
        }

        $this->checkPaymentType($data);

        if (!isset($data['scheduled_date'])) {
            $this->errors[] = _T('Scheduled date is required');
        }

        if (count($this->errors) > 0) {
            Analog::log('Check scheduled payment: refused (' . implode(' ', $this->errors) . ')', Analog::INFO);
            return false;
        }

        $this
            ->setContribution((int)$data[Contribution::PK])
            ->setPaymentType((int)$data['id_paymenttype'])
            ->setCreationDate($data['creation_date'] ?? date('Y-m-d'))
            ->setScheduledDate($data['scheduled_date'])
            ->setAmount(isset($data['amount']) ? (float)$data['amount'] : $this->getContributionAmount())
            ->setPaid(isset($data['paid']) ? (bool)$data['paid'] : false)
            ->setComment($data['comment'] ?? null);

        return true;
    }

    /**
     * Check scheduled amount
     *
     * @param string $amount Posted amount, with a dot as decimal separator
     */
    private function checkAmount(string $amount): void
    {
        if (!$this->isPositiveNumber($amount)) {
            $this->errors[] = _T('Amount must be a positive number');
            return;
        }

        $not_allocated = $this->contribution->amount - $this->getAllocation($this->contribution->id);
        if (isset($this->id)) {
            $not_allocated += $this->amount;
        }
        //rounded, since subtracting floats is not exact
        if (round((float)$amount - $not_allocated, 2) > 0) {
            $this->errors[] = _T('Amount cannot be greater than non allocated amount');
        }

        $error = $this->currency->checkDecimals(
            (float)$amount,
            $not_allocated,
            isset($this->id) ? $this->amount : null
        );
        if ($error !== null) {
            $this->errors[] = $error;
        }
    }

    /**
     * Check payment type
     *
     * @param array<string,mixed> $data Posted data
     */
    private function checkPaymentType(array $data): void
    {
        if (!isset($data['id_paymenttype']) || !is_numeric($data['id_paymenttype'])) {
            $this->errors[] = _T('Payment type is required');
        } elseif ((int)$data['id_paymenttype'] === PaymentType::SCHEDULED) {
            //no schedule inception allowed!
            $this->errors[] = _T('Cannot schedule a scheduled payment!');
        } else {
            $this->payment_type = new PaymentType($this->zdb, (int)$data['id_paymenttype']);
        }
    }

    /**
     * Store scheduled payment in database
     */
    public function store(): bool
    {
        $data = [
            Contribution::PK => $this->contribution->id,
            'id_paymenttype' => $this->payment_type->id,
            'scheduled_date' => $this->scheduled_date,
            'amount' => $this->amount,
            'paid' => $this->is_paid,
            'comment' => $this->comment
        ];
        try {
            if (isset($this->id) && $this->id > 0) {
                $update = $this->zdb->update(self::TABLE);
                $update->set($data)->where([self::PK => $this->id]);
                $this->zdb->execute($update);
            } else {
                $data['creation_date'] = $this->creation_date;
                $insert = $this->zdb->insert(self::TABLE);
                $insert->values($data);
                $add = $this->zdb->execute($insert);
                if (!$add->count() > 0) {
                    Analog::log('Not stored!', Analog::ERROR);
                    return false;
                }

                $this->id = $this->zdb->getLastGeneratedValue($this);
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, "An error occurred storing scheduled payment:\n" . print_r($data, return: true));
            throw $e;
        }
    }

    /**
     * Remove current
     */
    public function remove(): bool
    {
        $id = $this->id;

        try {
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where([self::PK => $id]);
            $this->zdb->execute($delete);
            Analog::log(
                'Scheduled Payment #' . $id . ' deleted successfully.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to delete scheduled payment ' . $id);
            throw $e;
        }
    }

    /**
     * Get identifier
     */
    public function getId(): ?int
    {
        return $this->id ?? null;
    }

    /**
     * Get contribution
     */
    public function getContribution(): Contribution
    {
        return $this->contribution;
    }

    /**
     * Set contribution
     *
     * @param int|Contribution $contribution Contribution instance or id
     */
    public function setContribution(int|Contribution $contribution): self
    {
        if (is_int($contribution)) {
            try {
                $contrib = $this->factory->make(Contribution::class, ['login' => $this->login]);
                if ($contrib->load($contribution)) {
                    $this->contribution = $contrib;
                } else {
                    throw new \RuntimeException('Cannot load contribution #' . $contribution);
                }
            } catch (Throwable $e) {
                Logs::exception(
                    $e,
                    'Unable to load contribution #' . $contribution,
                    Analog::ERROR
                );
                $this->errors[] = _T('Unable to load contribution');
            }
        } else {
            $this->contribution = $contribution;
        }
        return $this;
    }

    /**
     * Get payment type
     */
    public function getPaymentType(): PaymentType
    {
        return $this->payment_type ?? new PaymentType($this->zdb, $this->preferences->pref_default_paymenttype);
    }

    /**
     * Set payment type
     *
     * @param int|PaymentType $payment_type Payment type instance or id
     */
    public function setPaymentType(int|PaymentType $payment_type): self
    {
        if (is_int($payment_type)) {
            try {
                $ptype = new PaymentType($this->zdb);
                if ($ptype->load($payment_type)) {
                    $this->payment_type = $ptype;
                } else {
                    throw new \RuntimeException('Cannot load payment type #' . $payment_type);
                }
            } catch (Throwable $e) {
                Logs::exception(
                    $e,
                    'Unable to load payment type #' . $payment_type,
                    Analog::ERROR
                );
                $this->errors[] = _T('Unable to load payment type');
            }
        } else {
            $this->payment_type = $payment_type;
        }

        return $this;
    }

    /**
     * Get creation date
     *
     * @param bool $formatted Get formatted date, or DateTime object
     *
     * @return ($formatted is true ? ?string : ?DateTime)
     */
    public function getCreationDate(bool $formatted = true): string|DateTime|null
    {
        return $this->getDate('creation_date', $formatted);
    }

    /**
     * Set creation date
     *
     * @param string $creation_date Creation date
     */
    public function setCreationDate(string $creation_date): self
    {
        $this->setDate('creation_date', $creation_date);
        return $this;
    }

    /**
     * Get scheduled date
     *
     * @param bool $formatted Get formatted date, or DateTime object
     *
     * @return ($formatted is true ? ?string : ?DateTime)
     */
    public function getScheduledDate(bool $formatted = true): string|DateTime|null
    {
        return $this->getDate('scheduled_date', $formatted);
    }

    /**
     * Set scheduled date
     *
     * @param string $scheduled_date Scheduled date
     */
    public function setScheduledDate(string $scheduled_date): self
    {
        $this->setDate('scheduled_date', $scheduled_date);
        return $this;
    }

    /**
     * Get amount
     */
    public function getAmount(): ?float
    {
        return $this->amount ?? null;
    }

    /**
     * Set amount
     *
     * @param float $amount Amount
     */
    public function setAmount(float $amount): self
    {
        $this->amount = $amount;
        return $this;
    }

    /**
     * Get amount of the scheduled contribution, used when none is given
     *
     * @throws \LogicException when the contribution has no amount
     */
    private function getContributionAmount(): float
    {
        return $this->contribution->amount
            ?? throw new \LogicException('Scheduled contribution has no amount.');
    }

    /**
     * Is payment done?
     */
    public function isPaid(): bool
    {
        return $this->is_paid;
    }

    /**
     * Set paid
     *
     * @param bool $is_paid Paid status
     */
    public function setPaid(bool $is_paid = true): self
    {
        $this->is_paid = $is_paid;
        return $this;
    }

    /**
     * Is payment due?
     */
    public function isDue(): bool
    {
        $date = $this->getScheduledDate(formatted: false);
        if (!$date instanceof DateTime) {
            //no date, or an invalid one: cannot be due
            return false;
        }
        return !$this->isPaid() && $date->getTimestamp() < time();
    }

    /**
     * Get comment
     */
    public function getComment(): ?string
    {
        return $this->comment;
    }

    /**
     * Set comment
     *
     * @param ?string $comment Comment
     */
    public function setComment(?string $comment): self
    {
        $this->comment = $comment;
        return $this;
    }

    /**
     * Is a contribution handled from a scheduled payment?
     *
     * @param int $id_cotis Contribution identifier
     *
     * @throws Throwable
     */
    public function isContributionHandled(int $id_cotis): bool
    {
        $select = $this->zdb->select(self::TABLE);
        $select->limit(1)->where([Contribution::PK => $id_cotis]);

        $results = $this->zdb->execute($select);
        return $results->count() > 0;
    }

    /**
     * Get allocated amount
     *
     * @param int $id_cotis Contribution identifier
     *
     * @throws Throwable
     */
    public function getAllocation(int $id_cotis): float
    {
        $select = $this->zdb->select(self::TABLE);
        $select->columns(['allocation' => new Expression('SUM(amount)')]);
        $select->where([Contribution::PK => $id_cotis]);

        $results = $this->zdb->execute($select);
        $result = $results->current();
        return (float)($result->allocation ?? 0);
    }

    /**
     * Get allocated amount for current contribution
     *
     * @throws Throwable
     */
    public function getAllocated(): float
    {
        return $this->getAllocation($this->contribution->id);
    }

    /**
     * Get missing amount
     */
    public function getMissingAmount(): float
    {
        return round($this->contribution->amount - $this->getAllocated(), 2);
    }

    /**
     * Is scheduled payment fully allocated?
     *
     * @param Contribution $contrib Contribution
     */
    public function isFullyAllocated(Contribution $contrib): bool
    {
        return $this->getAllocation($contrib->id) >= $contrib->amount;
    }

    /**
     * Get not fully allocated scheduled payments
     *
     * @return list<array<string, mixed>>
     */
    public function getNotFullyAllocated(): array
    {
        $select = $this->zdb->select(Contribution::TABLE, 'c');
        $select->columns([Contribution::PK, 'montant_cotis']);
        $select->quantifier('DISTINCT');

        $select->join(
            name: ['s' => PREFIX_DB . self::TABLE],
            //$on,
            on: 'c.' . Contribution::PK . '=s.' . Contribution::PK,
            columns: ['allocated' => new Expression('SUM(s.amount)')],
            type: $select::JOIN_LEFT
        );

        $select->group('c.' . Contribution::PK);
        $select->where(['c.type_paiement_cotis' => PaymentType::SCHEDULED]);
        $select->having([
            new PredicateSet(
                [
                    new Operator(
                        // @phpstan-ignore argument.type (laminas docs -_-)
                        new \Laminas\Db\Sql\Predicate\Expression('SUM(s.amount)'),
                        '<',
                        new \Laminas\Db\Sql\Predicate\Expression('c.montant_cotis')
                    ),
                    // @phpstan-ignore argument.type (laminas docs -_-)
                    new IsNull(new \Laminas\Db\Sql\Predicate\Expression('SUM(s.amount)'))
                ],
                PredicateSet::OP_OR
            )
        ]);

        $results = $this->zdb->execute($select);

        return $results->toArray();
    }

    /**
     * Set fields, must populate $this->fields
     */
    protected function setFields(): self
    {
        $this->fields = [
            self::PK            => [
                'label'    => _T('Scheduled payment ID'), //not a field in the form
                'propname' => 'id'
            ],
            Contribution::PK       => [
                'label'    => _T('Contribution ID'), //not a field in the form
                'propname' => 'contribution'
            ],
            'id_paymenttype'   => [
                'label'    => _T('Payment type:'),
                'propname' => 'payment_type'
            ],
            'creation_date'    => [
                'label'    => _T('Record date:'),
                'propname' => 'creation_date'
            ],
            'scheduled_date'   => [
                'label'    => _T('Scheduled date:'),
                'propname' => 'scheduled_date'
            ],
            'amount'           => [
                'label'    => _T('Amount:'),
                'propname' => 'amount'
            ],
            'paid'          => [
                'label'    => _T('Paid'),
                'propname' => 'is_paid'
            ],
            'comment'          => [
                'label'    => _T('Comments:'),
                'propname' => 'comment'
            ]
        ];

        return $this;
    }
}
