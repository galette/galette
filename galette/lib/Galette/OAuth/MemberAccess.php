<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\GaletteMail;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\Entity\OAuthClient;

/**
 * Who can use an application
 *
 * Checked when the member signs in, and again each time the application renews
 * its access or reads who the member is.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class MemberAccess
{
    /**
     * Constructor
     *
     * @param ObjectFactory $factory Objects factory
     */
    public function __construct(private ObjectFactory $factory)
    {
    }

    /**
     * Can a member use an application?
     *
     * @param OAuthClient $client Application
     * @param int         $id_adh Member id
     */
    public function isAllowed(OAuthClient $client, int $id_adh): bool
    {
        $member = $this->factory->make(Adherent::class);
        if (!$member->load($id_adh) || !$member->isActive()) {
            return false;
        }
        return match ($client->getAccessLevel()) {
            OAuthClient::ACCESS_ACTIVE => true,
            OAuthClient::ACCESS_UP_TO_DATE => $member->isUp2Date(),
            OAuthClient::ACCESS_STAFF => $member->isAdmin() || $member->isStaff(),
            OAuthClient::ACCESS_MANAGERS => $member->isAdmin()
                || $member->isStaff()
                || $member->getManagedGroups() !== [],
            default => false
        };
    }

    /**
     * Does an application ask for the email address of a member who has none?
     *
     * Most sites refuse such a member, without telling why. Checked before the
     * access is given only: the ones already given are kept.
     *
     * @param list<string> $scopes Requested scopes
     * @param int          $id_adh Member id
     */
    public function lacksEmail(array $scopes, int $id_adh): bool
    {
        if (!in_array(OpenIdProvider::SCOPE_EMAIL, $scopes, strict: true)) {
            return false;
        }
        $member = $this->factory->make(Adherent::class);
        return !$member->load($id_adh) || !GaletteMail::isValidEmail((string)$member->email);
    }

    /**
     * Name each level, for administrators
     *
     * @return array<string, string>
     */
    public static function describeLevels(): array
    {
        return [
            OAuthClient::ACCESS_ACTIVE => _T('All active members'),
            OAuthClient::ACCESS_UP_TO_DATE => _T('Members whose dues are up to date'),
            OAuthClient::ACCESS_MANAGERS => _T('Groups managers, staff members and administrators'),
            OAuthClient::ACCESS_STAFF => _T('Staff members and administrators')
        ];
    }
}
