<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Filters;

use Galette\Tests\GaletteTestCase;
use Safe\DateTime;

/**
 * Advanced members filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AdvancedMembersList extends GaletteTestCase
{
    /**
     * Test relative date bounds
     */
    public function testRelativeDates(): void
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);

        $filters->due_date_begin = '@today';
        $filters->due_date_end = '@today+30d';

        //expression is kept as is...
        $this->assertSame('@today', $filters->due_date_begin);
        $this->assertSame('@today+30d', $filters->due_date_end);
        //... and resolved for queries
        $today = new DateTime();
        $this->assertSame($today->format('Y-m-d'), $filters->getResolvedDate('due_date_begin', $this->preferences));
        $this->assertSame(
            $today->modify('+30 days')->format('Y-m-d'),
            $filters->getResolvedDate('due_date_end', $this->preferences)
        );
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));

        //setting only checks the form: an invalid expression is kept, but cannot be resolved...
        $filters->birth_date_end = '@tomorrow';
        $this->assertSame('@tomorrow', $filters->birth_date_end);
        $this->assertNull($filters->getResolvedDate('birth_date_end', $this->preferences));
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to resolve date `@tomorrow`');

        //... then dropped and reported on validation
        $this->assertSame(
            ['Birth date: invalid date "@tomorrow"'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertNull($filters->birth_date_end);
        $this->assertNull($filters->getResolvedDate('birth_date_end', $this->preferences));
        $this->assertSame('@today', $filters->due_date_begin);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Invalid relative date `@tomorrow` for Birth date');

        //regular dates still work
        $filters->creation_date_begin = '2024-03-15';
        $this->assertSame('2024-03-15', $filters->getResolvedDate('creation_date_begin', $this->preferences));
        $this->assertNull($filters->getResolvedDate('creation_date_end', $this->preferences));

        //only date bounds can be resolved
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"filter_str" is not a date bound of Galette\\Filters\\AdvancedMembersList');
        $filters->getResolvedDate('filter_str', $this->preferences);
    }

    /**
     * Test membership period anchors are reported when unavailable
     */
    public function testUnavailablePeriod(): void
    {
        $this->setRawPreference('pref_beg_membership', '');
        $this->setRawPreference('pref_membership_ext', 12);

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_begin_date_begin = '@period_start';
        $this->assertSame(
            ['Contribution begin date: "start of the membership period" is not available'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertNull($filters->contrib_begin_date_begin);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to resolve `@period_start`');

        //available once memberships share a beginning date
        $this->setRawPreference('pref_beg_membership', '01/01');
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_begin_date_begin = '@period_start';
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));
        $this->assertSame('@period_start', $filters->contrib_begin_date_begin);
        $this->assertSame(
            (new DateTime())->format('Y') . '-01-01',
            $filters->getResolvedDate('contrib_begin_date_begin', $this->preferences)
        );
    }

    /**
     * Test relative date in free search
     */
    public function testFreeSearchRelativeDate(): void
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->free_search = [
            'idx' => 1,
            'field' => 'ddn_adh',
            'type' => \Galette\DynamicFields\DynamicField::DATE,
            'search' => '@today-18y',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_BEFORE
        ];
        $free_search = $filters->getSearchParameters()['free_search'];
        $this->assertIsArray($free_search);
        $this->assertSame('@today-18y', $free_search[1]['search']);
        $this->assertSame(
            (new DateTime())->modify('-18 years')->format('Y-m-d'),
            $filters->resolveDate($free_search[1]['search'], $this->preferences)
        );
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));

        //invalid one is not kept
        $filters->free_search = [
            'idx' => 2,
            'field' => 'ddn_adh',
            'type' => \Galette\DynamicFields\DynamicField::DATE,
            'search' => '@yesterday',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_BEFORE
        ];
        $this->assertArrayHasKey(2, $filters->free_search);
        $this->assertSame(
            ['ddn_adh: invalid date "@yesterday"'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertArrayNotHasKey(2, $filters->free_search);
        $this->assertArrayHasKey(1, $filters->free_search);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Invalid relative date `@yesterday` for ddn_adh');
    }

    /**
     * Test saved parameters are language neutral
     */
    public function testSearchParameters(): void
    {
        $this->i18n->changeLanguage('fr_FR');

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->creation_date_begin = '15/03/2024';
        $filters->due_date_end = '@today+1m';

        //displayed in user language...
        $this->assertSame('15/03/2024', $filters->creation_date_begin);

        //... but saved in ISO format
        $parameters = $filters->getSearchParameters();
        $this->assertSame('2024-03-15', $parameters['creation_date_begin']);
        $this->assertSame('@today+1m', $parameters['due_date_end']);
        $this->assertNull($parameters['birth_date_begin']);

        //ISO format is accepted whatever the language
        $replayed = new \Galette\Filters\AdvancedMembersList($this->preferences);
        foreach ($parameters as $key => $value) {
            $replayed->$key = $value;
        }
        $this->assertSame('2024-03-15', $replayed->getResolvedDate('creation_date_begin', $this->preferences));
        $this->assertSame('@today+1m', $replayed->due_date_end);

        $this->i18n->changeLanguage('en_US');
    }

    /**
     * Test groups as stored in saved searches
     */
    public function testSavedGroups(): void
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Relative dates group');
        $this->assertTrue($group->store());
        $gid = $group->getId();

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        //shape sent by the form
        $filters->groups_search = ['idx' => 0, 'group' => (string)$gid];
        $saved = $filters->groups_search;
        $this->assertSame([0 => ['group' => (string)$gid]], $saved);

        //shape stored in saved searches, with a removed group
        $replayed = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $replayed->groups_search = $saved + [1 => ['group' => '999999']];
        $this->assertSame(
            ['group #999999 no longer exists'],
            $replayed->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertSame([0 => ['group' => (string)$gid]], $replayed->groups_search);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Group #999999 does not exists!');

        $this->assertTrue($group->remove());
    }

    /**
     * Test removed references are reported
     */
    public function testDiscarded(): void
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->status = [999];
        $filters->contributions_types = [999];
        $filters->payments_types = [999];
        $filters->group_filter = 999999;
        $filters->free_search = [
            'idx' => 1,
            'field' => 'dyn_999',
            'type' => \Galette\DynamicFields\DynamicField::LINE,
            'search' => 'value',
            'log_op' => $filters::OP_AND,
            'qry_op' => $filters::OP_EQUALS
        ];
        $filters->contrib_dynamic = [999 => 'value'];

        //nothing is checked against the database when setting
        $this->assertSame([999], $filters->status);
        $this->assertSame(999999, $filters->group_filter);

        $this->assertSame(
            [
                'group #999999 no longer exists',
                'status #999 no longer exists',
                'contribution type #999 no longer exists',
                'payment type #999 no longer exists',
                'dynamic field #999 no longer exists',
                'dynamic field #999 no longer exists',
            ],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertSame([], $filters->status);
        $this->assertSame([], $filters->contributions_types);
        $this->assertSame([], $filters->payments_types);
        $this->assertNull($filters->group_filter);
        //a second pass has nothing left to report
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));
        $this->assertArrayNotHasKey(1, $filters->getSearchParameters()['free_search']);
        $this->assertSame([], $filters->contrib_dynamic);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Status #999 does not exists!');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Contribution type #999 does not exists!');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Payment type #999 does not exists!');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Group #999999 does not exists!');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Dynamic field dyn_999 does not exists!');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Contribution dynamic field #999 does not exists!');
    }

    /**
     * Test reinit resets every date
     */
    public function testReinit(): void
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_end_date_end = '2025-12-31';
        $this->assertSame('2025-12-31', $filters->getResolvedDate('contrib_end_date_end', $this->preferences));
        $filters->reinit();
        $this->assertNull($filters->contrib_end_date_end);
    }
}
