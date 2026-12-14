<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Enums;

use Galette\Core\Authentication;
use Galette\Core\Preferences;
use Galette\Enums\ContactSource;
use Galette\Enums\PasswordStrength;
use Galette\Enums\PublicPageVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Preferences enums tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PublicPageVisibilityTest extends TestCase
{
    /**
     * Stored values, as written in the database
     *
     * @return array<string, array{int, \BackedEnum}>
     */
    public static function storedValuesProvider(): array
    {
        return [
            'Everyone' => [0, PublicPageVisibility::Everyone],
            'UpToDateMembers' => [1, PublicPageVisibility::UpToDateMembers],
            'StaffOnly' => [2, PublicPageVisibility::StaffOnly],
            'Hidden' => [3, PublicPageVisibility::Hidden],
            'Inherit' => [4, PublicPageVisibility::Inherit],
            'Preferences' => [0, ContactSource::Preferences],
            'StaffMember' => [1, ContactSource::StaffMember],
            'StaffMemberMobile' => [2, ContactSource::StaffMemberMobile],
            'None' => [0, PasswordStrength::None],
            'VeryStrong' => [4, PasswordStrength::VeryStrong],
        ];
    }

    /**
     * Stored values are a database and E2E contract, they cannot move
     *
     * @param int         $expected Expected stored value
     * @param \BackedEnum $case     Enum case
     */
    #[DataProvider('storedValuesProvider')]
    public function testStoredValuesAreStable(int $expected, \BackedEnum $case): void
    {
        $this->assertSame($expected, $case->value);
    }

    /**
     * Constants kept for compatibility, and the case replacing each of them
     *
     * @return array<string, array{int, \BackedEnum}>
     */
    public static function deprecatedConstantsProvider(): array
    {
        return [
            'PUBLIC_PAGES_VISIBILITY_PUBLIC' => [Preferences::PUBLIC_PAGES_VISIBILITY_PUBLIC, PublicPageVisibility::Everyone],
            'PUBLIC_PAGES_VISIBILITY_RESTRICTED' => [Preferences::PUBLIC_PAGES_VISIBILITY_RESTRICTED, PublicPageVisibility::UpToDateMembers],
            'PUBLIC_PAGES_VISIBILITY_PRIVATE' => [Preferences::PUBLIC_PAGES_VISIBILITY_PRIVATE, PublicPageVisibility::StaffOnly],
            'PUBLIC_PAGES_VISIBILITY_HIDDEN' => [Preferences::PUBLIC_PAGES_VISIBILITY_HIDDEN, PublicPageVisibility::Hidden],
            'PUBLIC_PAGES_VISIBILITY_INHERIT' => [Preferences::PUBLIC_PAGES_VISIBILITY_INHERIT, PublicPageVisibility::Inherit],
            'POSTAL_ADDRESS_FROM_PREFS' => [Preferences::POSTAL_ADDRESS_FROM_PREFS, ContactSource::Preferences],
            'POSTAL_ADDRESS_FROM_STAFF' => [Preferences::POSTAL_ADDRESS_FROM_STAFF, ContactSource::StaffMember],
            'PHONE_NUMBER_FROM_PREFS' => [Preferences::PHONE_NUMBER_FROM_PREFS, ContactSource::Preferences],
            'PHONE_NUMBER_FROM_STAFF' => [Preferences::PHONE_NUMBER_FROM_STAFF, ContactSource::StaffMember],
            'PHONE_NUMBER_MOBILE_FROM_STAFF' => [Preferences::PHONE_NUMBER_MOBILE_FROM_STAFF, ContactSource::StaffMemberMobile],
            'PWD_NONE' => [Preferences::PWD_NONE, PasswordStrength::None],
            'PWD_WEAK' => [Preferences::PWD_WEAK, PasswordStrength::Weak],
            'PWD_MEDIUM' => [Preferences::PWD_MEDIUM, PasswordStrength::Medium],
            'PWD_STRONG' => [Preferences::PWD_STRONG, PasswordStrength::Strong],
            'PWD_VERY_STRONG' => [Preferences::PWD_VERY_STRONG, PasswordStrength::VeryStrong],
        ];
    }

    /**
     * The constants kept for compatibility still carry the same values
     *
     * @param int         $constant Deprecated constant value
     * @param \BackedEnum $case     Enum case replacing it
     */
    #[DataProvider('deprecatedConstantsProvider')]
    public function testDeprecatedConstantsStillMatch(int $constant, \BackedEnum $case): void
    {
        $this->assertSame($case->value, $constant);
    }

    /**
     * Who sees what
     */
    public function testVisibility(): void
    {
        $anonymous = $this->login(up2date: false, staff: false, admin: false);
        $member = $this->login(up2date: true, staff: false, admin: false);
        $staff = $this->login(up2date: false, staff: true, admin: false);

        $this->assertTrue(PublicPageVisibility::Everyone->isVisibleFor($anonymous));
        $this->assertTrue(PublicPageVisibility::Everyone->isVisibleFor($member));

        $this->assertFalse(PublicPageVisibility::UpToDateMembers->isVisibleFor($anonymous));
        $this->assertTrue(PublicPageVisibility::UpToDateMembers->isVisibleFor($member));
        //staff gets in even with a lapsed membership
        $this->assertTrue(PublicPageVisibility::UpToDateMembers->isVisibleFor($staff));

        $this->assertFalse(PublicPageVisibility::StaffOnly->isVisibleFor($member));
        $this->assertTrue(PublicPageVisibility::StaffOnly->isVisibleFor($staff));

        $this->assertFalse(PublicPageVisibility::Hidden->isVisibleFor($staff));
    }

    /**
     * Inheriting defers to whatever the caller resolves
     */
    public function testInherit(): void
    {
        $login = $this->login(up2date: false, staff: false, admin: false);

        $this->assertTrue(PublicPageVisibility::Inherit->isVisibleFor($login, fn(): bool => true));
        $this->assertFalse(PublicPageVisibility::Inherit->isVisibleFor($login, fn(): bool => false));
        //nothing to defer to: not visible, rather than a crash
        $this->assertFalse(PublicPageVisibility::Inherit->isVisibleFor($login));
    }

    /**
     * A staff member source is anything but the preferences
     */
    public function testContactSource(): void
    {
        $this->assertFalse(ContactSource::Preferences->isStaffMember());
        $this->assertTrue(ContactSource::StaffMember->isStaffMember());
        $this->assertTrue(ContactSource::StaffMemberMobile->isStaffMember());
    }

    /**
     * Strengths compare
     */
    public function testPasswordStrengthOrder(): void
    {
        $this->assertTrue(PasswordStrength::Strong->isAtLeast(PasswordStrength::Weak));
        $this->assertTrue(PasswordStrength::Weak->isAtLeast(PasswordStrength::Weak));
        $this->assertFalse(PasswordStrength::None->isAtLeast(PasswordStrength::Weak));
    }

    /**
     * Build an Authentication stub
     */
    private function login(bool $up2date, bool $staff, bool $admin): Authentication
    {
        //a stub, not a mock: nothing here cares how often it is asked
        $login = $this->createStub(Authentication::class);
        $login->method('isUp2Date')->willReturn($up2date);
        $login->method('isStaff')->willReturn($staff);
        $login->method('isAdmin')->willReturn($admin);

        return $login;
    }
}
