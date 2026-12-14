<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Preferences;

use ArrayObject;
use Galette\Core\Db;
use Galette\Entity\Adherent;
use Galette\Entity\Status;
use Galette\Entity\Title;
use Galette\Enums\ContactSource;

use function Safe\preg_replace;

/**
 * How the association presents itself
 *
 * A postal address and a phone number, each of which the administrator may
 * either type in the preferences or borrow from a staff member. That second
 * case is why reading them needs the database, which is the whole reason they
 * do not belong among plain preference accessors. The staff member is read
 * from the database rather than built: preferences are built without the
 * services a member needs.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Identity
{
    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Get the association postal address
     *
     * @param array<string, mixed> $prefs Stored preference values
     */
    public function getPostalAddress(array $prefs): string
    {
        $regs = [
            '/%name/',
            '/%complement/',
            '/%address/',
            '/%zip/',
            '/%town/',
            '/%country/',
        ];

        //an unreadable source falls back on the preferences: reading from a
        //staff member nobody designated would hand out an arbitrary address
        $source = ContactSource::tryFrom((int)$prefs['pref_postal_address']);

        if ($source === null || !$source->isStaffMember()) {
            $_address = $prefs['pref_adresse'];
            if ($prefs['pref_adresse2']) {
                $_address .= "\n" . $prefs['pref_adresse2'];
            }
            $_country = $prefs['pref_pays'] != '' ? '- ' . $prefs['pref_pays'] : '';
            $replacements = [
                $prefs['pref_nom'],
                "\n",
                $_address,
                $prefs['pref_cp'],
                $prefs['pref_ville'],
                $_country
            ];
        } else {
            //get selected staff member address
            $adh = $this->getStaffMember((int)$prefs['pref_postal_staff_member']);
            $title = $adh?->titre_adh !== null ? new Title($this->zdb, (int)$adh->titre_adh) : false;
            $_complement = sprintf(
                //TRANS: first parameter is name, second is status
                _T('%1$s association\'s %2$s'),
                $prefs['pref_nom'],
                $adh !== null ? (new Status($this->zdb))->getLabel((int)$adh->id_statut) : '',
            ) . "\n";
            $_country = (string)($adh->pays_adh ?? '');
            $_country = $_country != '' ? '- ' . $_country : '';

            $replacements = [
                Adherent::getNameWithCase($adh->nom_adh ?? '', $adh->prenom_adh ?? '', $title) . "\n",
                $_complement,
                $adh->adresse_adh ?? '',
                $adh->cp_adh ?? '',
                $adh->ville_adh ?? '',
                $_country
            ];
        }

        return preg_replace(
            $regs,
            $replacements,
            "%name%complement%address\n%zip %town %country"
        );
    }

    /**
     * Get the association phone number
     *
     * @param array<string, mixed> $prefs Stored preference values
     */
    public function getPhoneNumber(array $prefs): string
    {
        $source = ContactSource::tryFrom((int)$prefs['pref_org_phone']);

        if ($source === null || !$source->isStaffMember()) {
            return $prefs['pref_org_phone_number'] ?? '';
        }

        //get selected staff phone number
        $adh = $this->getStaffMember((int)$prefs['pref_org_phone_staff_member']);

        return ($source === ContactSource::StaffMemberMobile ? $adh?->gsm_adh : $adh?->tel_adh) ?? '';
    }

    /**
     * Read the staff member the association borrows its contact from
     *
     * @param int $id Member identifier
     *
     * @return ?ArrayObject<string, mixed> Null when the member does not exist
     */
    private function getStaffMember(int $id): ?ArrayObject
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->where([Adherent::PK => $id]);
        $row = $this->zdb->execute($select)->current();
        return $row instanceof ArrayObject ? $row : null;
    }
}
