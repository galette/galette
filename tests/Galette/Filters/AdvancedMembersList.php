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
    use \Galette\Tests\DynamicFieldsHelper;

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
     * Test membership period and first membership bounds
     */
    public function testMembershipPeriodBounds(): void
    {
        $this->setRawPreference('pref_beg_membership', '01/09');
        $this->i18n->changeLanguage('fr_FR');

        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->membership_period_begin = '@period_start';
        $filters->membership_period_end = '@period_end';
        $filters->first_membership_date_begin = '01/09/2016';
        $filters->first_membership_date_end = '@today-1y';
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));

        //not a contributions criteria: there is no need to join them
        $this->assertFalse($filters->withinContributions());

        $start = $this->preferences->getMembershipPeriodStart();
        $this->assertNotNull($start);
        $this->assertSame('@period_start', $filters->membership_period_begin);
        $this->assertSame(
            $start->format('Y-m-d'),
            $filters->getResolvedDate('membership_period_begin', $this->preferences)
        );
        $this->assertSame(
            $start->modify('+1 year -1 day')->format('Y-m-d'),
            $filters->getResolvedDate('membership_period_end', $this->preferences)
        );
        $this->assertSame('01/09/2016', $filters->first_membership_date_begin);
        $this->assertSame('2016-09-01', $filters->getResolvedDate('first_membership_date_begin', $this->preferences));
        $this->assertSame(
            (new DateTime())->modify('-1 year')->format('Y-m-d'),
            $filters->getResolvedDate('first_membership_date_end', $this->preferences)
        );

        //saved in a language neutral way, and replayed
        $parameters = $filters->getSearchParameters();
        $this->assertSame('@period_start', $parameters['membership_period_begin']);
        $this->assertSame('@period_end', $parameters['membership_period_end']);
        $this->assertSame('2016-09-01', $parameters['first_membership_date_begin']);
        $this->assertSame('@today-1y', $parameters['first_membership_date_end']);

        $replayed = new \Galette\Filters\AdvancedMembersList($this->preferences);
        foreach ($parameters as $key => $value) {
            $replayed->$key = $value;
        }
        foreach (['membership_period_begin', 'membership_period_end', 'first_membership_date_begin'] as $bound) {
            $this->assertSame(
                $filters->getResolvedDate($bound, $this->preferences),
                $replayed->getResolvedDate($bound, $this->preferences)
            );
        }
        $this->assertSame('@today-1y', $replayed->first_membership_date_end);

        //invalid relative date is dropped on validation, and reported with the field label
        $filters->membership_period_end = '@tomorrow';
        $discarded = $filters->validate($this->zdb, $this->preferences, $this->login);
        $this->assertCount(1, $discarded);
        $this->assertStringContainsString('@tomorrow', $discarded[0]);
        $this->assertNull($filters->membership_period_end);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Invalid relative date `@tomorrow`');

        $filters->reinit();
        $this->assertNull($filters->membership_period_begin);
        $this->assertNull($filters->membership_period_end);
        $this->assertNull($filters->first_membership_date_begin);
        $this->assertNull($filters->first_membership_date_end);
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
     * Test dynamic contributions fields dates
     */
    public function testContribDynamicDates(): void
    {
        $date_id = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::DATE,
            'Contribution date field',
            ['form_name' => 'contrib']
        );
        $line_id = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Contribution line field',
            ['form_name' => 'contrib']
        );

        $cases = [
            '2025-01-31' => [[], '2025-01-31'],
            '@today' => [[], '@today'],
            'not a date' => [['Contribution date field: invalid date "not a date"'], null],
            '@tomorrow' => [['Contribution date field: invalid date "@tomorrow"'], null],
        ];
        foreach ($cases as $value => [$discarded, $kept]) {
            $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
            $filters->contrib_dynamic = [$date_id => $value, $line_id => 'not a date'];
            $this->assertSame($discarded, $filters->validate($this->zdb, $this->preferences, $this->login));

            $expected = [$date_id => $kept, $line_id => 'not a date'];
            if ($kept === null) {
                unset($expected[$date_id]);
            }
            $this->assertSame($expected, $filters->contrib_dynamic);
        }

        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Incorrect date format for Contribution date field! was: not a date'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Invalid relative date `@tomorrow` for Contribution date field'
        );
    }

    /**
     * Test only a multiple choice may receive an array as search value
     */
    public function testDynamicContributionArraySanitized(): void
    {
        $choice_id = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::CHOICE,
            'Contribution choice field',
            ['form_name' => 'contrib', 'fixed_values' => "one\ntwo\nthree"]
        );
        $date_id = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::DATE,
            'Contribution date field',
            ['form_name' => 'contrib']
        );
        $line_id = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Contribution line field',
            ['form_name' => 'contrib']
        );

        //a multiple choice legitimately posts an array: only scalar options are
        //kept, a crafted array element cannot reach the query
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->{'cdsc_' . $choice_id} = ['0', '2', ['(SELECT 1)' => 'literal']];
        $this->assertSame([$choice_id => ['0', '2']], $filters->contrib_dynamic);
        $this->assertSame([], $filters->validate($this->zdb, $this->preferences, $this->login));
        $this->assertSame([$choice_id => ['0', '2']], $filters->contrib_dynamic);

        //other fields never post an array: a forged one is discarded, so it
        //cannot break the advanced search page later
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->{'cds_' . $date_id} = ['2026-01-01'];
        $filters->{'cds_' . $line_id} = ['text'];
        $filters->validate($this->zdb, $this->preferences, $this->login);
        $this->assertSame([], $filters->contrib_dynamic);

        //same through the array shape stored in saved searches
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->contrib_dynamic = [
            $choice_id => ['0', ['(SELECT 1)' => 'literal']],
            $date_id   => ['2026-01-01'],
            $line_id   => 'text'
        ];
        $filters->validate($this->zdb, $this->preferences, $this->login);
        $this->assertSame([$choice_id => ['0'], $line_id => 'text'], $filters->contrib_dynamic);
    }

    /**
     * Test groups criteria get a placeholder row back once all have been discarded
     */
    public function testGroupsPlaceholder(): void
    {
        $filters = new \Galette\Filters\AdvancedMembersList($this->preferences);
        $filters->groups_search = ['idx' => 0, 'group' => '999999'];
        $this->assertSame(
            ['group #999999 no longer exists'],
            $filters->validate($this->zdb, $this->preferences, $this->login)
        );
        $this->assertSame(['empty' => ['group' => '']], $filters->groups_search);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Group #999999 does not exists!');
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
