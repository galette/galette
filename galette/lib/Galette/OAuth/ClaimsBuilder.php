<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\Db;
use Galette\Core\ObjectFactory;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Entity\Social;
use Galette\Entity\Status;

use function Safe\preg_replace;

/**
 * What other sites learn about a member, according to the scopes they have been given
 *
 * Values do not depend on any language: sites map groups, roles and statuses.
 *
 * An address is only told as verified once the member has confirmed it: any other
 * one could let them get hold of the account of somebody else elsewhere.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ClaimsBuilder
{
    public const array CLAIMS = [
        'sub', 'name', 'given_name', 'family_name', 'preferred_username', 'locale',
        'email', 'email_verified', 'phone_number', 'address', 'groups', 'roles',
        'membership_status', 'membership_up_to_date', 'membership_due_date',
        'birthdate', 'birthplace', 'gender', 'job', 'gpg_id', 'socials'
    ];

    /**
     * Constructor
     *
     * @param Db            $zdb     Database instance
     * @param ObjectFactory $factory Objects factory
     */
    public function __construct(private Db $zdb, private ObjectFactory $factory)
    {
    }

    /**
     * Get data of a member
     *
     * @param int          $id     Member id
     * @param list<string> $scopes Scopes
     *
     * @return ?array<string, mixed> null when the member cannot sign in any more
     */
    public function getClaims(int $id, array $scopes): ?array
    {
        $member = $this->factory->make(Adherent::class);
        if (!$member->load($id) || !$member->isActive()) {
            return null;
        }

        $claims = [];
        foreach ($scopes as $scope) {
            $claims += $this->getScopeClaims($member, $scope);
        }
        $claims = array_filter($claims, static fn(mixed $value): bool => $value !== null && $value !== '');
        return ['sub' => (string)$id] + $claims;
    }

    /**
     * Get data a scope gives
     *
     * @param Adherent $member Member
     * @param string   $scope  Scope
     *
     * @return array<string, mixed> Empty values are not sent, but for lists: an
     *                              empty one tells that there is nothing left
     */
    private function getScopeClaims(Adherent $member, string $scope): array
    {
        return match ($scope) {
            OpenIdProvider::SCOPE_PROFILE => [
                //as people write it: the one of Galette has a title, and the last name first
                'name' => trim($member->surname . ' ' . $member->name) ?: $member->company_name,
                'given_name' => $member->surname,
                'family_name' => $member->name,
                'preferred_username' => $member->login,
                //from fr_FR.utf8 to fr-FR
                'locale' => str_replace('_', '-', preg_replace('/[.@].*$/', '', $member->language))
            ],
            OpenIdProvider::SCOPE_EMAIL => [
                'email' => $member->email,
                'email_verified' => (string)$member->email !== '' ? $member->isEmailVerified() : null
            ],
            OpenIdProvider::SCOPE_PHONE => [
                'phone_number' => (string)$member->gsm !== '' ? $member->gsm : $member->phone
            ],
            OpenIdProvider::SCOPE_ADDRESS => ['address' => $this->getAddress($member)],
            OpenIdProvider::SCOPE_GROUPS => [
                'groups' => array_values(array_map(
                    static fn(Group $group): string => $group->getName() ?? '',
                    $member->getGroups()
                ))
            ],
            OpenIdProvider::SCOPE_ROLES => ['roles' => $this->getRoles($member)],
            OpenIdProvider::SCOPE_MEMBERSHIP => [
                'membership_status' => (string)(new Status($this->zdb))->getLabel($member->status, translated: false),
                'membership_up_to_date' => $member->isUp2Date(),
                'membership_due_date' => $member->rdue_date
            ],
            OpenIdProvider::SCOPE_PERSONAL => [
                'birthdate' => $member->rbirthdate,
                'birthplace' => $member->birth_place,
                'gender' => match ($member->gender) {
                    Adherent::MAN => 'male',
                    Adherent::WOMAN => 'female',
                    default => null
                },
                'job' => $member->job,
                'gpg_id' => $member->gnupgid
            ],
            OpenIdProvider::SCOPE_SOCIALS => [
                'socials' => array_values(array_map(
                    static fn(Social $social): array => ['type' => $social->type, 'url' => $social->url],
                    Social::getListForMember($this->zdb, (int)$member->id)
                ))
            ],
            default => []
        };
    }

    /**
     * Get postal address
     *
     * @param Adherent $member Member
     *
     * @return ?array<string, string>
     */
    private function getAddress(Adherent $member): ?array
    {
        $town = trim($member->getZipcode() . ' ' . $member->getTown());
        $lines = [$member->getAddress(), $town, $member->getRegion(), $member->getCountry()];
        $address = array_filter(
            [
                'formatted' => implode("\n", array_filter($lines, static fn(string $line): bool => $line !== '')),
                'street_address' => $member->getAddress(),
                'locality' => $member->getTown(),
                'region' => $member->getRegion(),
                'postal_code' => $member->getZipcode(),
                'country' => $member->getCountry()
            ],
            static fn(string $value): bool => $value !== ''
        );
        return $address === [] ? null : $address;
    }

    /**
     * Get roles
     *
     * Kept apart from groups: a group named "admin" must not make administrators elsewhere.
     *
     * @param Adherent $member Member
     *
     * @return list<string>
     */
    private function getRoles(Adherent $member): array
    {
        return array_keys(array_filter([
            'admin' => $member->isAdmin(),
            'staff' => $member->isStaff(),
            'groupmanager' => $member->getManagedGroups() !== []
        ]));
    }
}
