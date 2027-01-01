<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\Picture;
use Galette\Enums\PublicPageVisibility;
use Galette\Entity\Adherent;
use Galette\Tests\GaletteRoutingTestCase;
use Galette\Util\FakeData;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\file_get_contents;

/**
 * Images controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ImagesControllerTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261224101500;

    /**
     * Members, along with the galleries their picture is available from
     *
     * @return array<string, array{array<string, bool|int>, bool, bool}>
     */
    public static function galleriesProvider(): array
    {
        return [
            'up to date' => [['bool_exempt_adh' => true], true, false],
            'not up to date' => [[], false, false],
            'inactive' => [['bool_exempt_adh' => true, 'activite_adh' => false], false, false],
            'staff, not up to date' => [['id_statut' => 1], false, true],
            'refused' => [['bool_exempt_adh' => true, 'bool_display_info' => false, 'id_statut' => 1], false, false],
        ];
    }

    /**
     * Visitors get pictures of the members public galleries display, and no other
     *
     * @param array<string, bool|int> $data    Member data
     * @param bool                    $members Available from members gallery
     * @param bool                    $staff   Available from staff gallery
     */
    #[DataProvider('galleriesProvider')]
    public function testPhotoFollowsGalleries(array $data, bool $members, bool $staff): void
    {
        $member = $this->createMember($data + $this->dataAdherentOne());
        $this->assertTrue((new FakeData())->addPhoto($member));
        $photo = file_get_contents((new Picture($member->id))->getPath());

        $public = PublicPageVisibility::Everyone->value;
        $private = PublicPageVisibility::StaffOnly->value;
        $this->assertSame(
            [false, $members, $staff],
            [
                $this->isPhotoSent(member: $member, photo: $photo, members: $private, staff: $private),
                $this->isPhotoSent(member: $member, photo: $photo, members: $public, staff: $private),
                $this->isPhotoSent(member: $member, photo: $photo, members: $private, staff: $public),
            ]
        );

        $this->assertTrue((new Picture($member->id))->delete());
    }

    /**
     * Parents see the picture of their child, even when they can only see it; other members do not
     */
    public function testPhotoOfChild(): void
    {
        $parent = $this->getMemberOne();
        $this->getMemberTwo();
        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'           => 'Doe',
            'prenom_adh'        => 'Johny',
            'parents'           => [$parent->id],
            'parents_rights'    => [$parent->id => '0'],
            'fingerprint'       => 'FAKER' . $this->seed
        ]);
        $this->assertSame([$parent->id => false], $child->getParentsRights());
        $this->assertTrue((new FakeData())->addPhoto($child));
        $photo = file_get_contents((new Picture($child->id))->getPath());
        $this->login->logOut();
        $private = PublicPageVisibility::StaffOnly->value;

        try {
            $this->assertFalse($this->isPhotoSent(member: $child, photo: $photo, members: $private, staff: $private));

            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($child->canEdit($this->login));
            $this->assertTrue($this->isPhotoSent(member: $child, photo: $photo, members: $private, staff: $private));
            $this->login->logOut();

            $mdata = $this->dataAdherentTwo();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($this->isPhotoSent(member: $child, photo: $photo, members: $private, staff: $private));
            $this->login->logOut();
        } finally {
            $this->assertTrue((new Picture($child->id))->delete());
        }
    }

    /**
     * Is member picture sent, rather than the default one?
     *
     * @param Adherent $member  Member
     * @param string   $photo   Expected contents
     * @param int      $members Members gallery visibility
     * @param int      $staff   Staff gallery visibility
     */
    private function isPhotoSent(Adherent $member, string $photo, int $members, int $staff): bool
    {
        $previous_members = $this->preferences->pref_publicpages_visibility_membersgallery;
        $previous_staff = $this->preferences->pref_publicpages_visibility_staffgallery;
        $this->preferences->pref_publicpages_visibility_membersgallery = $members;
        $this->preferences->pref_publicpages_visibility_staffgallery = $staff;

        try {
            $response = $this->app->handle($this->createRequest('photo', ['id' => (string)$member->id]));
            return $photo === (string)$response->getBody();
        } finally {
            $this->preferences->pref_publicpages_visibility_membersgallery = $previous_members;
            $this->preferences->pref_publicpages_visibility_staffgallery = $previous_staff;
        }
    }
}
