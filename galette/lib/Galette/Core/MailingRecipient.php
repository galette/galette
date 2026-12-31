<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Entity\Adherent;

/**
 * Mailing recipient
 *
 * What a mailing needs to know of a member, kept apart from the member itself:
 * a mailing in progress lives in session, where members cannot go.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class MailingRecipient
{
    /**
     * Default constructor
     *
     * @param int          $id       Member identifier
     * @param string       $name     Member name, as displayed in lists
     * @param string       $fullname Member full name, with title
     * @param string       $email    First address to send to; empty if none
     * @param list<string> $emails   Every address to send to: the ones of the parents for a child without email
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $fullname,
        public string $email,
        public array $emails = []
    ) {
    }

    /**
     * Build a recipient from a member
     *
     * @param Adherent $member Member
     */
    public static function fromMember(Adherent $member): self
    {
        $emails = $member->getEmails();
        return new self(
            id: (int)$member->id,
            name: $member->sname,
            fullname: $member->sfullname,
            email: $emails[0] ?? '',
            emails: $emails
        );
    }

    /**
     * Build a recipient from a member, for one of its addresses only
     *
     * @param Adherent $member Member
     * @param string   $email  Address to send to
     */
    public static function forAddress(Adherent $member, string $email): self
    {
        return new self(
            id: (int)$member->id,
            name: $member->sname,
            fullname: $member->sfullname,
            email: $email,
            emails: [$email]
        );
    }

    /**
     * Get every address of the recipient
     *
     * @return list<string>
     */
    public function getEmails(): array
    {
        $emails = $this->emails !== [] ? $this->emails : [$this->email];
        return array_values(array_filter($emails, static fn(string $email): bool => trim($email) !== ''));
    }

    /**
     * Get addresses of the recipient a message can be sent to
     *
     * @return list<string>
     */
    public function getValidEmails(): array
    {
        return array_values(array_filter($this->getEmails(), GaletteMail::isValidEmail(...)));
    }

    /**
     * Has the recipient a valid email address?
     */
    public function isReachable(): bool
    {
        return $this->getValidEmails() !== [];
    }
}
