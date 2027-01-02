<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Access\Role;
use Galette\Access\Roles;
use Galette\Console\Command\SeedFixtures as SeedFixturesCommand;
use Galette\Core\MailingHistory;
use Galette\DynamicFields\DynamicField;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\Group;
use Galette\Entity\Social;
use Galette\Entity\Title;
use Galette\Entity\Transaction;
use Galette\Fixtures\DemoDataset;
use Galette\Fixtures\Dataset;
use Galette\Fixtures\TestsDataset;
use Galette\Maps\Coordinates;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Safe\DateTime;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

use function Safe\json_decode;

/**
 * SeedFixtures command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SeedFixtures extends GaletteTestCase
{
    protected bool $db_transactions = false;

    /**
     * Run the seed command and return the tester
     *
     * @param array<string, mixed> $options
     */
    private function runSeed(array $options = []): CommandTester
    {
        $command = $this->container->make(SeedFixturesCommand::class, ['basepath' => '']);
        $commandTester = new CommandTester($command);
        $commandTester->execute($options);
        return $commandTester;
    }

    /**
     * Clean fixtures after each test
     */
    public function tearDown(): void
    {
        $this->runSeed(['--clean' => true]);
        parent::tearDown();
    }

    /**
     * Get identifiers of all seeded members
     *
     * @return array<int, int>
     */
    private function getFixtureMemberIds(): array
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns(['id_adh']);
        $select->where(['fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $results = $this->zdb->execute($select);

        $member_ids = [];
        foreach ($results as $row) {
            $member_ids[] = (int)$row->id_adh;
        }
        return $member_ids;
    }

    /**
     * Test that seeding creates the expected number of members
     */
    public function testSeedCreatesMembers(): void
    {
        $tester = $this->runSeed();
        $this->assertSame(0, $tester->getStatusCode());

        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $results = $this->zdb->execute($select);

        $this->assertGreaterThanOrEqual(30, $results->count());
    }

    /**
     * Test that seeding is idempotent
     */
    public function testSeedIsIdempotent(): void
    {
        $this->runSeed();

        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $first_count = $this->zdb->execute($select)->count();

        // Run again
        $this->runSeed();

        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $second_count = $this->zdb->execute($select)->count();

        $this->assertSame($first_count, $second_count);
    }

    /**
     * Test that seeding creates dynamic fields
     */
    public function testSeedCreatesDynamicFields(): void
    {
        $this->runSeed();

        // Check member dynamic fields
        $select = $this->zdb->select(DynamicField::TABLE);
        $select->where(['field_form' => 'adh', 'field_name' => 'Univers fictif d\'origine']);
        $results = $this->zdb->execute($select);
        $this->assertCount(1, $results);

        // Check contribution dynamic fields
        $select = $this->zdb->select(DynamicField::TABLE);
        $select->where(['field_form' => 'contrib', 'field_name' => 'Mode de paiement alternatif']);
        $results = $this->zdb->execute($select);
        $this->assertCount(1, $results);
    }

    /**
     * Test that seeding creates groups with managers and members
     */
    public function testSeedCreatesGroups(): void
    {
        $this->runSeed();

        $select = $this->zdb->select(Group::TABLE);
        $select->where(['group_name' => 'Bureau']);
        $results = $this->zdb->execute($select);
        $this->assertCount(1, $results);

        $group_id = (int)self::notNull($results->current())->id_group;

        // Check managers exist
        $select = $this->zdb->select(Group::GROUPSMANAGERS_TABLE);
        $select->where(['id_group' => $group_id]);
        $results = $this->zdb->execute($select);
        $this->assertGreaterThanOrEqual(1, $results->count());

        // Check members exist
        $select = $this->zdb->select(Group::GROUPSUSERS_TABLE);
        $select->where(['id_group' => $group_id]);
        $results = $this->zdb->execute($select);
        $this->assertGreaterThanOrEqual(1, $results->count());
    }

    /**
     * Test that seeding creates roles, given globally or for a group
     */
    public function testSeedCreatesRoles(): void
    {
        $this->runSeed();

        $select = $this->zdb->select(Roles::MEMBERS_TABLE, 'mr');
        $select->join(['r' => PREFIX_DB . Role::TABLE], 'r.' . Role::PK . ' = mr.' . Role::PK, ['name'])
            ->join(['a' => PREFIX_DB . Adherent::TABLE], 'a.id_adh = mr.id_adh', ['login_adh'])
            ->join(
                name: ['g' => PREFIX_DB . Group::TABLE],
                on: 'g.id_group = mr.id_group',
                columns: ['group_name'],
                type: $select::JOIN_LEFT
            )
            ->where->isNull('r.role_key');
        $given = [];
        foreach ($this->zdb->execute($select) as $row) {
            $given[$row->name] = [$row->login_adh, $row->group_name];
        }
        ksort($given);
        $this->assertSame(
            [
                'Secrétariat de groupe' => ['sally.ragdoll', 'Les Âmes Errantes'],
                'Trésorerie' => ['hermione.granger', null],
            ],
            $given
        );

        $select = $this->zdb->select(Roles::PERMISSIONS_TABLE, 'p');
        $select->join(['r' => PREFIX_DB . Role::TABLE], 'r.' . Role::PK . ' = p.' . Role::PK, [])
            ->where(['r.name' => 'Trésorerie']);
        $this->assertCount(11, $this->zdb->execute($select));
    }

    /**
     * Test that seeding creates contributions
     */
    public function testSeedCreatesContributions(): void
    {
        $this->runSeed();

        $member_ids = $this->getFixtureMemberIds();

        $select = $this->zdb->select(Contribution::TABLE);
        $select->where->in('id_adh', $member_ids);
        $results = $this->zdb->execute($select);

        $this->assertGreaterThanOrEqual(20, $results->count());
    }

    /**
     * Test that seeding creates transactions
     */
    public function testSeedCreatesTransactions(): void
    {
        $this->runSeed();

        $member_ids = $this->getFixtureMemberIds();

        $select = $this->zdb->select(Transaction::TABLE);
        $select->where->in('id_adh', $member_ids);
        $results = $this->zdb->execute($select);

        $this->assertGreaterThanOrEqual(5, $results->count());
    }

    /**
     * Test that seeding creates mailings history entries
     */
    public function testSeedCreatesMailings(): void
    {
        $this->runSeed();

        $member_ids = $this->getFixtureMemberIds();

        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where->in('mailing_sender', $member_ids);
        $results = $this->zdb->execute($select);

        $this->assertGreaterThanOrEqual(50, $results->count());

        $sent = 0;
        $not_sent = 0;
        foreach ($results as $row) {
            $this->assertNotEmpty($row->mailing_subject);
            $this->assertNotEmpty($row->mailing_body);
            $this->assertNotEmpty($row->mailing_sender_name);
            $this->assertNotEmpty($row->mailing_sender_address);

            //dates are all in the past
            $this->assertLessThan(
                (new DateTime())->format('Y-m-d H:i:s'),
                $row->mailing_date
            );

            //recipients are stored as a JSON map of member id => "name <address>"
            $recipients = json_decode($row->mailing_recipients, associative: true);
            $this->assertIsArray($recipients);
            $this->assertNotEmpty($recipients);
            foreach ($recipients as $id => $recipient) {
                $this->assertContains((int)$id, $member_ids);
                $this->assertMatchesRegularExpression('/^.+ <.+@.+>$/', $recipient);
            }

            if ($row->mailing_sent) {
                $sent++;
            } else {
                $not_sent++;
            }
        }

        //both sent mailings and drafts are seeded
        $this->assertGreaterThan(0, $sent);
        $this->assertGreaterThan(0, $not_sent);
    }

    /**
     * Test that seeded mailings are usable from MailingHistory
     */
    public function testSeededMailingsHistory(): void
    {
        $this->runSeed();
        $this->logSuperAdmin();

        $mh = new MailingHistory($this->zdb, $this->login, $this->preferences);
        $mh->filters->show = 0; //no pagination
        $list = $mh->getHistory();

        $this->assertGreaterThanOrEqual(50, count($list));

        //recipients have been decoded, and senders resolved from members table
        /** @var \ArrayObject<string, mixed> $entry */
        foreach ($list as $entry) {
            $this->assertIsArray($entry['mailing_recipients']);
            $this->assertNotEmpty($entry['mailing_recipients']);
            $this->assertNotNull($entry['mailing_sender_name']);
            $this->assertSame(0, $entry['attachments']);
        }

        //not sent mailings only
        $mh->filters->sent_filter = MailingHistory::FILTER_NOT_SENT;
        $not_sent = $mh->getHistory();
        $this->assertGreaterThan(0, count($not_sent));
        /** @var \ArrayObject<string, mixed> $entry */
        foreach ($not_sent as $entry) {
            $this->assertEquals(0, $entry['mailing_sent']);
        }

        //sent mailings only
        $mh->filters->sent_filter = MailingHistory::FILTER_SENT;
        $sent = $mh->getHistory();
        $this->assertGreaterThan(0, count($sent));
        /** @var \ArrayObject<string, mixed> $entry */
        foreach ($sent as $entry) {
            $this->assertEquals(1, $entry['mailing_sent']);
        }

        $this->assertSame(count($list), count($sent) + count($not_sent));
    }

    /**
     * Test that a seeded mailing can be loaded as a Mailing
     */
    public function testSeededMailingLoad(): void
    {
        $this->runSeed();
        $this->logSuperAdmin();

        $mh = new MailingHistory($this->zdb, $this->login, $this->preferences);
        $mh->filters->show = 0; //no pagination
        $mh->filters->subject_filter = 'assemblée générale';
        /** @var list<\ArrayObject<string, mixed>> $list */
        $list = $mh->getHistory();

        $this->assertGreaterThan(0, count($list));

        $mailing = $this->container->make(\Galette\Core\Mailing::class);
        $this->assertTrue(
            MailingHistory::loadFrom(
                zdb: $this->zdb,
                id: (int)$list[0]['mailing_id'],
                mailing: $mailing,
                members: $this->container->make(\Galette\Repository\Members::class),
                new: false
            )
        );

        $this->assertStringContainsStringIgnoringCase('assemblée générale', $mailing->subject);
        $this->assertNotEmpty($mailing->recipients);
    }

    /**
     * Test that seeding locates two members out of three, around known towns
     */
    public function testSeedCreatesPositions(): void
    {
        $this->runSeed();

        $member_ids = $this->getFixtureMemberIds();
        $select = $this->zdb->select(\Galette\Maps\Positions::TABLE);
        $select->where([\Galette\Maps\Positions::TYPE => Coordinates::TYPE]);
        $select->where->in(\Galette\Maps\Positions::ID, $member_ids);
        $rows = $this->zdb->execute($select)->toArray();

        $this->assertCount(count($member_ids) - intdiv(count($member_ids), 3), $rows);
        foreach ($rows as $row) {
            //in France, a few kilometers around a town
            $this->assertGreaterThan(43, (float)$row['latitude']);
            $this->assertLessThan(51, (float)$row['latitude']);
            $this->assertGreaterThan(-2, (float)$row['longitude']);
            $this->assertLessThan(8, (float)$row['longitude']);
        }
    }

    /**
     * Test that clean removes all fixture data
     */
    public function testCleanRemovesFixtures(): void
    {
        $this->runSeed();

        // Verify data exists
        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $this->assertGreaterThan(0, $this->zdb->execute($select)->count());

        $member_ids = $this->getFixtureMemberIds();
        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where->in('mailing_sender', $member_ids);
        $this->assertGreaterThan(0, $this->zdb->execute($select)->count());

        // Clean
        $tester = $this->runSeed(['--clean' => true]);
        $this->assertSame(0, $tester->getStatusCode());

        // Verify members are gone
        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $this->assertCount(0, $this->zdb->execute($select));

        // Verify mailings are gone as well (FK on mailing_sender is RESTRICT)
        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where->in('mailing_sender', $member_ids);
        $this->assertCount(0, $this->zdb->execute($select));
        $select = $this->zdb->select(\Galette\Maps\Positions::TABLE);
        $select->where([\Galette\Maps\Positions::TYPE => Coordinates::TYPE]);
        $select->where->in(\Galette\Maps\Positions::ID, $member_ids);
        $this->assertCount(0, $this->zdb->execute($select));

        // Verify fixture roles are gone, system roles are kept
        $select = $this->zdb->select(Role::TABLE);
        $select->where->isNull('role_key');
        $this->assertCount(0, $this->zdb->execute($select));
        $select = $this->zdb->select(Role::TABLE);
        $select->where->isNotNull('role_key');
        $this->assertCount(5, $this->zdb->execute($select));
    }

    /**
     * Test that parent-child relationships are created
     */
    public function testSeedCreatesParentChildRelationships(): void
    {
        $this->runSeed();

        $select = $this->zdb->select(Adherent::PARENTS_TABLE, 'links');
        $select->join(
            ['children' => PREFIX_DB . Adherent::TABLE],
            'links.' . Adherent::PK . '=children.' . Adherent::PK,
            ['login_adh']
        )->where(['children.fingerprint' => SeedFixturesCommand::FIXTURE_FINGERPRINT]);
        $parents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $parents[$row->login_adh][] = (int)$row->id_parent;
        }

        $this->assertGreaterThanOrEqual(8, count($parents));
        //one child has two parents, attached in the order they are listed
        $this->assertCount(2, $parents['jacen.solo']);
        $jacen = $this->container->make(Adherent::class, ['args' => 'jacen.solo']);
        $this->assertSame(
            ['han.solo', 'leia.organa'],
            array_values(array_map(static fn(Adherent $parent): string => (string)$parent->login, $jacen->getParents()))
        );
        //the first one can only see the member
        $this->assertSame([false, true], array_values($jacen->getParentsRights()));
    }

    /**
     * Count rows of a table referencing fixture members
     */
    private function countForMembers(string $table, string $column = 'id_adh'): int
    {
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return 0;
        }
        $select = $this->zdb->select($table);
        $select->where->in($column, $member_ids);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Count fixture groups
     */
    private function countGroups(): int
    {
        $select = $this->zdb->select(Group::TABLE);
        $select->where(['group_name' => 'Bureau']);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Test fixtures list, which does not touch the database
     */
    public function testList(): void
    {
        $tester = $this->runSeed(['--list' => true]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

        $display = $tester->getDisplay();
        foreach (
            [
                'association',
                'members',
                'photos',
                'dynamic-fields',
                'groups',
                'roles',
                'transactions',
                'contributions',
                'mailings',
                'positions',
            ] as $name
        ) {
            $this->assertMatchesRegularExpression('/^\s+' . $name . '\s/m', $display);
        }
        $this->assertSame([], $this->getFixtureMemberIds());
    }

    /**
     * Test an unknown fixtures set is refused
     */
    public function testUnknownFixtures(): void
    {
        $tester = $this->runSeed(['fixtures' => ['members', 'unicorns']]);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown fixtures: unicorns', $tester->getDisplay());
        $this->assertSame([], $this->getFixtureMemberIds());
    }

    /**
     * Test seeding a single set keeps other ones
     */
    public function testSeedSelection(): void
    {
        $this->runSeed();
        $member_ids = $this->getFixtureMemberIds();
        $mailings = $this->countForMembers(MailingHistory::TABLE, 'mailing_sender');
        $contributions = $this->countForMembers(Contribution::TABLE);
        $this->assertGreaterThan(0, $mailings);

        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->columns(['mailing_id']);
        $select->order('mailing_id DESC');
        $select->limit(1);
        $last_mailing = (int)$this->zdb->executeRow($select)->mailing_id;

        $tester = $this->runSeed(['fixtures' => ['mailings']]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Fixtures seeded: mailings.', $tester->getDisplay());

        //members are kept, mailings have been created again
        $this->assertSame($member_ids, $this->getFixtureMemberIds());
        $this->assertSame($mailings, $this->countForMembers(MailingHistory::TABLE, 'mailing_sender'));
        $this->assertSame($contributions, $this->countForMembers(Contribution::TABLE));
        $select = $this->zdb->select(MailingHistory::TABLE);
        $select->where->in('mailing_sender', $member_ids);
        $select->where->lessThanOrEqualTo('mailing_id', $last_mailing);
        $this->assertCount(0, $this->zdb->execute($select));

        //contributions are linked to existing transactions
        $tester = $this->runSeed(['fixtures' => ['contributions']]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame($contributions, $this->countForMembers(Contribution::TABLE));
        $select = $this->zdb->select(Contribution::TABLE);
        $select->where->in('id_adh', $member_ids);
        $select->where->isNotNull(Transaction::PK);
        $this->assertGreaterThan(0, $this->zdb->execute($select)->count());
    }

    /**
     * Test removing a set removes the ones depending on it
     */
    public function testCleanSelection(): void
    {
        $this->runSeed();
        $member_ids = $this->getFixtureMemberIds();
        $this->assertGreaterThan(0, $this->countForMembers(Transaction::TABLE));
        $this->assertGreaterThan(0, $this->countForMembers(Contribution::TABLE));

        $tester = $this->runSeed(['--clean' => true, 'fixtures' => ['transactions']]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Dependent fixtures processed as well: contributions', $tester->getDisplay());

        $this->assertSame(0, $this->countForMembers(Transaction::TABLE));
        $this->assertSame(0, $this->countForMembers(Contribution::TABLE));
        $this->assertSame($member_ids, $this->getFixtureMemberIds());
        $this->assertSame(1, $this->countGroups());
        $this->assertGreaterThan(0, $this->countForMembers(MailingHistory::TABLE, 'mailing_sender'));
    }

    /**
     * Test missing required sets are seeded as well
     */
    public function testSeedSelectionAddsMissingRequirements(): void
    {
        $tester = $this->runSeed(['fixtures' => ['groups']]);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Missing required fixtures seeded as well: members', $display);
        $this->assertStringContainsString('Dependent fixtures processed as well: roles', $display);

        $this->assertGreaterThanOrEqual(30, count($this->getFixtureMemberIds()));
        $this->assertSame(1, $this->countGroups());
        $select = $this->zdb->select(Role::TABLE);
        $select->where->isNull('role_key');
        $this->assertCount(2, $this->zdb->execute($select));

        //not required, not seeded
        $this->assertSame(0, $this->countForMembers(Transaction::TABLE));
        $this->assertSame(0, $this->countForMembers(MailingHistory::TABLE, 'mailing_sender'));
    }

    /**
     * Count members of a dataset
     *
     * @param string $fingerprint Fingerprint of the dataset
     */
    private function countDatasetMembers(string $fingerprint): int
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => $fingerprint]);
        return $this->zdb->execute($select)->count();
    }

    /**
     * Test that a dataset replaces the other one, and that cleaning removes any of them
     */
    public function testDatasetsReplaceEachOther(): void
    {
        $this->runSeed();
        $this->assertGreaterThan(0, $this->countDatasetMembers(TestsDataset::FINGERPRINT));

        $tester = $this->runSeed(['--dataset' => 'demo']);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringNotContainsString('[ERROR]', $tester->getDisplay());
        $this->assertSame(0, $this->countDatasetMembers(TestsDataset::FINGERPRINT));

        $dataset = new DemoDataset();
        $this->assertSame(
            count($dataset->getParentMemberData()) + count($dataset->getChildMemberData()),
            $this->countDatasetMembers(DemoDataset::FINGERPRINT)
        );

        //seeding a part of a dataset over another one would mix them
        $tester = $this->runSeed(['fixtures' => ['groups']]);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('--dataset=demo', $tester->getDisplay());

        $this->runSeed(['--clean' => true]);
        $this->assertSame(0, $this->countDatasetMembers(DemoDataset::FINGERPRINT));
        $select = $this->zdb->select(Group::TABLE);
        $select->where->in('group_name', array_column($dataset->getGroupDefinitions(), 'name'));
        $this->assertCount(0, $this->zdb->execute($select));
    }

    /**
     * Get stored label of a title
     *
     * @param int $id Title identifier
     */
    private function getTitleLabel(int $id): string
    {
        $select = $this->zdb->select(Title::TABLE);
        $select->where([Title::PK => $id]);
        return (string)$this->zdb->executeRow($select)->short_label;
    }

    /**
     * Get stored value of a preference
     *
     * @param string $name Preference name
     */
    private function getStoredPreference(string $name): string
    {
        $select = $this->zdb->select(\Galette\Core\Preferences::TABLE);
        $select->where(['nom_pref' => $name]);
        return (string)$this->zdb->executeRow($select)->val_pref;
    }

    /**
     * Test the demonstration association is described, without changing what the user has set
     */
    public function testDemoAssociation(): void
    {
        $initial = [];
        $names = array_keys((new DemoDataset())->getPreferences());
        foreach ($names as $name) {
            $initial[$name] = $this->getStoredPreference($name);
        }
        $title = $this->getTitleLabel(Title::MR);

        $this->logSuperAdmin();
        $this->assertTrue($this->preferences->setValue('pref_slogan', 'Mine', $this->login));

        $tester = $this->runSeed(['--dataset' => 'demo']);
        $this->assertStringNotContainsString('[ERROR]', $tester->getDisplay());
        $this->assertSame('Les Cigales du Dimanche', $this->getStoredPreference('pref_nom'));
        $this->assertSame('Avignon', $this->getStoredPreference('pref_ville'));
        $this->assertSame('Mine', $this->getStoredPreference('pref_slogan'));
        $this->assertCount(3, Social::getListForMember($this->zdb));
        if ($title === 'Mr.') {
            $this->assertSame('M.', $this->getTitleLabel(Title::MR));
        }

        //changed by the user since, not a fixture anymore
        $this->assertTrue($this->preferences->setValue('pref_ville', 'Orange', $this->login));

        $this->runSeed(['--clean' => true]);
        $this->assertSame('Mine', $this->getStoredPreference('pref_slogan'));
        $this->assertSame('Orange', $this->getStoredPreference('pref_ville'));
        $this->assertSame([], Social::getListForMember($this->zdb));
        $this->assertSame($title, $this->getTitleLabel(Title::MR));

        $this->assertTrue($this->preferences->setValues(
            ['pref_slogan' => $initial['pref_slogan'], 'pref_ville' => $initial['pref_ville']],
            $this->login
        ));
        foreach ($names as $name) {
            $this->assertSame($initial[$name], $this->getStoredPreference($name), $name);
        }
    }

    /**
     * Test an unknown dataset
     */
    public function testUnknownDataset(): void
    {
        $tester = $this->runSeed(['--dataset' => 'nope']);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('Unknown dataset: nope', $tester->getDisplay());
    }

    /**
     * Datasets
     *
     * @return array<string, array{Dataset}>
     */
    public static function datasetsProvider(): array
    {
        return [
            'tests' => [new TestsDataset()],
            'demo' => [new DemoDataset()],
        ];
    }

    /**
     * Test that data only refer to what the dataset contains: the command skips unknown names silently
     *
     * @param Dataset $dataset Dataset
     */
    #[DataProvider('datasetsProvider')]
    public function testDatasetReferences(Dataset $dataset): void
    {
        $parents = array_column($dataset->getParentMemberData(), 'login_adh');
        $logins = [...$parents, ...array_column($dataset->getChildMemberData(), 'login_adh')];
        $this->assertSame(array_unique($logins), $logins);
        $transactions = array_column($dataset->getTransactionData(), 'trans_desc');
        $groups = array_column($dataset->getGroupDefinitions(), 'name');

        $used = array_keys($dataset->getMemberDynamicValues());
        foreach ($dataset->getGroupDefinitions() as $group) {
            $used = [...$used, ...$group['managers'], ...$group['members']];
            if (isset($group['parent'])) {
                $this->assertContains($group['parent'], $groups);
            }
        }
        foreach ($dataset->getRoleDefinitions() as $role) {
            $used = [...$used, ...array_keys($role['members'])];
            $this->assertSame([], array_diff(array_filter($role['members']), $groups));
        }
        foreach ([...$dataset->getTransactionData(), ...$dataset->getContributionData()] as $row) {
            $used[] = $row['member_login'];
        }
        foreach ($dataset->getMailingData() as $mailing) {
            $used = [...$used, $mailing['sender_login'], ...$mailing['recipients']];
        }
        $this->assertSame([], array_values(array_diff($used, $logins)));

        foreach ($dataset->getChildMemberData() as $child) {
            $this->assertSame([], array_diff((array)$child['parent_login'], $parents));
        }
        $this->assertSame([], array_diff(array_column($dataset->getContributionData(), 'trans_desc'), $transactions));
    }
}
