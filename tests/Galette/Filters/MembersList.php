<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Filters;

use Analog\Analog;
use Galette\Core\Pagination;
use Galette\Repository\Members;
use Galette\Tests\GaletteTestCase;

/**
 * Members filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MembersList extends GaletteTestCase
{
    /**
     * Defaults are read from preferences once, when the filter is built
     */
    public function testPreferencesDefaults(): void
    {
        $this->setRawPreference('pref_numrows', 50);
        $this->setRawPreference('pref_filter_account', Members::ACTIVE_ACCOUNT);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $this->assertSame(50, $filters->show);
        $this->assertSame(Members::ACTIVE_ACCOUNT, $filters->filter_account);

        //a stored filter holds values only, never the preferences service
        $stored = serialize($filters);
        $this->assertStringNotContainsString('Preferences', $stored);

        $this->setRawPreference('pref_numrows', 10);
        $this->setRawPreference('pref_filter_account', Members::INACTIVE_ACCOUNT);

        //reinit() goes back to the values the filter has been built with...
        $restored = unserialize($stored);
        $this->assertInstanceOf(\Galette\Filters\MembersList::class, $restored);
        $restored->show = 100;
        $restored->filter_account = Members::ALL_ACCOUNTS;
        $restored->reinit();
        $this->assertSame(50, $restored->show);
        $this->assertSame(Members::ACTIVE_ACCOUNT, $restored->filter_account);

        //... a new one reads current preferences
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $this->assertSame(10, $filters->show);
        $this->assertSame(Members::INACTIVE_ACCOUNT, $filters->filter_account);

        //advanced filter keeps the criteria of the simple one
        $filters->show = 20;
        $filters->filter_str = 'doe';
        $filters->setCounter(42);
        $filters->setCounter(42);
        $advanced = new \Galette\Filters\AdvancedMembersList($this->preferences, $filters);
        $this->assertSame(20, $advanced->show);
        $this->assertSame('doe', $advanced->filter_str);
        $advanced->reinit();
        $this->assertSame(10, $advanced->show);
        $this->assertSame(Members::INACTIVE_ACCOUNT, $advanced->filter_account);
    }

    /**
     * A filter stored before defaults were kept falls back on installation values
     */
    public function testStoredWithoutDefaults(): void
    {
        $class = \Galette\Filters\MembersList::class;
        $properties = [
            "\0" . Pagination::class . "\0show" => 'i:100;',
            //no longer exists
            "\0" . $class . "\0discarded" => 'a:1:{i:0;s:4:"gone";}',
        ];
        $stored = sprintf('O:%d:"%s":%d:{', strlen($class), $class, count($properties));
        foreach ($properties as $name => $value) {
            $stored .= sprintf('s:%d:"%s";%s', strlen($name), $name, $value);
        }
        $stored .= '}';

        $filters = unserialize($stored);
        $this->assertInstanceOf($class, $filters);
        $this->assertSame(100, $filters->show);
        $this->assertFalse(property_exists($filters, 'discarded'));

        $filters->reinit();
        $this->assertSame(Pagination::FALLBACK_SHOW, $filters->show);
        $this->assertSame(\Galette\Filters\MembersList::FALLBACK_FILTER_ACCOUNT, $filters->filter_account);
        $this->expectLogEntry(Analog::WARNING, 'No default number of records per page');
        $this->expectLogEntry(Analog::WARNING, 'No default accounts filter');

        //installation values are the ones of the preferences schema
        $defaults = \Galette\Core\PreferencesSchema::getDefaults();
        $this->assertSame($defaults['pref_numrows'], Pagination::FALLBACK_SHOW);
        $this->assertSame($defaults['pref_filter_account'], \Galette\Filters\MembersList::FALLBACK_FILTER_ACCOUNT);
    }

    /**
     * A child class that does not call the parent constructor still works
     */
    public function testChildWithoutParentConstructor(): void
    {
        $filters = new class extends Pagination {
            /**
             * As plugins filters used to be written
             */
            public function __construct()
            {
                $this->reinit();
            }

            /**
             * Returns the field we want to default set order to
             */
            protected function getDefaultOrder(): int
            {
                return 0;
            }
        };

        $this->assertSame(Pagination::FALLBACK_SHOW, $filters->show);
        $this->expectLogEntry(Analog::WARNING, 'No default number of records per page');
    }

    /**
     * Setting a group only checks the form, validation checks it exists
     */
    public function testValidate(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Members filter group');
        $this->assertTrue($group->store());
        $gid = $group->getId();

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->group_filter = $gid;
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));
        $this->assertSame($gid, $filters->group_filter);

        $filters->group_filter = Members::GROUP_NONE;
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));
        $this->assertSame(Members::GROUP_NONE, $filters->group_filter);

        $filters->group_filter = 999999;
        $this->assertSame(999999, $filters->group_filter);
        $this->assertSame(
            ['group #999999 no longer exists'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertNull($filters->group_filter);
        $this->expectLogEntry(Analog::WARNING, 'Group #999999 does not exists!');

        $this->assertTrue($group->remove());
    }

    /**
     * Test the selected members are reduced to positive integers
     */
    public function testSelectedSanitized(): void
    {
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $this->assertSame([], $filters->selected);

        $filters->selected = [1, 2, 3];
        $this->assertSame([1, 2, 3], $filters->selected);

        //a posted selection is reduced to positive integers; crafted array
        //elements, duplicates and non-positive ids are dropped so nothing but
        //identifiers can reach a query
        $filters->selected = ['2', 0, -1, ['(SELECT 1)' => 'literal'], 2, 3]; //@phpstan-ignore assign.propertyType
        $this->assertSame([2, 3], $filters->selected);

        //a non-array value is refused and the previous selection kept
        $filters->selected = 'not-an-array'; //@phpstan-ignore assign.propertyType
        $this->assertSame([2, 3], $filters->selected);
        $this->expectLogEntry(
            Analog::WARNING,
            '[MembersList] Value for property `selected` should be an array (string given)'
        );
    }

    /**
     * Test whether the list is filtered
     */
    public function testHasFilters(): void
    {
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $this->assertFalse($filters->hasFilters());

        $filters->selected = [1, 2];
        $filters->filter_str = '';
        $this->assertFalse($filters->hasFilters());

        $filters->filter_str = 'zzz';
        $this->assertTrue($filters->hasFilters());
    }
}
