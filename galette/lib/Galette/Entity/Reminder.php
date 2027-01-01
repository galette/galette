<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use Galette\Core\ObjectFactory;
use ArrayObject;
use Safe\DateTime;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\GaletteMail;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Preferences;
use RuntimeException;
use UnderflowException;
use UnexpectedValueException;

/**
 * Reminders
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property-read int      $member_id
 * @property      int      $type
 * @property      Adherent $dest
 * @property      string   $date
 */

class Reminder
{
    public const string TABLE = 'reminders';
    public const string PK = 'reminder_id';

    private int $type;
    private Adherent $dest;
    private string $date;
    private bool $success = false;
    private bool $quota_managed = false;
    /** The only address to send to; every address of the member when null */
    private ?string $only_email = null;
    private bool $nomail;
    private string $comment;
    private string $msg;

    public const int IMPENDING = 1;
    public const int LATE = 2;

    /**
     * Main constructor
     *
     * @param Db                                      $zdb         Database instance
     * @param Preferences                             $preferences Preferences instance
     * @param ObjectFactory                           $factory     Objects factory
     * @param ArrayObject<string,int|string>|int|null $args        Arguments
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Preferences $preferences,
        private readonly ObjectFactory $factory,
        ArrayObject|int|null $args = null
    ) {
        if ($args !== null) {
            if (is_int($args)) {
                $this->load($args);
            } elseif ($args instanceof ArrayObject) {
                $this->loadFromRS($args);
            }
        }
    }

    /**
     * Load a reminder from its id
     *
     * @param int $id Identifier
     */
    private function load(int $id): void
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->limit(1)
                ->where([self::PK => $id]);

