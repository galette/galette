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
     * @param int    $id       Member identifier
     * @param string $name     Member name, as displayed in lists
     * @param string $fullname Member full name, with title
     * @param string $email    Address to send to, the parent one for a child without email; empty if none
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $fullname,
        public string $email
    ) {
    }

    /**
     * Build a recipient from a member
     *
     * @param Adherent $member Member
     */
    public static function fromMember(Adherent $member): self
    {
        return new self(
            id: (int)$member->id,
            name: $member->sname,
            fullname: $member->sfullname,
            email: $member->getEmail()
        );
    }

    /**
     * Has the recipient a valid email address?
     */
    public function isReachable(): bool
    {
        return trim($this->email) !== '' && GaletteMail::isValidEmail($this->email);
    }
}
