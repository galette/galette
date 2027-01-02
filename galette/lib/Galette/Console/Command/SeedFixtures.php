<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Console\Command;

use DI\Attribute\Inject;
use Galette\Access\Permissions;
use Galette\Access\Role;
use Galette\Access\Roles;
use Galette\Core\Db;
use Galette\Core\Galette;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\MailingHistory;
use Galette\Core\Picture;
use Galette\Core\Plugins;
use Galette\Core\Plugins\FixturesContext;
use Galette\Core\Preferences;
use Galette\DynamicFields\DynamicField;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\DynamicFieldsHandle;
use Galette\Entity\Group;
use Galette\Entity\Social;
use Galette\Entity\Title;
use Galette\Entity\Transaction;
use Galette\Fixtures\DemoDataset;
use Galette\Fixtures\Dataset;
use Galette\Fixtures\TestsDataset;
use Galette\Maps\Coordinates;
use Galette\Maps\Positions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function Safe\imagecolorallocate;
use function Safe\imagecopyresized;
use function Safe\imagecreatetruecolor;
use function Safe\imagefilledellipse;
use function Safe\imagefilledrectangle;
use function Safe\imagepng;
use function Safe\imagestring;

/**
 * Seed fixtures console command
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AsCommand(
    name: 'dev:seed-fixtures',
    description: 'Seed database with fictional members, contributions, groups, etc.; for tests, or for a demonstration'
)]
class SeedFixtures extends AbstractCommand
{
    /** Available datasets, by name; the first one is the default */
    private const array DATASETS = [
        'tests' => TestsDataset::class,
        'demo' => DemoDataset::class,
    ];

    /** Fingerprint marker of the tests dataset */
    public const string FIXTURE_FINGERPRINT = TestsDataset::FINGERPRINT;

    /** Default password for all fixture members */
    public const string FIXTURE_PASSWORD = Dataset::PASSWORD;

    #[Inject]
    protected Db $zdb;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected History $history;
    #[Inject]
    protected Plugins $plugins;
    #[Inject]
    protected Permissions $permissions;
    #[Inject]
    protected ObjectFactory $factory;

    private Dataset $dataset;

    /** @var array<string, int> Dynamic field IDs indexed by name */
    private array $dynamic_field_ids = [];

    /** @var array<string, Adherent> Created members indexed by login */
    private array $members = [];

    /** @var array<string, int> Created transaction IDs indexed by description */
    private array $transactions = [];

    /**
     * Configure command options
     */
    protected function configure(): void
    {
        $this
            ->addArgument(
                name: 'fixtures',
                mode: InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                description: 'Fixtures to seed or remove, with the ones depending on them (all when omitted, see --list)'
            )
            ->addOption(
                name: 'list',
                shortcut: 'l',
                mode: InputOption::VALUE_NONE,
                description: 'List available fixtures and exit'
            )
            ->addOption(
                name: 'clean',
                shortcut: null,
                mode: InputOption::VALUE_NONE,
                description: 'Remove fixtures (all of them from any dataset, or the requested ones) and exit'
            )
            ->addOption(
                name: 'dataset',
                shortcut: null,
                mode: InputOption::VALUE_REQUIRED,
                description: sprintf('Dataset: %s', implode(', ', array_keys(self::DATASETS))),
                default: array_key_first(self::DATASETS)
            );
    }

    /**
     * Execute the command
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Galette Fixtures Seeder');

        $dataset = $input->getOption('dataset');
        if (!isset(self::DATASETS[$dataset])) {
            $io->error(sprintf('Unknown dataset: %1$s. Available datasets: %2$s.', $dataset, implode(', ', array_keys(self::DATASETS))));
            return Command::INVALID;
        }
        $this->dataset = new (self::DATASETS[$dataset])();

        $definitions = $this->getFixtureDefinitions();

        if ($input->getOption('list')) {
            $this->listFixtures($io, $definitions);
            return Command::SUCCESS;
        }

        /** @var list<string> $requested */
        $requested = array_values(array_unique($input->getArgument('fixtures')));
        $unknown = array_diff($requested, array_keys($definitions));
        if ($unknown !== []) {
            $io->error(sprintf(
                'Unknown fixtures: %1$s. Available fixtures: %2$s.',
                implode(', ', $unknown),
                implode(', ', array_keys($definitions))
            ));
            return Command::INVALID;
        }

        // Ensure HTTP_HOST is set for CLI context (used by Preferences::getURL())
        $_SERVER['HTTP_HOST'] ??= 'localhost';

        // Log in as superadmin for all operations
        $this->login->logAdmin('superadmin', $this->preferences);

        $other = $requested === [] ? null : $this->getOtherSeededDataset();
        if ($other !== null) {
            $io->error(sprintf('Fixtures from the "%1$s" dataset are there: use --dataset=%1$s, or seed everything to replace them.', $other));
            return Command::INVALID;
        }

        $selected = $this->cleanFixtures(
            io: $io,
            requested: $requested,
            definitions: $definitions,
            clean_only: (bool)$input->getOption('clean')
        );
        if ($selected === null) {
            return Command::SUCCESS;
        }

        foreach ($selected as $name) {
            $definitions[$name]['seed']($io);
        }

        //an instance with fixtures is set up already: the first launch assistant
        //would stand between its administrators and the dashboard
        if (!$this->preferences->updateFirstLaunch(Preferences::FIRST_LAUNCH_DONE)) {
            $io->error('Fixtures are there, but the first launch assistant could not be marked as done.');
            return Command::FAILURE;
        }

        $io->success($this->getSeededMessage($selected));

        return Command::SUCCESS;
    }

    /**
     * Display available fixtures
     *
     * @param array<string, array{description: string, requires: list<string>}> $definitions Sets definitions
     */
    private function listFixtures(SymfonyStyle $io, array $definitions): void
    {
        $rows = [];
        foreach ($definitions as $name => $definition) {
            $rows[] = [$name, implode(', ', $definition['requires']), $definition['description']];
        }
        $io->table(['Name', 'Requires', 'Description'], $rows);
    }

    /**
     * Clean requested fixtures (all when none is requested)
     *
     * @param list<string>                                                                                     $requested   Requested sets
     * @param array<string, array{requires: list<string>, clean: callable(): void, exists?: callable(): bool}> $definitions Sets definitions
     * @param bool                                                                                             $clean_only  Only remove fixtures
     *
     * @return list<string>|null Sets to seed, in definitions order; null when only cleaning
     */
    private function cleanFixtures(SymfonyStyle $io, array $requested, array $definitions, bool $clean_only): ?array
    {
        if ($requested === []) {
            // Clean before seeding for idempotence
            $this->cleanAll($io);
            if ($clean_only) {
                $io->success('All fixtures removed.');
                return null;
            }
            return array_keys($definitions);
        }

        // Fixtures depending on the requested ones would reference removed data
        $selected = $this->resolveDependents($requested, $definitions);
        $dependents = array_diff($selected, $requested);
        if ($dependents !== []) {
            $io->text(sprintf('Dependent fixtures processed as well: %s', implode(', ', $dependents)));
        }

        foreach (array_reverse($selected) as $name) {
            $definitions[$name]['clean']();
        }
        $io->text(sprintf('Cleaned fixtures: %s', implode(', ', array_reverse($selected))));

        if ($clean_only) {
            $io->success(sprintf('Fixtures removed: %s.', implode(', ', $selected)));
            return null;
        }

        $missing = $this->resolveMissingRequirements($selected, $definitions);
        if ($missing !== []) {
            $io->text(sprintf('Missing required fixtures seeded as well: %s', implode(', ', $missing)));
        }
        return array_values(array_intersect(array_keys($definitions), [...$selected, ...$missing]));
    }

    /**
     * Get the message summarizing seeded fixtures
     *
     * @param list<string> $selected Seeded sets
     */
    private function getSeededMessage(array $selected): string
    {
        $message = sprintf('Fixtures seeded: %s.', implode(', ', $selected));
        $counts = [];
        if (in_array('members', $selected, strict: true)) {
            $counts[] = sprintf('%d members', count($this->members));
        }
        if (in_array('transactions', $selected, strict: true)) {
            $counts[] = sprintf('%d transactions', count($this->transactions));
        }
        if ($counts !== []) {
            $message .= ' ' . ucfirst(implode(', ', $counts)) . '.';
        }
        return $message;
    }

    /**
     * Get fixtures sets, core ones then active plugins ones
     *
     * Sets are ordered so each one comes after the ones it requires: they are
     * seeded in this order, and cleaned in reverse order.
     *
     * @return array<string, array{
     *     description: string,
     *     requires: list<string>,
     *     seed: callable(SymfonyStyle): void,
     *     clean: callable(): void,
     *     exists?: callable(): bool
     * }>
     */
    private function getFixtureDefinitions(): array
    {
        $definitions = [
            'association' => [
                'description' => 'Contact details and social networks of the association, labels of titles',
                'requires' => [],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Describing the association');
                    $this->describeAssociation($io);
                },
                'clean' => $this->cleanAssociation(...),
            ],
            'members' => [
                'description' => 'Titles, members and their children',
                'requires' => [],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating titles');
                    $this->createTitles($io);
                    $io->section('Creating members');
                    $this->createMembers($io);
                },
                'clean' => $this->cleanMembers(...),
                'exists' => fn(): bool => $this->getFixtureMemberIds() !== [],
            ],
            'photos' => [
                'description' => 'Members avatar photos',
                'requires' => ['members'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Generating and storing photos');
                    $this->createPhotos($io);
                },
                'clean' => $this->cleanPhotos(...),
            ],
            'dynamic-fields' => [
                'description' => 'Members and contributions dynamic fields, with members values',
                'requires' => ['members'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating dynamic fields');
                    $this->createDynamicFields($io);
                    $io->section('Setting dynamic field values');
                    $this->setDynamicFieldValues($io);
                },
                'clean' => $this->cleanDynamicFields(...),
            ],
            'groups' => [
                'description' => 'Groups, with their managers and members',
                'requires' => ['members'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating groups');
                    $this->createGroups($io);
                },
                'clean' => $this->cleanGroups(...),
                'exists' => fn(): bool => $this->getFixtureGroupIds() !== [],
            ],
            'roles' => [
                'description' => 'Roles, given globally or for a group',
                'requires' => ['members', 'groups'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating roles');
                    $this->createRoles($io);
                },
                'clean' => $this->cleanRoles(...),
            ],
            'transactions' => [
                'description' => 'Transactions',
                'requires' => ['members'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating transactions');
                    $this->createTransactions($io);
                },
                'clean' => $this->cleanTransactions(...),
                'exists' => function (): bool {
                    $this->loadTransactions();
                    return $this->transactions !== [];
                },
            ],
            'contributions' => [
                'description' => 'Contributions, some of them within transactions',
                'requires' => ['members', 'transactions'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating contributions');
                    $this->createContributions($io);
                },
                'clean' => $this->cleanContributions(...),
            ],
            'mailings' => [
                'description' => 'Mailings history, sent and drafts',
                'requires' => ['members'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Creating mailings');
                    $this->createMailings($io);
                },
                'clean' => $this->cleanMailings(...),
            ],
            'positions' => [
                'description' => 'Members positions on map',
                'requires' => ['members'],
                'seed' => function (SymfonyStyle $io): void {
                    $io->section('Locating members');
                    $this->createPositions($io);
                },
                'clean' => $this->cleanPositions(...),
            ],
        ];

        foreach ($this->plugins->getFixturesProviders() as $id => $provider) {
            if (isset($definitions[$id])) {
                continue;
            }
            $definitions[$id] = [
                'description' => (string)$this->plugins->getModule($id)['name'],
                'requires' => ['members', 'groups'],
                'seed' => function (SymfonyStyle $io) use ($id, $provider): void {
                    $io->section(sprintf('Seeding plugin %s', $id));
                    $io->text('   ' . $provider->seedFixtures($this->getFixturesContext()));
                },
                'clean' => function () use ($provider): void {
                    $provider->cleanFixtures($this->getFixturesContext());
                },
            ];
        }

        return $definitions;
    }

    /**
     * Add sets depending, even indirectly, on requested ones
     *
     * @param list<string>                                 $names       Requested sets
     * @param array<string, array{requires: list<string>}> $definitions Sets definitions
     *
     * @return list<string> Sets in definitions order
     */
    private function resolveDependents(array $names, array $definitions): array
    {
        $resolved = array_fill_keys($names, value: true);
        // Definitions are ordered: a single pass catches indirect dependents
        foreach ($definitions as $name => $definition) {
            foreach ($definition['requires'] as $required) {
                if (isset($resolved[$required])) {
                    $resolved[$name] = true;
                }
            }
        }

        return array_values(array_filter(
            array_keys($definitions),
            fn(string $name): bool => isset($resolved[$name])
        ));
    }

    /**
     * Get sets required, even indirectly, by selected ones and absent from database
     *
     * @param list<string>                                                            $names       Selected sets
     * @param array<string, array{requires: list<string>, exists?: callable(): bool}> $definitions Sets definitions
     *
     * @return list<string> Missing sets in definitions order
     */
    private function resolveMissingRequirements(array $names, array $definitions): array
    {
        $missing = [];
        $pending = $names;
        while ($pending !== []) {
            $name = array_shift($pending);
            foreach ($definitions[$name]['requires'] as $required) {
                if (in_array($required, $names, strict: true) || isset($missing[$required])) {
                    continue;
                }
                $exists = $definitions[$required]['exists'] ?? null;
                if ($exists === null || $exists()) {
                    continue;
                }
                $missing[$required] = true;
                $pending[] = $required;
            }
        }

        return array_values(array_filter(
            array_keys($definitions),
            fn(string $name): bool => isset($missing[$name])
        ));
    }

    /**
     * Remove all fixture data, whatever dataset they come from
     */
    public function cleanAll(SymfonyStyle $io): void
    {
        $current = $this->dataset;
        $plugins = $this->plugins->getFixturesProviders();

        // Plugins data may reference members and groups of the dataset in database: remove it first
        $seeded = $this->getOtherSeededDataset();
        if ($seeded !== null) {
            $this->dataset = new (self::DATASETS[$seeded])();
        }
        foreach (array_intersect_key(array_reverse($this->getFixtureDefinitions()), $plugins) as $definition) {
            $definition['clean']();
        }

        // Datasets share names of groups and roles: only one of them is there at a time
        foreach (self::DATASETS as $class) {
            $this->dataset = new $class();
            foreach (array_diff_key(array_reverse($this->getFixtureDefinitions()), $plugins) as $definition) {
                $definition['clean']();
            }
        }
        $this->dataset = $current;
        $this->cleanHistory();

        $io->text('Cleaned existing fixture data.');
    }

    /**
     * Get the name of another dataset than the current one, when its members are in database
     */
    private function getOtherSeededDataset(): ?string
    {
        $current = $this->dataset;
        $found = null;
        foreach (self::DATASETS as $name => $class) {
            $this->dataset = new $class();
            if ($this->dataset->getFingerprint() !== $current->getFingerprint() && $this->getFixtureMemberIds() !== []) {
                $found = $name;
            }
        }
        $this->dataset = $current;
        return $found;
    }

    /**
     * Get identifiers of fixture members
     *
     * @return list<int>
     */
    private function getFixtureMemberIds(): array
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK]);
        $select->where(['fingerprint' => $this->dataset->getFingerprint()]);
        $member_ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $member_ids[] = (int)$row->{Adherent::PK};
        }
        return $member_ids;
    }

    /**
     * Get identifiers of fixture groups, indexed by name
     *
     * @return array<string, int>
     */
    private function getFixtureGroupIds(): array
    {
        $select = $this->zdb->select(Group::TABLE);
        $select->columns([Group::PK, 'group_name']);
        $select->where->in('group_name', array_column($this->dataset->getGroupDefinitions(), 'name'));
        $select->order(Group::PK);
        $groups = [];
        foreach ($this->zdb->execute($select) as $row) {
            $groups[(string)$row->group_name] = (int)$row->{Group::PK};
        }
        return $groups;
    }

    /**
     * Load fixture members from database, when not created in current run
     */
    private function loadMembers(): void
    {
        if ($this->members !== []) {
            return;
        }

        $select = $this->zdb->select(Adherent::TABLE);
        $select->where(['fingerprint' => $this->dataset->getFingerprint()]);
        // Creation order, as positions and photos depend on it
        $select->order(Adherent::PK);
        foreach ($this->zdb->execute($select) as $row) {
            $adh = $this->factory->make(Adherent::class, ['args' => $row, 'deps' => false]);
            $this->members[(string)($row->login_adh ?: 'member-' . $adh->id)] = $adh;
        }
    }

    /**
     * Load fixture transactions from database, when not created in current run
     */
    private function loadTransactions(): void
    {
        if ($this->transactions !== []) {
            return;
        }

        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return;
        }

        $select = $this->zdb->select(Transaction::TABLE);
        $select->columns([Transaction::PK, 'trans_desc']);
        $select->where->in(Adherent::PK, $member_ids);
        $select->order(Transaction::PK);
        foreach ($this->zdb->execute($select) as $row) {
            $this->transactions[(string)$row->trans_desc] = (int)$row->{Transaction::PK};
        }
    }

    /**
     * Remove fixture members and titles
     *
     * Sets depending on members are expected to be removed already; remaining
     * links from other data are removed as well.
     */
    private function cleanMembers(): void
    {
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids !== []) {
            // Delete dynamic field values for members
            $delete = $this->zdb->delete(DynamicFieldsHandle::TABLE);
            $delete->where->in('item_id', $member_ids);
            $delete->where->equalTo('field_form', 'adh');
            $this->zdb->execute($delete);

            // Delete group memberships and managers
            foreach ([Group::GROUPSUSERS_TABLE, Group::GROUPSMANAGERS_TABLE] as $table) {
                $delete = $this->zdb->delete($table);
                $delete->where->in(Adherent::PK, $member_ids);
                $this->zdb->execute($delete);
            }

            // Delete pictures
            $this->cleanPhotos();

            // Delete members; links to their parents go with them
            $delete = $this->zdb->delete(Adherent::TABLE);
            $delete->where(['fingerprint' => $this->dataset->getFingerprint()]);
            $this->zdb->execute($delete);
        }
        $this->members = [];

        // Delete fixture titles (only those we created, never MR/MRS)
        foreach ($this->dataset->getTitleDefinitions() as $title_def) {
            $delete = $this->zdb->delete(Title::TABLE);
            $delete->where([
                Title::PK => $title_def['id'],
                'short_label' => $title_def['short'],
            ]);
            $this->zdb->execute($delete);
        }
    }

    /**
     * Remove fixture members photos
     */
    private function cleanPhotos(): void
    {
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return;
        }

        foreach ($member_ids as $id) {
            //smaller versions made for display go with the photo
            (new Picture($id))->delete();
        }
    }

    /**
     * Remove fixture dynamic fields and their values
     */
    private function cleanDynamicFields(): void
    {
        // DynamicField::remove() also removes values and L10n translations
        foreach (array_merge($this->dataset->getAdhDynamicFieldDefinitions(), $this->dataset->getContribDynamicFieldDefinitions()) as $field_def) {
            $select = $this->zdb->select(DynamicField::TABLE);
            $select->where([
                'field_name' => $field_def['name'],
                'field_form' => $field_def['form'],
            ]);
            $results = $this->zdb->execute($select);
            foreach ($results as $row) {
                $field = DynamicField::getFieldType($this->zdb, (int)$row->field_type, (int)$row->field_id);
                $field->remove();
            }
        }
        $this->dynamic_field_ids = [];
    }

    /**
     * Remove fixture groups, with their managers and members
     */
    private function cleanGroups(): void
    {
        // Children first to respect FK
        foreach (array_reverse($this->getFixtureGroupIds()) as $gid) {
            foreach ([Group::GROUPSUSERS_TABLE, Group::GROUPSMANAGERS_TABLE, Group::TABLE] as $table) {
                $delete = $this->zdb->delete($table);
                $delete->where([Group::PK => $gid]);
                $this->zdb->execute($delete);
            }
        }
    }

    /**
     * Remove fixture roles; permissions and assignments cascade
     */
    private function cleanRoles(): void
    {
        $delete = $this->zdb->delete(Role::TABLE);
        $delete->where->in('name', array_column($this->dataset->getRoleDefinitions(), 'name'));
        $delete->where->isNull('role_key');
        $this->zdb->execute($delete);
    }

    /**
     * Remove fixture members transactions
     */
    private function cleanTransactions(): void
    {
        $this->transactions = [];
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return;
        }

        $delete = $this->zdb->delete(Transaction::TABLE);
        $delete->where->in(Adherent::PK, $member_ids);
        $this->zdb->execute($delete);
    }

    /**
     * Remove fixture members contributions, and their dynamic field values
     */
    private function cleanContributions(): void
    {
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return;
        }

        $select = $this->zdb->select(Contribution::TABLE);
        $select->columns([Contribution::PK]);
        $select->where->in(Adherent::PK, $member_ids);
        $contrib_ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $contrib_ids[] = (int)$row->{Contribution::PK};
        }

        if ($contrib_ids !== []) {
            $delete = $this->zdb->delete(DynamicFieldsHandle::TABLE);
            $delete->where->in('item_id', $contrib_ids);
            $delete->where->equalTo('field_form', 'contrib');
            $this->zdb->execute($delete);
        }

        $delete = $this->zdb->delete(Contribution::TABLE);
        $delete->where->in(Adherent::PK, $member_ids);
        $this->zdb->execute($delete);
    }

    /**
     * Remove mailings sent by fixture members (FK on mailing_sender is RESTRICT)
     */
    private function cleanMailings(): void
    {
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return;
        }

        $delete = $this->zdb->delete(MailingHistory::TABLE);
        $delete->where->in('mailing_sender', $member_ids);
        $this->zdb->execute($delete);
    }

    /**
     * Remove fixture members positions
     */
    private function cleanPositions(): void
    {
        $member_ids = $this->getFixtureMemberIds();
        if ($member_ids === []) {
            return;
        }

        (new Positions($this->zdb))->remove(Coordinates::TYPE, $member_ids);
    }

    /**
     * Remove history entries created during seeding (superadmin login)
     */
    private function cleanHistory(): void
    {
        $delete = $this->zdb->delete(History::TABLE);
        $delete->where(['adh_log' => 'superadmin']);
        $this->zdb->execute($delete);
    }

    /**
     * Get context for plugins fixtures, from fixture members and groups in database
     */
    private function getFixturesContext(): FixturesContext
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'login_adh']);
        $select->where(['fingerprint' => $this->dataset->getFingerprint()]);
        $select->order(Adherent::PK);
        $members = [];
        foreach ($this->zdb->execute($select) as $row) {
            $members[(string)($row->login_adh ?: 'member-' . $row->{Adherent::PK})] = (int)$row->{Adherent::PK};
        }

        return new FixturesContext(
            zdb: $this->zdb,
            login: $this->login,
            preferences: $this->preferences,
            history: $this->history,
            plugins: $this->plugins,
            members: $members,
            groups: $this->getFixtureGroupIds(),
            dataset: (string)array_search($this->dataset::class, self::DATASETS, strict: true)
        );
    }

    /**
     * Describe the association: preferences, social networks and labels of titles
     *
     * Only what still has its default value changes, the settings of a real
     * association are left alone.
     */
    private function describeAssociation(SymfonyStyle $io): void
    {
        $defaults = $this->preferences->getDefaults();
        $values = array_filter(
            $this->dataset->getPreferences(),
            fn(string $name): bool => (string)$this->preferences->$name === (string)$defaults[$name],
            ARRAY_FILTER_USE_KEY
        );
        if (!$this->preferences->setValues($values, $this->login)) {
            $io->error('Failed to store preferences: ' . implode(', ', $this->preferences->getErrors()));
        }

        $socials = Social::getListForMember($this->zdb) === [] ? $this->dataset->getSocials() : [];
        foreach ($socials as $type => $url) {
            (new Social($this->zdb))->setType($type)->setUrl($url)->setLinkedMember()->store();
        }

        foreach ($this->dataset->getTitleLabels() as $id => $label) {
            $this->renameTitle(id: $id, from: $label['from'], to: $label['to']);
        }

        $io->text(sprintf('  Set %d preferences and %d social networks.', count($values), count($socials)));
    }

    /**
     * Give back their default values to what describes the association, unless changed since
     */
    private function cleanAssociation(): void
    {
        $defaults = $this->preferences->getDefaults();
        $values = [];
        foreach ($this->dataset->getPreferences() as $name => $value) {
            if ((string)$this->preferences->$name === $value) {
                $values[$name] = $defaults[$name];
            }
        }
        $this->preferences->setValues($values, $this->login);

        $socials = $this->dataset->getSocials();
        foreach (Social::getListForMember($this->zdb) as $social) {
            if (($socials[$social->type] ?? null) === $social->url) {
                $social->remove();
            }
        }

        foreach ($this->dataset->getTitleLabels() as $id => $label) {
            $this->renameTitle(id: $id, from: $label['to'], to: $label['from']);
        }
    }

    /**
     * Change the label of a title, if it is the expected one
     *
     * @param int    $id   Title identifier
     * @param string $from Expected label
     * @param string $to   New label
     */
    private function renameTitle(int $id, string $from, string $to): void
    {
        $update = $this->zdb->update(Title::TABLE);
        $update->set(['short_label' => $to])->where([Title::PK => $id, 'short_label' => $from]);
        $this->zdb->execute($update);
    }

    /**
     * Create custom titles for fixture members
     */
    private function createTitles(SymfonyStyle $io): void
    {
        foreach ($this->dataset->getTitleDefinitions() as $title_def) {
            // Check if title already exists
            $select = $this->zdb->select(Title::TABLE);
            $select->where([Title::PK => $title_def['id']]);
            $results = $this->zdb->execute($select);

            if ($results->count() === 0) {
                $insert = $this->zdb->insert(Title::TABLE);
                $insert->values([
                    Title::PK => $title_def['id'],
                    'short_label' => $title_def['short'],
                    'long_label' => $title_def['long'],
                ]);
                $this->zdb->execute($insert);
                $io->text(sprintf('  Created title: %s (%s)', $title_def['long'], $title_def['short']));
            } else {
                $io->text(sprintf('  Title already exists: %s', $title_def['short']));
            }
        }
    }

    /**
     * Create dynamic fields for members and contributions
     */
    private function createDynamicFields(SymfonyStyle $io): void
    {
        foreach ($this->dataset->getAdhDynamicFieldDefinitions() as $field_def) {
            $this->createOneDynamicField($field_def, $io);
        }

        foreach ($this->dataset->getContribDynamicFieldDefinitions() as $field_def) {
            $this->createOneDynamicField($field_def, $io);
        }
    }

    /**
     * Create a single dynamic field
     *
     * @param array<string,mixed> $field_def Field definition
     */
    private function createOneDynamicField(array $field_def, SymfonyStyle $io): void
    {
        $df = DynamicField::getFieldType($this->zdb, $field_def['type']);

        $values = [
            'field_name' => $field_def['name'],
            'field_perm' => DynamicField::USER_WRITE,
            'form_name' => $field_def['form'],
            'field_required' => 0,
            'field_width_in_forms' => $field_def['width_in_forms'] ?? 1,
        ];

        if (isset($field_def['fixed_values'])) {
            $values['fixed_values'] = implode("\n", $field_def['fixed_values']);
        }

        $stored = $df->store($values);
        if (!$stored) {
            $io->error(sprintf(
                'Failed to create dynamic field: %s — %s',
                $field_def['name'],
                implode(', ', $df->getErrors())
            ));
            return;
        }

        $this->dynamic_field_ids[$field_def['name']] = $df->getId() ?? throw new \LogicException('Stored dynamic field has no identifier');
        $io->text(sprintf('  Created field "%s" (ID: %d)', $field_def['name'], $df->getId()));
    }

    /**
     * Create all fixture members (parents first, then children)
     */
    private function createMembers(SymfonyStyle $io): void
    {
        // Create parents first
        foreach ($this->dataset->getParentMemberData() as $data) {
            $this->createOneMember($data, $io);
        }

        // Then children (need parent IDs)
        foreach ($this->dataset->getChildMemberData() as $data) {
            $data = $this->resolveParents($data);
            $this->createOneMember($data, $io);
            if (count($data['parents']) > 1 && isset($this->members[$data['login_adh']])) {
                $this->orderParents((int)$this->members[$data['login_adh']]->id, $data['parents']);
            }
        }
    }

    /**
     * Replace the logins of the parents of a child with what the form of a member posts
     *
     * @param array<string, mixed> $data Child data
     *
     * @return array<string, mixed>
     */
    private function resolveParents(array $data): array
    {
        $data['parents'] = [];
        //parents can change their child, but those listed as read only
        $data['parents_rights'] = [];
        foreach ((array)($data['parent_login'] ?? []) as $parent_login) {
            if (!isset($this->members[$parent_login])) {
                continue;
            }
            $id = (int)$this->members[$parent_login]->id;
            $data['parents'][] = $id;
            $data['parents_rights'][$id] = !in_array($parent_login, $data['readonly_parent_login'] ?? [], strict: true);
        }
        unset($data['parent_login'], $data['readonly_parent_login']);
        return $data;
    }

    /**
     * Attach parents in the order they are listed: links stored together have the same date
     *
     * @param int       $child   Child identifier
     * @param list<int> $parents Parents identifiers
     */
    private function orderParents(int $child, array $parents): void
    {
        $now = time();
        foreach ($parents as $position => $parent) {
            $update = $this->zdb->update(Adherent::PARENTS_TABLE);
            $update->set(['creation_date' => date('Y-m-d H:i:s', $now - 60 * (count($parents) - $position))])
                ->where([Adherent::PK => $child, 'id_parent' => $parent]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Create one member using Galette validation
     *
     * @param array<string,mixed> $data Member data
     */
    private function createOneMember(array $data, SymfonyStyle $io): void
    {
        // Extract fingerprint before check() (not handled by Adherent validation)
        $fingerprint = $data['fingerprint'] ?? null;
        unset($data['fingerprint']);

        $adh = $this->factory->make(Adherent::class);

        $check = $adh->check($data, [], []);
        if (is_array($check)) {
            $io->error(sprintf('Validation failed for %s: %s', $data['login_adh'], implode(', ', $check)));
            return;
        }

        $store = $adh->store();
        if (!$store) {
            $io->error('Failed to store member: ' . $data['login_adh']);
            return;
        }

        // Set fingerprint directly in database for idempotence tracking
        if ($fingerprint !== null) {
            $update = $this->zdb->update(Adherent::TABLE);
            $update->set(['fingerprint' => $fingerprint]);
            $update->where(['id_adh' => $adh->id]);
            $this->zdb->execute($update);
        }

        $this->members[$data['login_adh']] = $adh;
        $io->text(sprintf('  Created member "%s %s" (ID: %d)', $data['nom_adh'], $data['prenom_adh'] ?? '', $adh->id));
    }

    /**
     * Generate and store avatar photos for members using GD
     */
    private function createPhotos(SymfonyStyle $io): void
    {
        $this->loadMembers();

        if (!function_exists('imagecreatetruecolor')) {
            $io->warning('GD extension not available, skipping photo generation.');
            return;
        }

        $colors = [
            [231, 76, 60],    // red
            [46, 204, 113],   // green
            [52, 152, 219],   // blue
            [155, 89, 182],   // purple
            [241, 196, 15],   // yellow
            [230, 126, 34],   // orange
            [26, 188, 156],   // teal
            [52, 73, 94],     // dark blue
            [192, 57, 43],    // dark red
            [39, 174, 96],    // dark green
        ];

        $i = 0;
        foreach ($this->members as $adh) {
            $color = $colors[$i % count($colors)];
            $initials = $this->getInitials($adh);
            $this->generateAvatar($adh->id ?? throw new \LogicException('Stored member has no identifier'), $initials, $color);
            $i++;
        }

        $io->text(sprintf('  Generated %d avatar photos.', count($this->members)));
    }

    /**
     * Get initials from an adherent
     */
    private function getInitials(Adherent $adh): string
    {
        $first = mb_substr($adh->name, 0, 1);
        $second = mb_substr((string)$adh->surname, 0, 1);
        return mb_strtoupper($first . $second);
    }

    /**
     * Generate a PNG avatar with initials
     *
     * @param int        $id       Member ID
     * @param string     $initials Initials to display
     * @param array<int> $color    RGB color array
     */
    private function generateAvatar(int $id, string $initials, array $color): void
    {
        // Larger than displayed pictures, which are made from it
        $size = 800;
        $img = imagecreatetruecolor($size, $size);

        $bg = imagecolorallocate(image: $img, red: $color[0], green: $color[1], blue: $color[2]);
        $white = imagecolorallocate(image: $img, red: 255, green: 255, blue: 255);

        imagefilledrectangle(image: $img, x1: 0, y1: 0, x2: $size - 1, y2: $size - 1, color: $bg);

        // Draw a decorative circle
        $center = (int)($size / 2);
        imagefilledellipse(image: $img, center_x: $center, center_y: $center, width: $size - 80, height: $size - 80, color: $white);
        imagefilledellipse(image: $img, center_x: $center, center_y: $center, width: $size - 96, height: $size - 96, color: $bg);

        // Draw initials centered; built-in fonts are tiny, they are enlarged
        $font_size = 5; // largest built-in font
        $scale = 16;
        $text_width = imagefontwidth($font_size) * mb_strlen($initials);
        $text_height = imagefontheight($font_size);
        $text = imagecreatetruecolor($text_width, $text_height);
        imagefilledrectangle(
            image: $text,
            x1: 0,
            y1: 0,
            x2: $text_width - 1,
            y2: $text_height - 1,
            color: imagecolorallocate(image: $text, red: $color[0], green: $color[1], blue: $color[2])
        );
        imagestring(
            image: $text,
            font: $font_size,
            x: 0,
            y: 0,
            string: $initials,
            color: imagecolorallocate(image: $text, red: 255, green: 255, blue: 255)
        );
        imagecopyresized(
            dst_image: $img,
            src_image: $text,
            dst_x: (int)(($size - $text_width * $scale) / 2),
            dst_y: (int)(($size - $text_height * $scale) / 2),
            src_x: 0,
            src_y: 0,
            dst_width: $text_width * $scale,
            dst_height: $text_height * $scale,
            src_width: $text_width,
            src_height: $text_height
        );

        imagepng($img, GALETTE_PHOTOS_PATH . $id . '.png');
    }

    /**
     * Create groups and assign managers/members
     */
    private function createGroups(SymfonyStyle $io): void
    {
        $this->loadMembers();

        $created_groups = [];

        foreach ($this->dataset->getGroupDefinitions() as $group_def) {
            $group = $this->factory->make(Group::class);
            $group->setLogin($this->login);
            $group->setName($group_def['name']);

            if (isset($group_def['parent']) && isset($created_groups[$group_def['parent']])) {
                $group->setParentGroup($created_groups[$group_def['parent']]->getId() ?? throw new \LogicException('Stored group has no identifier'));
            }

            $stored = $group->store();
            if (!$stored) {
                $io->error('Failed to create group: ' . $group_def['name']);
                continue;
            }

            $created_groups[$group_def['name']] = $group;

            // Set managers
            $managers = $this->getMembersByLogin($group_def['managers']);
            if (count($managers) > 0) {
                $group->setManagers($managers);
            }

            // Set members
            $group_members = $this->getMembersByLogin($group_def['members']);
            if (count($group_members) > 0) {
                $group->setMembers($group_members);
            }

            $io->text(sprintf(
                '  Created group "%s" (%d managers, %d members)',
                $group_def['name'],
                count($managers),
                count($group_members)
            ));
        }
    }

    /**
     * Get created members from their logins, unknown ones are skipped
     *
     * @param array<string> $logins Members logins
     *
     * @return list<Adherent>
     */
    private function getMembersByLogin(array $logins): array
    {
        $members = [];
        foreach ($logins as $login) {
            if (isset($this->members[$login])) {
                $members[] = $this->members[$login];
            }
        }
        return $members;
    }

    /**
     * Create roles and give them to members
     */
    private function createRoles(SymfonyStyle $io): void
    {
        $this->loadMembers();

        $roles = new Roles($this->zdb, $this->permissions);
        $system = [];
        foreach ($roles->getList() as $role) {
            if ($role->isSystem()) {
                $system[$role->getKey()] = $role->getId();
            }
        }

        foreach ($this->dataset->getRoleDefinitions() as $role_def) {
            $role = $this->factory->make(Role::class);
            $role->setName($role_def['name']);
            $role->setParentId($system[$role_def['parent']] ?? null);
            $role->setPermissions($role_def['permissions'], $this->permissions);
            if (!$role->save()) {
                $io->error('Failed to create role: ' . $role_def['name']);
                continue;
            }

            foreach ($role_def['members'] as $login => $group_name) {
                if (!isset($this->members[$login])) {
                    continue;
                }
                $group_id = null;
                if ($group_name !== null) {
                    $select = $this->zdb->select(Group::TABLE);
                    $select->columns([Group::PK])->where(['group_name' => $group_name]);
                    $group_id = (int)$this->zdb->executeRow($select)->{Group::PK};
                }
                $roles->give($this->members[$login]->id ?? throw new \LogicException('Stored member has no identifier'), $role->getId(), $group_id);
            }

            $io->text(sprintf(
                '  Created role "%s" (%d permissions, %d members)',
                $role_def['name'],
                count($role_def['permissions']),
                count($role_def['members'])
            ));
        }
    }

    /**
     * Create transactions
     */
    private function createTransactions(SymfonyStyle $io): void
    {
        $this->loadMembers();

        foreach ($this->dataset->getTransactionData() as $trans_data) {
            $member_login = $trans_data['member_login'];
            unset($trans_data['member_login']);

            if (!isset($this->members[$member_login])) {
                continue;
            }

            $trans_data['id_adh'] = $this->members[$member_login]->id;

            $transaction = $this->factory->make(Transaction::class);
            $check = $transaction->check($trans_data, [], []);
            if ($check !== true) {
                $io->error(sprintf('Transaction validation failed for "%s": %s', $trans_data['trans_desc'], implode(', ', $check)));
                continue;
            }

            $stored = $transaction->store($this->history);
            if (!$stored) {
                $io->error('Failed to store transaction: ' . $trans_data['trans_desc']);
                continue;
            }

            $this->transactions[$trans_data['trans_desc']] = $transaction->id ?? throw new \LogicException('Stored transaction has no identifier');
            $io->text(sprintf('  Created transaction "%s" (ID: %d)', $trans_data['trans_desc'], $transaction->id));
        }
    }

    /**
     * Create contributions
     */
    private function createContributions(SymfonyStyle $io): void
    {
        $this->loadMembers();
        $this->loadTransactions();

        $count = 0;
        foreach ($this->dataset->getContributionData() as $contrib_data) {
            $member_login = $contrib_data['member_login'];
            unset($contrib_data['member_login']);

            if (!isset($this->members[$member_login])) {
                continue;
            }

            $contrib_data['id_adh'] = $this->members[$member_login]->id;

            // Link to transaction if specified
            if (isset($contrib_data['trans_desc'])) {
                $trans_desc = $contrib_data['trans_desc'];
                unset($contrib_data['trans_desc']);
                if (isset($this->transactions[$trans_desc])) {
                    $contrib_data['trans_id'] = $this->transactions[$trans_desc];
                }
            }

            $contrib = $this->factory->make(
                Contribution::class,
                ['args' => ['type' => $contrib_data['id_type_cotis']]]
            );
            // Disable events to avoid mail/PDF generation in CLI context
            $contrib->disableEvents();
            $check = $contrib->check($contrib_data, $contrib->getRequired(), []);
            if (is_array($check)) {
                $io->error(sprintf('Contribution validation failed for %s: %s', $member_login, implode(', ', $check)));
                continue;
            }

            $stored = $contrib->store();
            if (!$stored) {
                $io->error('Failed to store contribution for: ' . $member_login);
                continue;
            }

            $count++;
        }

        $io->text(sprintf('  Created %d contributions.', $count));
    }

    /**
     * Locate two members out of three
     *
     * No geocoding: towns positions are known, members are spread around them.
     */
    private function createPositions(SymfonyStyle $io): void
    {
        $this->loadMembers();

        $towns = $this->dataset->getTowns();

        $coordinates = $this->factory->make(Coordinates::class, ['login' => $this->login]);
        $count = 0;
        foreach (array_values($this->members) as $position => $member) {
            if ($position % 3 === 2) {
                continue;
            }

            //every third member is skipped: cycle on located ones, or some towns never show
            [$latitude, $longitude] = $towns[$member->town] ?? array_values($towns)[$count % count($towns)];
            //spread members of a same town, within a few kilometers
            $coordinates->set(
                (int)$member->id,
                $latitude + ((($position * 37) % 21) - 10) / 300,
                $longitude + ((($position * 53) % 21) - 10) / 300
            );
            ++$count;
        }

        $io->text(sprintf('Located %d members', $count));
    }

    /**
     * Create mailings history entries
     */
    private function createMailings(SymfonyStyle $io): void
    {
        $this->loadMembers();

        $count = 0;
        foreach ($this->dataset->getMailingData() as $mailing_data) {
            if (!isset($this->members[$mailing_data['sender_login']])) {
                continue;
            }
            $sender = $this->members[$mailing_data['sender_login']];

            $recipients = [];
            foreach ($mailing_data['recipients'] as $login) {
                if (!isset($this->members[$login])) {
                    continue;
                }
                $recipient = $this->members[$login];
                $recipients[$recipient->id] = $recipient->sname . ' <' . $recipient->email . '>';
            }

            if (count($recipients) === 0) {
                continue;
            }

            $insert = $this->zdb->insert(MailingHistory::TABLE);
            $insert->values([
                'mailing_sender'            => $sender->id,
                'mailing_sender_name'       => $mailing_data['sender_name'] ?? $sender->sname,
                'mailing_sender_address'    => $mailing_data['sender_address'] ?? $sender->email,
                'mailing_subject'           => $mailing_data['subject'],
                'mailing_body'              => $mailing_data['body'],
                'mailing_date'              => $mailing_data['date'],
                'mailing_recipients'        => Galette::jsonEncode($recipients),
                'mailing_sent'              => (bool)$mailing_data['sent'],
                'mailing_public'            => $mailing_data['public'] ?? false,
            ]);
            $this->zdb->execute($insert);

            $count++;
        }

        $io->text(sprintf('  Created %d mailings.', $count));
    }

    /**
     * Set dynamic field values on members and contributions
     */
    private function setDynamicFieldValues(SymfonyStyle $io): void
    {
        $this->loadMembers();

        $adh_count = 0;
        foreach ($this->dataset->getMemberDynamicValues() as $login => $field_values) {
            if (!isset($this->members[$login])) {
                continue;
            }
            $adh = $this->members[$login];
            $handle = new DynamicFieldsHandle($this->zdb, $this->login, $adh);

            foreach ($field_values as $field_name => $value) {
                if (!isset($this->dynamic_field_ids[$field_name])) {
                    continue;
                }
                $field_id = $this->dynamic_field_ids[$field_name];
                $handle->setValue(item: $adh->id, field: $field_id, index: 1, value: $value);
            }

            $handle->storeValues($adh->id);
            $adh_count++;
        }

        $io->text(sprintf('  Set dynamic values for %d members.', $adh_count));
    }
}
