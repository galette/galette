<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\Picture;
use Galette\Core\PictureSize;
use Galette\Enums\PublicPageVisibility;
use Galette\Entity\Adherent;
use Galette\Tests\GaletteRoutingTestCase;
use Galette\Util\FakeData;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\file_get_contents;
use function Safe\getimagesizefromstring;
use function Safe\mkdir;
use function Safe\rmdir;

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
        $photo = file_get_contents((new Picture($member->id))->getPath(PictureSize::Thumb));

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
        $photo = file_get_contents((new Picture($child->id))->getPath(PictureSize::Thumb));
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
     * Sizes a picture can be asked at, along with the width its owner and gallery visitors get
     *
     * @return array<string, array{?string, int, int}>
     */
    public static function sizesProvider(): array
    {
        return [
            'default' => [null, 200, 200],
            'thumb' => ['thumb', 200, 200],
            'thumb2x' => ['thumb2x', 400, 400],
            //stored picture is not handed to gallery visitors
            'full' => ['full', 800, 400],
        ];
    }

    /**
     * Pictures are sent at the size that is asked for
     *
     * @param ?string $size          Asked size
     * @param int     $owner_width   Width of the picture its owner gets
     * @param int     $visitor_width Width of the picture gallery visitors get
     */
    #[DataProvider('sizesProvider')]
    public function testPhotoSizes(?string $size, int $owner_width, int $visitor_width): void
    {
        $mdata = $this->dataAdherentOne();
        $member = $this->createMember(['bool_exempt_adh' => true] + $mdata);
        //800x400
        $this->assertTrue((new FakeData())->addPhoto($member));
        $args = ['id' => (string)$member->id] + ($size === null ? [] : ['size' => $size]);

        $previous = $this->preferences->pref_publicpages_visibility_membersgallery;
        $this->preferences->pref_publicpages_visibility_membersgallery = PublicPageVisibility::Everyone->value;
        try {
            $response = $this->app->handle($this->createRequest('photo', $args));
            $this->assertSame(['image/jpeg'], $response->getHeader('Content-Type'));
            $this->assertSame($visitor_width, getimagesizefromstring((string)$response->getBody())[0]);

            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $response = $this->app->handle($this->createRequest('photo', $args));
            $this->assertSame($owner_width, getimagesizefromstring((string)$response->getBody())[0]);
            $this->login->logOut();
        } finally {
            $this->preferences->pref_publicpages_visibility_membersgallery = $previous;
            $this->assertTrue((new Picture($member->id))->delete());
        }
    }

    /**
     * Gallery visitors never get the stored picture, even when its smaller version cannot be made
     */
    public function testStoredPhotoIsKeptFromVisitors(): void
    {
        $mdata = $this->dataAdherentOne();
        $member = $this->createMember(['bool_exempt_adh' => true] + $mdata);
        //800x400
        $this->assertTrue((new FakeData())->addPhoto($member));
        $picture = new Picture($member->id);
        $stored = file_get_contents($picture->getPath());
        $default = file_get_contents((new Picture())->getPath());
        $args = ['id' => (string)$member->id, 'size' => 'thumb2x'];

        //a directory is in the way of the smaller version
        $blocker = dirname($picture->getPath()) . '/thumbs/' . $member->id . '_400.jpg';
        mkdir($blocker, 0o755, recursive: true);

        $previous = $this->preferences->pref_publicpages_visibility_membersgallery;
        $this->preferences->pref_publicpages_visibility_membersgallery = PublicPageVisibility::Everyone->value;
        try {
            $response = $this->app->handle($this->createRequest('photo', $args));
            $this->assertSame($default, (string)$response->getBody());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to make a smaller version of');

            //smaller pictures are still sent
            $response = $this->app->handle($this->createRequest('photo', ['id' => (string)$member->id]));
            $this->assertSame(200, getimagesizefromstring((string)$response->getBody())[0]);

            //members who can see the stored picture get it
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $response = $this->app->handle($this->createRequest('photo', $args));
            $this->assertSame($stored, (string)$response->getBody());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to make a smaller version of');
            $this->login->logOut();
        } finally {
            $this->preferences->pref_publicpages_visibility_membersgallery = $previous;
            rmdir($blocker);
            $this->assertTrue((new Picture($member->id))->delete());
        }
    }

    /**
     * Logos are sent whatever the size that is asked for
     */
    public function testLogoSizes(): void
    {
        foreach (['logo', 'printLogo'] as $route) {
            $expected = (string)$this->app->handle($this->createRequest($route))->getBody();
            $this->assertGreaterThan(0, getimagesizefromstring($expected)[0]);
            foreach (['thumb', 'thumb2x', 'full'] as $size) {
                $response = $this->app->handle($this->createRequest($route, ['size' => $size]));
                $this->assertSame(200, $response->getStatusCode());
                $this->assertSame($expected, (string)$response->getBody(), $route . ' ' . $size);
            }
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
