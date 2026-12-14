<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use DateInterval;
use Galette\Core\Db;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Entity\Reminder;
use Galette\Filters\MembersList;
use Laminas\Db\Adapter\Driver\StatementInterface;
use LogicException;
use Safe\DateTime;
use Throwable;

/**
 * Reminders
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class Reminders
{
    public const string TABLE = 'reminders';
    public const string PK = 'reminder_id';

    /** @var array<int> */
    private array $selected;
    /** @var array<int, array<int, Adherent>> Members to remind, by reminder type */
    private array $toremind;
    private StatementInterface $select_stmt;

    /**
     * Main constructor
     *
     * @param Db            $zdb         Database
     * @param Preferences   $preferences Preferences
     * @param ObjectFactory $factory     Objects factory
     * @param ?array<int>   $selected    Selected types for sending
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly ObjectFactory $factory,
        ?array $selected = null
    ) {
        if (isset($selected)) {
            $this->selected = array_map(intval(...), $selected);
        } else {
            $this->selected = [Reminder::IMPENDING, Reminder::LATE];
        }
    }

    /**
     * Load late members
     *
     * @param bool $nomail Get reminders for members who do not have email address
     */
    private function loadLate(bool $nomail = false): void
    {
        $now = new DateTime();
        $filters = new MembersList($this->preferences);
        $filters->filter_account = Members::ACTIVE_ACCOUNT;
        $filters->membership_filter = Members::MEMBERSHIP_LATE;
        $filters->email_filter = ($nomail === false ? Members::FILTER_W_EMAIL : Members::FILTER_WO_EMAIL);

        $members = $this->factory->make(Members::class, ['filters' => $filters]);
        $members_list = $members->getList(as_members: true);

        if (!count($members_list)) {
            return;
        }

        foreach ($members_list as $member) {
            //per default, no reminder is sent.
            $toremind = false;

            //for each member, check if there are existing reminders send since $limit_date
            $reminders = $this->select_stmt->execute(
                [
                    'reminder_type' => Reminder::LATE,
                    'reminder_dest' => $member->id
                ]
            );

            $due_date = new DateTime($member->rdue_date ?? throw new LogicException('Member #' . $member->id . ' has no due date'));
            //reminders 30 days and 60 days after
            $first = clone $due_date;
            $second = clone $due_date;
            $first->modify('+30 days');
            $second->modify('+60 days');

            if ($reminders->count() > 0) {
                //a reminder of this type already exists in period
                $reminder = $reminders->current();
                $last_reminder = new DateTime($reminder['reminder_date']);
                if ($now >= $second && $second > $last_reminder || $now > $first && $first > $last_reminder) {
                    $toremind = true;
                }
            } elseif ($now >= $first) {
                //no existing reminder. Just check if we exceed first reminder date to send it
                $toremind = true;
            }

            if ($toremind === true) {
                $this->toremind[Reminder::LATE][$member->id ?? throw new \LogicException('Stored member has no id')] = $member;
            }
        }
    }

    /**
     * Load late members
     *
     * @param bool $nomail Get reminders for members who do not have email address
     */
    private function loadImpendings(bool $nomail = false): void
    {
        $now = new DateTime();
        $filters = new MembersList($this->preferences);
        $filters->filter_account = Members::ACTIVE_ACCOUNT;
        $filters->membership_filter = Members::MEMBERSHIP_NEARLY;
        $filters->email_filter = ($nomail === false ? Members::FILTER_W_EMAIL : Members::FILTER_WO_EMAIL);

        $members = $this->factory->make(Members::class, ['filters' => $filters]);
        $members_list = $members->getList(as_members: true);

        if (!count($members_list)) {
            return;
        }

        foreach ($members_list as $member) {
            //per default, no reminder is sent.
            $toremind = false;

            //for each member, check if there are existing reminders send since $limit_date
            $reminders = $this->select_stmt->execute(
                [
                    'reminder_type' => Reminder::IMPENDING,
                    'reminder_dest' => $member->id
                ]
            );

            $due_date = new DateTime($member->rdue_date ?? throw new LogicException('Member #' . $member->id . ' has no due date'));
            //reminders 30 days and 7 days before
            $first = clone $due_date;
            $second = clone $due_date;
            $first->modify('-30 days');
            $second->modify('-7 days');

            if ($reminders->count() > 0) {
                //a reminder of this type already exists in period. Do not remind until date has been checked.
                $toremind = false;
                $reminder = $reminders->current();
                $last_reminder = new DateTime($reminder['reminder_date']);
                if ($now >= $second && $second > $last_reminder || $now >= $first && $first > $last_reminder) {
                    //current date is after first or second reminder
                    $toremind = true;
                }
            } elseif ($now >= $first) {
                //no existing reminder. Just check if we exceed first reminder date to send it
                $toremind = true;
            }

            if ($toremind === true) {
                $this->toremind[Reminder::IMPENDING][$member->id ?? throw new \LogicException('Stored member has no id')] = $member;
            }
        }
    }

    /**
     * Get limit date calculated from preferences
     *
     * @throws Throwable
     */
    private function getLimitDate(): DateTime
    {
        $limit_now = new DateTime();
        $limit_now->setTime(23, 59, 59);
        $period_start = $this->preferences->getMembershipPeriodStart($limit_now);
        if ($period_start !== null) {
            //case beginning of membership
            $limit_date = DateTime::createFromImmutable($period_start);
        } elseif ($this->preferences->pref_membership_ext != '') {
            //case membership extension
            $limit_date = clone $limit_now;
            $limit_date->sub(new DateInterval('P' . $this->preferences->pref_membership_ext . 'M'));
        } else {
            throw new \RuntimeException(
                'Unable to define end date; none of pref_beg_membership nor pref_membership_ext are defined!'
            );
        }

        return $limit_date;
    }

    /**
     * Get the list of reminders
     *
     * @param bool $nomail Get reminders for members who do not have email address
     *
     * @return array<Reminder>
     * @phpstan-impure reads the database, results move with stored contributions
     */
    public function getList(bool $nomail = false): array
    {
        $this->toremind = [
            Reminder::IMPENDING => [],
            Reminder::LATE => []
        ];

        $limit_date = $this->getLimitDate();
        $select = $this->zdb->select(Reminder::TABLE);
        $select->where(
            [
                'reminder_type' => ':reminder_type',
                'reminder_dest' => ':reminder_dest'
            ]
        );
        $select->where->greaterThanOrEqualTo(
            'reminder_date',
            $limit_date->format('Y-m-d')
        );
        $select->order('reminder_date DESC')
            ->limit(1);

        $this->select_stmt = $this->zdb->sql->prepareStatementForSqlObject($select);

        $reminders = [];

        if (in_array(Reminder::LATE, $this->selected)) {
            $this->loadLate($nomail);
        }

        if (in_array(Reminder::IMPENDING, $this->selected)) {
            $this->loadImpendings($nomail);
        }

        foreach ($this->toremind as $type => $members) {
            foreach ($members as $member) {
                $reminder = $this->factory->make(Reminder::class, ['preferences' => $this->preferences]);
                $reminder->type = $type;
                $reminder->dest = $member;

                $reminders[] = $reminder;
            }
        }

        return $reminders;
    }
}