            $results = $this->zdb->execute($select);
            $this->loadFromRS(
                $results->current() ?? throw new RuntimeException('Reminder #' . $id . ' does not exist')
            );
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred loading reminder #' . $id);
            throw $e;
        }
    }

    /**
     * Load reminder from a db ResultSet
     *
     * @param ArrayObject<string, int|string> $rs ResultSet
     */
    private function loadFromRS(ArrayObject $rs): void
    {
        try {
            $this->type = (int)$rs->reminder_type;
            $this->dest = $this->factory->make(Adherent::class, ['args' => (int)$rs->reminder_dest]);
            $this->date = $rs->reminder_date;
            $this->success = $rs->reminder_success == 1;
            $this->nomail = $rs->reminder_nomail == 1;
            $this->comment = $rs->reminder_comment;
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__ . ': incorrect ResultSet.');
            throw $e;
        }
    }

    /**
     * Store reminder in database and history
     */
    private function store(): bool
    {
        $now = new DateTime();
        $data = [
            'reminder_type'     => $this->type,
            'reminder_dest'     => $this->dest->id,
            'reminder_date'     => $now->format('Y-m-d'),
            'reminder_success'  => $this->success,
            'reminder_nomail'   => $this->nomail
        ];
        try {
            $insert = $this->zdb->insert(self::TABLE);
            $insert->values($data);

            $add = $this->zdb->execute($insert);
            if ($add->count() <= 0) {
                Analog::log('Reminder not stored!', Analog::ERROR);
                return false;
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, "An error occurred storing reminder:\n" . print_r($data, return: true));
            throw $e;
        }
    }

    /**
     * Did member had an email when reminder was sent?
     */
    public function hasMail(): bool
    {
        return !$this->nomail;
    }

    /**
     * Tell the reminder its sending is already accounted for.
     *
     * Set by the mailing queue, which has checked the quota before draining
     * the reminder rows it is about to send.
     *
     * @param bool $managed Whether the caller handles the quota
     */
    public function setQuotaManaged(bool $managed = true): self
    {
        $this->quota_managed = $managed;
        return $this;
    }

    /**
     * Send the reminder to one address only
     *
     * Set by the mailing queue, which holds one row per address.
     *
     * @param ?string $email Email address, null for every address of the member
     */
    public function setOnlyEmail(?string $email): self
    {
        $this->only_email = $email;
        return $this;
    }

    /**
     * Get addresses the reminder is sent to, with the parent each one belongs to
     *
     * @return array<string, ?int> Parent identifier by email address, null for the address of the member
     */
    private function getRecipients(): array
    {
        $recipients = $this->dest->getEmailRecipients();
        if ($this->only_email === null) {
            return $recipients;
        }
        return array_filter(
            $recipients,
            fn(string $email): bool => mb_strtolower($email) === mb_strtolower((string)$this->only_email),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Send the reminder
     *
     * A member without email address is reminded through its parents: each of them gets its own message.
     *
     * @param Texts   $texts Text object
     * @param History $hist  History
     */
    public function send(Texts $texts, History $hist): bool
    {
        $this->success = false;

        // When late, the number of days expired is required, not the number of days remaining.
        $type_name = 'late';
        $days_remaining = $this->dest->days_remaining + 1;
        if ($this->type === self::IMPENDING) {
            $type_name = 'impending';
            $days_remaining = $this->dest->days_remaining;
        }

        $recipients = $this->hasMail() ? $this->getRecipients() : [];
        if ($recipients !== []) {
            $this->success = true;
            $messages = [];
            foreach ($recipients as $email => $parent_id) {
                $details = sprintf(
                    //TRANS first param is name, second email, third days interval
                    _T('%1$s <%2$s> (%3$s days)'),
                    $this->dest->sname,
                    (string)$email,
                    (string)$days_remaining
                );
                $messages[] = $details;

                //contact details the member does not have are the ones of the parent written to
                $this->dest->setContactParent($parent_id);
                $sent = $this->sendTo((string)$email, $type_name, $texts);
                if (!$sent) {
                    $this->success = false;
                }
                $hist->add($this->getHistoryMessage($type_name, $sent), $details);
            }
            $this->dest->setContactParent(parent_id: null);
            $this->msg = implode(', ', $messages);
        } else {
            $this->nomail = true;
            $str = sprintf(
                //TRANS: parameter is the membership type
                _T('Unable to send %1$s reminder (no email address).'),
                $type_name
            );
            $details = sprintf(
                //TRANS: first parameter is name, second the id, this days interval
                _T('%1$s (#%2$s - %3$s days)'),
                $this->dest->sname,
                (string)$this->dest->id,
                (string)$days_remaining
            );
            $hist->add($str, $details);
            $this->msg = $this->dest->sname;
        }
        //store reminder in database
        $this->store();
        return $this->success;
    }

    /**
     * Send the reminder to an address
     *
     * @param string $email     Email address
     * @param string $type_name Either late or impending
     * @param Texts  $texts     Text object
     */
    private function sendTo(string $email, string $type_name, Texts $texts): bool
    {
        $texts->setMember($this->dest)
            ->setNoContribution();

        $texts->getTexts(
            $type_name . 'duedate',
            $this->dest->language
        );

        $mail = $this->factory->make(GaletteMail::class, ['preferences' => $this->preferences]);
        $mail->setQuotaManaged($this->quota_managed);
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients([$email => $this->dest->sname]);
        $mail->setMessage($texts->getBody());
        return $mail->send() == GaletteMail::MAIL_SENT;
    }

    /**
     * Get what history tells about a sending
     *
     * @param string $type_name Either late or impending
     * @param bool   $sent      Whether the message has been sent
     */
    private function getHistoryMessage(string $type_name, bool $sent): string
    {
        if ($sent) {
            return $type_name == 'late'
                ? _T("Sent reminder email for late membership")
                : _T("Sent reminder email for impending membership");
        }
        return $type_name == 'late'
            ? _T("A problem happened while sending late membership email")
            : _T("A problem happened while sending impending membership email");
    }

    /**
     * Retrieve message
     */
    public function getMessage(): string
    {
        return $this->msg;
    }

    /**
     * Getter
     *
     * @param string $name Property name
     */
    public function __get(string $name): mixed
    {
        return match ($name) {
            'member_id' => $this->dest->id,
            'dest' => $this->dest,
            'type', 'date' => $this->$name,
            'comment' => $this->comment,
            default => throw new \RuntimeException(
                sprintf(
                    'Unable to get property "%s::%s"!',
                    static::class,
                    $name
                )
            ),
        };
    }

    /**
     * Isset
     * Required for twig to access properties via __get
     *
     * @param string $name Property name
     */
    public function __isset(string $name): bool
    {
        return match ($name) {
            'member_id', 'dest', 'type', 'date', 'comment' => true,
            default => false,
        };
    }

    /**
     * Setter
     *
     * @param string $name  Property name
     * @param mixed  $value Property value
     */
    public function __set(string $name, mixed $value): void
    {
        switch ($name) {
            case 'type':
                if (
                    $value === self::IMPENDING
                    || $value === self::LATE
                ) {
                    $this->type = $value;
                } else {
                    throw new UnexpectedValueException(
                        'Unknown type!'
                    );
                }
                break;
            case 'dest':
                if (isset($this->type) && $value instanceof Adherent) {
                    $this->dest = $value;
                    if ($value->getEmails() !== []) {
                        $this->nomail = false;
                    }
                } elseif (!$value instanceof Adherent) {
                    throw new UnexpectedValueException(
                        'Please provide a member object.'
                    );
                } else {
                    throw new UnderflowException(
                        'Please set reminder type first.'
                    );
                }
                break;
            default:
                Analog::log(
                    'Unable to set property ' . $name,
                    Analog::WARNING
                );
                break;
        }
    }
}
