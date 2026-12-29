<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\IO\CsvOut;
use Galette\Tests\GaletteRoutingTestCase;
use Safe\DateTime;

use function Safe\copy;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\json_encode;
use function Safe\scandir;
use function Safe\unlink;

/**
 * CSV controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvController extends GaletteRoutingTestCase
{
    use \Galette\Tests\DynamicFieldsHelper;

    protected int $seed = 20250912171952;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
    }

    /**
     * Test export page
     */
    public function testExportPage(): void
    {
        $route_name = 'export';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'Exports',
            $body
        );
        $this->login->logOut();
    }

    /**
     * Test tables that do not belong to Galette cannot be exported
     */
    public function testDoExportUnknownTable(): void
    {
        $this->logSuperAdmin();

        //a table from something else, in the same database; temporary, as other DDL commit the tests transaction on MySQL
        $this->zdb->db->query('CREATE TEMPORARY TABLE otherapp_users (id INT, secret VARCHAR(20))', \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE);
        //MySQL 8 warns about it when the tests transaction is rolled back
        $this->expected_mysql_warnings[] = new \ArrayObject([
            'Level' => 'Warning',
            'Code'  => 1751,
            'Message' => 'The creation of some temporary tables could not be rolled back.'
        ]);
        $this->expected_mysql_warnings[] = new \ArrayObject([
            'Level' => 'Warning',
            'Code'  => 1752,
            'Message' => 'Some temporary tables were dropped, but these operations could not be rolled back.'
        ]);
        try {
            $this->zdb->db->query(
                "INSERT INTO otherapp_users VALUES (1, 'not for Galette')",
                \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE
            );

            $request = $this->createRequest('doExport', [], 'POST')
                ->withParsedBody(['export_tables' => ['otherapp_users']]);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('export')]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertFileDoesNotExist(\Galette\IO\CsvOut::DEFAULT_DIRECTORY . 'otherapp_users_table.csv');
            $this->expectFlashData([]);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to export unknown table otherapp_users');
        } finally {
            $this->zdb->db->query(
                'DROP ' . ($this->zdb->isPostgres() ? '' : 'TEMPORARY ') . 'TABLE otherapp_users',
                \Laminas\Db\Adapter\Adapter::QUERY_MODE_EXECUTE
            );
            if (file_exists(\Galette\IO\CsvOut::DEFAULT_DIRECTORY . 'otherapp_users_table.csv')) {
                unlink(\Galette\IO\CsvOut::DEFAULT_DIRECTORY . 'otherapp_users_table.csv');
            }
        }
    }

    /**
     * Export a table, and get resulting file contents
     *
     * @param string $table Table name, without prefix
     */
    private function exportTable(string $table): string
    {
        $file = PREFIX_DB . $table . '_table.csv';
        $request = $this->createRequest('doExport', [], 'POST')
            ->withParsedBody(['export_tables' => [PREFIX_DB . $table]]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $path = $this->routeparser->urlFor('getCsv', ['type' => 'export', 'file' => $file]);
        $this->expectFlashData([
            'written_exports' => [
                sprintf('<a href="%1$s">%2$s (%3$s)</a>', $path, PREFIX_DB . $table, $file)
            ]
        ]);

        $test_response = $this->app->handle($this->createRequest('getCsv', ['type' => 'export', 'file' => $file]));
        $this->assertSame(200, $test_response->getStatusCode());
        return (string)$test_response->getBody();
    }

    /**
     * Test only management data tables can be exported
     */
    public function testDoExportOtherTables(): void
    {
        $this->logSuperAdmin();
        $exportable = $this->container->get(\Galette\IO\TablesCsv::class)->getTables();
        $tables = $this->zdb->getTables();
        $this->assertSame([], array_diff($exportable, $tables));
        $refused = array_values(array_diff($tables, $exportable));
        $this->assertContains(PREFIX_DB . \Galette\Core\Preferences::TABLE, $refused);
        $this->assertContains(PREFIX_DB . \Galette\Core\History::TABLE, $refused);

        $body = (string)$this->app->handle($this->createRequest('export'))->getBody();
        foreach ($exportable as $table) {
            $this->assertStringContainsString('value="' . $table . '"', $body);
        }
        foreach ($refused as $table) {
            $this->assertStringNotContainsString('value="' . $table . '"', $body);

            $request = $this->createRequest('doExport', [], 'POST')->withParsedBody(['export_tables' => [$table]]);
            $test_response = $this->app->handle($request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->assertFileDoesNotExist(CsvOut::DEFAULT_DIRECTORY . $table . '_table.csv');
            $this->expectFlashData([]);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to export unknown table ' . $table);
        }

        $this->login->logOut();
    }

    /**
     * Test tables exports only hold what the current user can see
     */
    public function testDoExportTablesVisibility(): void
    {
        $fields_config = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fields_config->installInit();
        $member_one = $this->getMemberOne();
        $staff_member = $this->getStaffMember($member_one);
        $mdata = $this->dataAdherentOne();

        $this->logSuperAdmin();
        $staff_field = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'For staff');
        $admin_field = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'For administrators',
            ['field_perm' => \Galette\Entity\FieldsConfig::ADMIN]
        );
        $this->storeDynamicValues([
            [(int)$member_one->id, $staff_field, 1, 'staff value'],
            [(int)$member_one->id, $admin_field, 1, 'administrators value']
        ]);
        $documents = [
            'staff.pdf'  => \Galette\Entity\FieldsConfig::STAFF,
            'admin.pdf'  => \Galette\Entity\FieldsConfig::ADMIN,
            'nobody.pdf' => \Galette\Entity\FieldsConfig::NOBODY
        ];
        foreach ($documents as $filename => $visible) {
            $insert = $this->zdb->insert(\Galette\Entity\Document::TABLE);
            $insert->values([
                'type'          => 'Export',
                'visible'       => $visible,
                'filename'      => $filename,
                'creation_date' => '2026-12-24 10:00:00'
            ]);
            $this->zdb->execute($insert);
        }
        $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
        $update->set(['visible' => \Galette\Entity\FieldsConfig::ADMIN])->where([
            'table_name' => \Galette\Entity\Adherent::TABLE,
            'field_id' => 'info_adh'
        ]);
        $this->zdb->execute($update);
        $fields_config->load();

        try {
            //super admin gets everything, but passwords
            $body = $this->exportTable(\Galette\Entity\Adherent::TABLE);
            $this->assertStringStartsWith(CsvOut::UTF8_BOM . '"id_adh";', $body);
            $this->assertStringContainsString('"info_adh"', $body);
            $this->assertStringContainsString('"' . $mdata['login_adh'] . '"', $body);
            $this->assertStringNotContainsString('mdp_adh', $body);
            $this->assertStringNotContainsString('$2y$', $body);
            //parents of members are a table of their own
            $this->assertStringNotContainsString('parent_id', $body);
            $member_two = $this->getMemberTwo();
            $insert = $this->zdb->insert(\Galette\Entity\Adherent::PARENTS_TABLE);
            $insert->values([
                \Galette\Entity\Adherent::PK => $member_one->id,
                'id_parent' => $member_two->id,
                'creation_date' => '2026-12-29 10:00:00'
            ]);
            $this->zdb->execute($insert);
            $body = $this->exportTable(\Galette\Entity\Adherent::PARENTS_TABLE);
            $this->assertStringStartsWith(CsvOut::UTF8_BOM . '"id_adh";"id_parent";"can_edit";"creation_date"', $body);
            $this->assertStringContainsString('"' . $member_one->id . '";"' . $member_two->id . '";', $body);
            $body = $this->exportTable(\Galette\Entity\DynamicFieldsHandle::TABLE);
            $this->assertStringContainsString('"staff value"', $body);
            $this->assertStringContainsString('"administrators value"', $body);
            $body = $this->exportTable(\Galette\Entity\Document::TABLE);
            foreach (array_keys($documents) as $filename) {
                $this->assertStringContainsString('"' . $filename . '"', $body);
            }
            $this->login->logOut();

            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertTrue($this->login->isStaff());
            $this->assertFalse($this->login->isAdmin());
            $body = $this->exportTable(\Galette\Entity\Adherent::TABLE);
            $this->assertStringStartsWith(CsvOut::UTF8_BOM . '"id_adh";', $body);
            $this->assertStringContainsString('"info_public_adh"', $body);
            $this->assertStringNotContainsString('"info_adh"', $body);
            $this->assertStringNotContainsString('mdp_adh', $body);
            $this->assertStringNotContainsString('$2y$', $body);
            $body = $this->exportTable(\Galette\Entity\DynamicFieldsHandle::TABLE);
            $this->assertStringContainsString('"staff value"', $body);
            $this->assertStringNotContainsString('"administrators value"', $body);
            $body = $this->exportTable(\Galette\Entity\Document::TABLE);
            $this->assertStringContainsString('"staff.pdf"', $body);
            $this->assertStringNotContainsString('"admin.pdf"', $body);
            $this->assertStringNotContainsString('"nobody.pdf"', $body);
            $this->login->logOut();
        } finally {
            $fields_config->installInit();
            $fields_config->load();
            $tables = [
                \Galette\Entity\Adherent::TABLE,
                \Galette\Entity\DynamicFieldsHandle::TABLE,
                \Galette\Entity\Document::TABLE
            ];
            foreach ($tables as $table) {
                $path = CsvOut::DEFAULT_DIRECTORY . PREFIX_DB . $table . '_table.csv';
                if (file_exists($path)) {
                    unlink($path);
                }
            }
        }
        $this->resetStaffStatus($staff_member, $member_one);
    }

    /**
     * Test tables exports require to be allowed to see their data
     */
    public function testDoExportTablesPermissions(): void
    {
        $member_one = $this->getMemberOne();
        $staff_member = $this->getStaffMember($member_one);
        $mdata = $this->dataAdherentOne();

        $this->logSuperAdmin();
        $field = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'On members');
        $this->storeDynamicValues([[(int)$member_one->id, $field, 1, 'member value']]);
        $this->login->logOut();

        $tables_csv = $this->container->get(\Galette\IO\TablesCsv::class);
        $values = PREFIX_DB . \Galette\Entity\DynamicFieldsHandle::TABLE;
        $tables = [
            'member:read' => ['adherents', 'socials', 'members_parents'],
            'contribution:read' => ['cotisations', 'payments_schedules'],
            'transaction:read' => ['transactions'],
            'group:read' => ['groups', 'groups_members', 'groups_managers'],
            'config:templates' => ['texts', 'pdfmodels']
        ];

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $all = $tables_csv->getTables();
        $this->assertCount(1, $this->zdb->execute($tables_csv->getSelect($values)));
        foreach ($tables as $permission => $names) {
            $names = array_map(static fn(string $name): string => PREFIX_DB . $name, $names);
            $this->assertSame([], array_diff($names, $all));

            $this->revokeFromRole(\Galette\Access\Roles::STAFF, $permission);
            $this->assertSame($names, array_values(array_diff($all, $tables_csv->getTables())));
            $this->assertCount(
                $permission === 'member:read' ? 0 : 1,
                $this->zdb->execute($tables_csv->getSelect($values))
            );

            $request = $this->createRequest('doExport', [], 'POST')->withParsedBody(['export_tables' => [$names[0]]]);
            $this->assertSame(301, $this->app->handle($request)->getStatusCode());
            $this->expectFlashData([]);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to export unknown table ' . $names[0]);

            $this->grantToRole(\Galette\Access\Roles::STAFF, $permission);
        }
        $this->assertSame($all, $tables_csv->getTables());

        //links to parents follow the visibility of the field that names them
        $fields_config = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $set_visibility = function (int $visibility) use ($fields_config): void {
            $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
            $update->set(['visible' => $visibility])->where([
                'table_name' => \Galette\Entity\Adherent::TABLE,
                'field_id' => 'parent_id'
            ]);
            $this->zdb->execute($update);
            $fields_config->load();
        };
        $default = (int)$fields_config->getVisibilities()['parent_id'];
        try {
            $set_visibility(\Galette\Entity\FieldsConfig::ADMIN);
            $this->assertSame(
                [PREFIX_DB . \Galette\Entity\Adherent::PARENTS_TABLE],
                array_values(array_diff($all, $tables_csv->getTables()))
            );
            //as their identifier, they are kept for those who manage members when nobody can see the field
            $set_visibility(\Galette\Entity\FieldsConfig::NOBODY);
            $this->assertSame($all, $tables_csv->getTables());
        } finally {
            $set_visibility($default);
        }
        $this->login->logOut();
        $this->resetStaffStatus($staff_member, $member_one);
    }

    /**
     * Test tables exports from former versions are neither listed nor served
     */
    public function testFormerTablesExports(): void
    {
        $former = PREFIX_DB . \Galette\Entity\Adherent::TABLE . '_full.csv';
        //only names of former tables exports are concerned
        $other = 'members_full.csv';
        $contents = '"id_adh"' . "\r\n" . '"1"' . "\r\n";
        try {
            foreach ([$former, $other] as $file) {
                file_put_contents(CsvOut::DEFAULT_DIRECTORY . $file, $contents);
            }

            $this->logSuperAdmin();
            $body = (string)$this->app->handle($this->createRequest('export'))->getBody();
            $this->assertStringNotContainsString($former, $body);
            $this->assertStringContainsString($other, $body);

            $request = $this->createRequest('getCsv', ['type' => 'export', 'file' => $former]);
            $test_response = $this->app->handle($request);
            $this->assertSame(404, $test_response->getStatusCode());
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                'A request has been made to get a former table export named `' . $former . '`.'
            );

            $request = $this->createRequest('getCsv', ['type' => 'export', 'file' => $other]);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertSame($contents, (string)$test_response->getBody());

            //files are kept on disk
            $this->assertFileExists(CsvOut::DEFAULT_DIRECTORY . $former);
            $this->login->logOut();
        } finally {
            foreach ([$former, $other] as $file) {
                if (file_exists(CsvOut::DEFAULT_DIRECTORY . $file)) {
                    unlink(CsvOut::DEFAULT_DIRECTORY . $file);
                }
            }
        }
    }

    /**
     * Test do export (doExport, get file, remove file)
     */
    public function testDoExport(): void
    {
        $route_name = 'doExport';
        $request = $this->createRequest($route_name, [], 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();

        //no table to export
        $request = $request->withParsedBody(['export_tables' => []]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('export')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        //empty table
        $request = $request->withParsedBody(['export_tables' => ['galette_groups']]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('export')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['warning_detected' => ['Table galette_groups is empty, and has not been exported.']]);

        //populate table
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Group one' . $this->seed);
        $this->assertTrue($group->store());
        $group_one_id = $group->getId();
        $group_one_creation_date = (new DateTime($group->getCreationDate(formatted: false)))->format('Y-m-d H:i:s');
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('Group two' . $this->seed);
        $this->assertTrue($group->store());
        $group_two_id = $group->getId();
        $group_two_creation_date = (new DateTime($group->getCreationDate(formatted: false)))->format('Y-m-d H:i:s');

        //rewrite first group, so it is no longer the first row stored: exports are ordered
        $update = $this->zdb->update(\Galette\Entity\Group::TABLE);
        $update->set(['group_name' => 'Group one' . $this->seed])->where([\Galette\Entity\Group::PK => $group_one_id]);
        $this->zdb->execute($update);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('export')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'written_exports' => [
                sprintf(
                    '<a href="%s">%s</a>',
                    $this->routeparser->urlFor('getCsv', ['type' => 'export', 'file' => 'galette_groups_table.csv']),
                    'galette_groups (galette_groups_table.csv)'
                )
            ]
        ]);

        //get file
        $route_name = 'getCsv';
        $route_arguments = ['type' => 'export', 'file' => 'galette_groups_table.csv'];
        $get_request = $this->createRequest($route_name, $route_arguments, 'GET');
        $test_response = $this->app->handle($get_request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="galette_groups_table.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);
        $body = (string)$test_response->getBody();
        $this->assertSame(
            sprintf(
                "%s%s\r\n%s\r\n%s\r\n",
                CsvOut::UTF8_BOM,
                '"id_group";"group_name";"creation_date";"parent_group"',
                '"' . $group_one_id . '";"Group one' . $this->seed . '";"' . $group_one_creation_date . '";""',
                '"' . $group_two_id . '";"Group two' . $this->seed . '";"' . $group_two_creation_date . '";""'
            ),
            $body
        );

        //run parameted example export
        $request = $request->withParsedBody(['export_parameted' => ['cotisations']]);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('export')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'written_exports' => [
                sprintf(
                    '<a href="%s">%s</a>',
                    $this->routeparser->urlFor('getCsv', ['type' => 'export', 'file' => 'galette_cotisations.csv']),
                    'Cotisations (galette_cotisations.csv)'
                )
            ]
        ]);

        $route_arguments['file'] = 'galette_cotisations.csv';
        $get_request = $this->createRequest($route_name, $route_arguments, 'GET');
        $test_response = $this->app->handle($get_request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="galette_cotisations.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);
        $body = (string)$test_response->getBody();
        $this->assertSame(
            sprintf(
                "%s%s\r\n",
                CsvOut::UTF8_BOM,
                '"Name";"Surname";"Town";"Amount";"Begin date";"End date"'
            ),
            $body
        );

        $this->login->logOut();
    }

    /**
     * Test file removal routes
     */
    public function testFileRemoval(): void
    {
        $filename = 'galette_cotisations.csv';

        $route_name = 'removeCsv';
        $route_arguments = ['type' => 'export', 'file' => $filename];
        $request = $this->createRequest($route_name, $route_arguments);
        $do_route_name = 'doRemoveCsv';
        $do_request = $this->createRequest($do_route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        $test_response = $this->app->handle($do_request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();

        //create export file
        //run parameted example export
        $create_request = $this->createRequest('doExport', [], 'POST');
        $create_request = $create_request->withParsedBody(['export_parameted' => ['cotisations']]);
        $test_response = $this->app->handle($create_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('export')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'written_exports' => [
                sprintf(
                    '<a href="%s">%s</a>',
                    $this->routeparser->urlFor('getCsv', ['type' => 'export', 'file' => $filename]),
                    'Cotisations (galette_cotisations.csv)'
                )
            ]
        ]);

        //test agian removal call
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'Remove export file ' . $filename,
            $body
        );

        $test_response = $this->app->handle($do_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Removal has not been confirmed!']]);

        $do_request = $do_request->withParsedBody(['confirm' => 'on']);
        $test_response = $this->app->handle($do_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['\'' . $filename . '\' file has been removed from disk.']]);

        //make sure file no longer exists
        $route_name = 'getCsv';
        $route_arguments = ['type' => 'import', 'file' => $filename];
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->assertEquals(404, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'A request has been made to get a CSV file named `' . $filename . '` that does not exists');
        $this->expectFlashData([]);

        //Call delete once again, should fail as file does not exist anymore (also test a JSON response
        $do_request = $do_request->withParsedBody(['confirm' => 'on', 'ajax' => 'true']);
        $test_response = $this->app->handle($do_request);
        $this->assertSame(['Content-Type' => ['application/json']], $test_response->getHeaders());
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, $filename . ' does not exists, no way to remove it!');
        $this->expectFlashData(['error_detected' => ['Cannot remove \'' . $filename . '\' from disk :/']]);
        $body = (string)$test_response->getBody();
        $this->assertSame(
            json_encode(
                [
                    'success'  => false
                ]
            ),
            $body
        );
    }

    /**
     * Test import page
     */
    public function testImportPage(): void
    {
        $route_name = 'import';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'Imports',
            $body
        );

        //what to do with homonyms is asked along with files, and remembered
        $file = \Galette\IO\CsvIn::DEFAULT_DIRECTORY . 'test-homonyms-choice.csv';
        $this->assertGreaterThan(0, file_put_contents($file, "\"nom_adh\"\r\n"));
        $this->session->import_homonyms = \Galette\IO\CsvIn::HOMONYMS_SKIP;
        $test_response = $this->app->handle($request);
        unlink($file);
        unset($this->session->import_homonyms);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="homonyms"', $body);
        $this->assertStringContainsString('<option value="skip" selected="selected">', $body);

        $this->preferences->pref_bool_dedup_check = false;
        $this->assertGreaterThan(0, file_put_contents($file, "\"nom_adh\"\r\n"));
        $test_response = $this->app->handle($request);
        unlink($file);
        $this->preferences->pref_bool_dedup_check = true;
        $this->assertStringNotContainsString('name="homonyms"', (string)$test_response->getBody());

        $this->login->logOut();
    }

    /**
     * Test getFile route
     */
    public function testGetFile(): void
    {
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $filename = 'testfile-' . $this->seed . '.csv';

        $route_name = 'getCsv';
        $route_arguments = ['type' => 'import', 'file' => $filename];
        $request = $this->createRequest($route_name, $route_arguments, 'GET');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertEquals(404, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'A request has been made to get a CSV file named `' . $filename . '` that does not exists');
        $this->expectFlashData([]);
        $this->login->logOut();

        //simple member should not be allowed to access this page
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->login->logOut();

        $staff_member = $this->getStaffMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->resetStaffStatus($staff_member, $member_one);
        $this->assertEquals(404, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'A request has been made to get a CSV file named `' . $filename . '` that does not exists');
        $this->expectFlashData([]);
        $this->login->logOut();

        //create file
        $filepath = GALETTE_IMPORTS_PATH . $filename;
        $contents = '"col1";"col2";"col3"\r\n"val1";"val2";"val3"';
        $this->assertSame(strlen($contents), file_put_contents($filepath, $contents));

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        unlink($filepath);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="' . $filename . '"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);

        $body = (string)$test_response->getBody();
        $this->assertSame($contents, $body);
        $this->login->logOut();
    }

    /**
     * Test imports and exports files require the permission of their type
     */
    public function testFilesTypePermission(): void
    {
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $import = 'import-' . $this->seed . '.csv';
        $export = 'export-' . $this->seed . '.csv';
        $this->assertSame(6, file_put_contents(GALETTE_IMPORTS_PATH . $import, '"col1"'));
        $this->assertSame(6, file_put_contents(GALETTE_EXPORTS_PATH . $export, '"col1"'));

        $get = fn(string $type, string $file) => $this->app->handle(
            $this->createRequest('getCsv', ['type' => $type, 'file' => $file])
        );
        $remove = fn(string $type, string $file) => $this->app->handle(
            $this->createRequest('doRemoveCsv', ['type' => $type, 'file' => $file], 'POST')
                ->withParsedBody(['confirm' => 'on'])
        );
        $refused = function ($test_response): void {
            $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
        };

        try {
            //exports only
            $this->grantToRole(\Galette\Access\Roles::MEMBER, 'data:export');
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($this->login->isStaff());
            $refused($get('import', $import));
            $refused($remove('import', $import));
            $this->assertFileExists(GALETTE_IMPORTS_PATH . $import);
            $this->assertSame(200, $get('export', $export)->getStatusCode());
            $this->login->logOut();

            //imports only
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'data:export');
            $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:import');
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $refused($get('export', $export));
            $refused($remove('export', $export));
            $this->assertFileExists(GALETTE_EXPORTS_PATH . $export);
            $this->assertSame(200, $get('import', $import)->getStatusCode());
            $remove('import', $import);
            $this->expectFlashData(['success_detected' => ['\'' . $import . '\' file has been removed from disk.']]);
            $this->assertFileDoesNotExist(GALETTE_IMPORTS_PATH . $import);
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['data:export', 'member:import']);
            foreach ([GALETTE_IMPORTS_PATH . $import, GALETTE_EXPORTS_PATH . $export] as $path) {
                if (file_exists($path)) {
                    unlink($path);
                }
            }
            $this->login->logOut();
        }
    }

    /**
     * Test import model page
     */
    public function testImportModelPage(): void
    {
        $route_name = 'importModel';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments);

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'CSV import model',
            $body
        );
        //no group, groups cannot be imported
        $this->assertStringNotContainsString('id="field_groups"', $body);

        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName('A group');
        $this->assertTrue($group->store());
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('id="field_groups"', $body);
        $this->assertStringContainsString('id="field_groups_managed"', $body);
        $this->login->logOut();
    }

    /**
     * Test import model routes (store, get)
     */
    public function testImportModel(): void
    {
        $get_route_name = 'getImportModel';
        $get_request = $this->createRequest($get_route_name);

        $store_route_name = 'storeImportModel';
        $store_request = $this->createRequest($store_route_name, [], 'POST');

        //get default model
        $test_response = $this->app->handle($get_request);
        $this->expectLogin($test_response);

        $test_response = $this->app->handle($store_request);
        $this->expectLogin($test_response);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($get_request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="galette_import_model.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);

        $body = (string)$test_response->getBody();
        $this->assertSame(
            CsvOut::UTF8_BOM . '"nom_adh";"prenom_adh";"ddn_adh";"adresse_adh";"cp_adh";"ville_adh";"pays_adh";"tel_adh";"gsm_adh";"email_adh";"prof_adh";"pseudo_adh";"societe_adh";"login_adh";"date_crea_adh";"id_statut";"info_public_adh";"info_adh"',
            trim($body)
        );

        //change model
        $new_fields = ["nom_adh", "ddn_adh", "email_adh"];
        $store_request = $store_request->withParsedBody(
            [
                'fields' => $new_fields
            ]
        );
        $store_response = $this->app->handle($store_request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('importModel')]], $store_response->getHeaders());
        $this->assertSame(301, $store_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Import model has been successfully stored :)']]);

        //check model has been changed
        $test_response = $this->app->handle($get_request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="galette_import_model.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);

        $body = (string)$test_response->getBody();
        $this->assertSame(
            CsvOut::UTF8_BOM . '"' . implode('";"', $new_fields) . '"',
            trim($body)
        );

        //fields that are not offered by the model editor are not stored
        $store_request = $store_request->withParsedBody(
            [
                'fields' => ['id_adh', 'nom_adh', 'not_a_field', 'email_adh']
            ]
        );
        $store_response = $this->app->handle($store_request);
        $this->assertSame(301, $store_response->getStatusCode());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'attempted to store non importable field "id_adh" in import model'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'attempted to store non importable field "not_a_field" in import model'
        );
        $this->expectFlashData(['success_detected' => ['Import model has been successfully stored :)']]);

        $test_response = $this->app->handle($get_request);
        $this->expectOK($test_response, $expected_headers);
        $this->assertSame(
            CsvOut::UTF8_BOM . '"nom_adh";"email_adh"',
            trim((string)$test_response->getBody())
        );

        //displaying the page does not remove the model
        $test_response = $this->app->handle(
            $this->createRequest(route_name: 'importModel', query_params: ['remove' => 'true'])
        );
        $this->expectOK($test_response);
        $this->assertStringContainsString(
            'formaction="' . $this->routeparser->urlFor('removeImportModel') . '"',
            (string)$test_response->getBody()
        );
        $test_response = $this->app->handle($get_request);
        $this->assertSame(
            CsvOut::UTF8_BOM . '"nom_adh";"email_adh"',
            trim((string)$test_response->getBody())
        );

        //remove model, back to defaults
        $remove_request = $this->createRequest('removeImportModel', [], 'POST');
        $this->expectRedirect($this->app->handle($remove_request), $this->routeparser->urlFor('importModel'));
        $test_response = $this->app->handle($get_request);
        $this->assertStringContainsString('"prenom_adh"', (string)$test_response->getBody());

        $this->login->logOut();
        $this->expectLogin($this->app->handle($remove_request));
    }

    /**
     * Test members CSV export
     */
    public function testMembersExport(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());
        unset($this->session->$filter_name);
        $member_one = $this->getMemberOne();

        $route_name = 'csv-memberslist';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again from filters
        $this->logSuperAdmin();
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id)];
        $this->session->$filter_name = $filters;

        $test_response = $this->app->handle($request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="filtered_memberslist.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '"Member id";"Status";"Name";"First name";"Company";"Nickname";"Title";"Birth date";"Gender";"Address";"Zip Code";"City";"Region";"Country";"Phone";"Mobile phone";"E-Mail";"Other information (admin)";"Other information";"Profession";"Username";"Creation date";"Modification date";"Account";"Galette Admin";"Freed of dues";"Be visible on public pages";"Due date";"Language";"Birthplace";"Id GNUpg (GPG)";"fingerprint";"Member number";"Groups";"Managed groups";"Parents"' . "\r\n",
            $body
        );
        $now = new DateTime();
        $this->assertStringContainsString(
            '"' . $member_one->id . '";"Non-member";"' . $member_one->name . '";"' . $member_one->surname . '";"";"' . $member_one->nickname . '";"";"' . $member_one->birthdate . '";"Unspecified";"' . $member_one->address . '";"' . $member_one->zipcode . '";"' . $member_one->town . '";"' . $member_one->region . '";"' . $member_one->country . '";"0439153432";"";"' . $member_one->email . '";"";"";"Chef de fabrication";"' . $member_one->login . '";"2020-06-10";"' . $now->format('Y-m-d') . '";"Yes";"No";"No";"Yes";"";"' . $member_one->language . '";"' . $member_one->birth_place . '";"";"' . $member_one->fingerprint . '";"";"";"";""' . "\r\n",
            $body
        );
    }

    /**
     * Test members CSV export values
     */
    public function testMembersExportValues(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());
        unset($this->session->$filter_name);

        $titles = (new \Galette\Repository\Titles($this->zdb))->getList();
        $title = array_key_first($titles);
        $woman = $this->createMember([
            'nom_adh' => 'Exported',
            'prenom_adh' => 'Woman',
            'titre_adh' => $title,
            'sexe_adh' => \Galette\Entity\Adherent::WOMAN,
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        $man = $this->createMember([
            'nom_adh' => 'Exported',
            'prenom_adh' => 'Man',
            'sexe_adh' => \Galette\Entity\Adherent::MAN,
            'fingerprint' => 'FAKER' . $this->seed
        ]);
        //dates set to the default value, and a due date
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set([
            'date_crea_adh' => \Galette\Core\Db::UNSET_DATE,
            'ddn_adh' => \Galette\Core\Db::UNSET_DATE,
            'date_echeance' => '2027-02-03'
        ])->where([\Galette\Entity\Adherent::PK => $woman->id]);
        $this->zdb->execute($update);

        $this->logSuperAdmin();
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($woman->id), self::notNull($man->id)];
        $this->session->$filter_name = $filters;

        $test_response = $this->app->handle($this->createRequest('csv-memberslist', [], 'POST'));
        $this->assertSame(200, $test_response->getStatusCode());
        $lines = array_values(array_filter(explode("\r\n", substr((string)$test_response->getBody(), strlen(CsvOut::UTF8_BOM)))));
        $this->assertCount(3, $lines);
        $labels = array_map(strval(...), str_getcsv(string: $lines[0], separator: ';', enclosure: '"', escape: ''));
        $rows = [];
        foreach (array_slice($lines, 1) as $line) {
            $row = array_combine($labels, str_getcsv(string: $line, separator: ';', enclosure: '"', escape: ''));
            $rows[$row['First name']] = $row;
        }

        $this->assertSame($titles[$title]->short, $rows['Woman']['Title']);
        $this->assertSame('Woman', $rows['Woman']['Gender']);
        $this->assertSame('', $rows['Woman']['Creation date']);
        $this->assertSame('', $rows['Woman']['Birth date']);
        $this->assertSame('2027-02-03', $rows['Woman']['Due date']);
        $this->assertSame('', $rows['Man']['Title']);
        $this->assertSame('Man', $rows['Man']['Gender']);
        $this->assertSame('', $rows['Man']['Due date']);

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test members CSV export without any member selected
     */
    public function testMembersExportWithoutSelection(): void
    {
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());
        unset($this->session->$filter_name);

        $this->logSuperAdmin();
        $request = $this->createRequest('csv-memberslist');
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => ['/members']], $test_response->getHeaders());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'No member was selected, please check at least one name.'
                ]
            ]
        );

        //a selection that matches no member: headers only
        //(0 is not a valid identifier and is now dropped from the selection,
        //so a positive but unknown id is used to keep a non-empty selection)
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [9999999];
        $this->session->$filter_name = $filters;
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $lines = array_filter(explode("\n", (string)$test_response->getBody()));
        $this->assertCount(1, $lines);
        $this->assertStringStartsWith(CsvOut::UTF8_BOM . '"Member id";', $lines[0]);

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test members exports do not share their file, and leave none behind
     */
    public function testMembersExportsAreSeparate(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $existing = scandir(CsvOut::DEFAULT_DIRECTORY);

        //two exports at the same time: both are written before being read
        $exports = [];
        foreach ([$member_one, $member_two] as $member) {
            $filters = new \Galette\Filters\MembersList($this->preferences);
            $filters->selected = [self::notNull($member->id)];
            $export = $this->container->make(\Galette\IO\MembersCsv::class);
            $export->exportMembers($filters);
            $exports[] = $export;
        }
        $this->assertNotSame($exports[0]->getPath(), $exports[1]->getPath());
        $this->assertSame('filtered_memberslist.csv', $exports[0]->getFileName());
        $first = file_get_contents($exports[0]->getPath());
        $this->assertStringContainsString(self::notNull($member_one->email), $first);
        $this->assertStringNotContainsString(self::notNull($member_two->email), $first);
        $this->assertStringContainsString(self::notNull($member_two->email), file_get_contents($exports[1]->getPath()));

        foreach ($exports as $export) {
            $export->removeExport();
            $this->assertSame('', $export->getPath());
        }

        //nothing remains on disk once sent
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id)];
        $this->session->$filter_name = $filters;
        $test_response = $this->app->handle($this->createRequest('csv-memberslist', [], 'POST'));
        $this->assertSame(200, $test_response->getStatusCode());
        $this->assertStringContainsString(self::notNull($member_one->email), (string)$test_response->getBody());
        $this->assertSame($existing, scandir(CsvOut::DEFAULT_DIRECTORY));

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test group managers cannot export members they do not manage
     */
    public function testMembersExportGroupManagerScope(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());

        $this->logGroupManager();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id)];
        $this->session->$filter_name = $filters;

        $request = $this->createRequest('csv-memberslist', [], 'POST');
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('"' . $member_one->id . '";', $body);
        $this->assertStringNotContainsString('"' . $member_two->id . '";', $body);
        $this->assertStringNotContainsString(self::notNull($member_two->email), $body);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 2 member(s), only 1 are accessible or exist.');

        //reading every member does not widen the export
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:read');
        try {
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('"' . $member_one->id . '";', $body);
            $this->assertStringNotContainsString('"' . $member_two->id . '";', $body);
            $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 2 member(s), only 1 are accessible or exist.');
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:read');
        }

        //exports disabled for group managers
        $this->revokeFromRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);
        $test_response = $this->app->handle($request);
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['member:export', 'member:print', 'group:export']);
        $this->assertSame(['Location' => ['/']], $test_response->getHeaders());
        $this->expectFlashData(
            [
                'error_detected' => [
                    'You do not have permission for requested URL.'
                ]
            ]
        );

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test members export only contains the fields of the local export list
     */
    public function testMembersExportLocalFields(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());
        $local_file = GALETTE_CONFIG_PATH . 'local_export_fields.inc.php';
        $this->assertFileDoesNotExist($local_file);

        $managed = $this->logGroupManager();
        $member_one = $this->getMemberOne();
        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id)];
        $this->session->$filter_name = $filters;
        $request = $this->createRequest('csv-memberslist', [], 'POST');

        try {
            //no member field at all
            $this->writeLocalExportFields($local_file, ['groups', 'groups_managed']);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertSame(
                \Galette\IO\CsvOut::UTF8_BOM . '"Groups";"Managed groups"' . "\r\n"
                . '"";"' . $managed->getName() . '"' . "\r\n",
                (string)$test_response->getBody()
            );

            //a member field, without the identifier
            $this->writeLocalExportFields($local_file, ['nom_adh', 'groups']);
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertSame(
                \Galette\IO\CsvOut::UTF8_BOM . '"Name";"Groups"' . "\r\n"
                . '"' . $member_one->name . '";""' . "\r\n",
                (string)$test_response->getBody()
            );
        } finally {
            unlink($local_file);
        }
        //members cannot be ordered on fields that are not exported
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to order by nom_adh while it is not in selected fields.');
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Trying to order by prenom_adh while it is not in selected fields.'
        );

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Write the local export fields list
     *
     * @param string        $path   File path
     * @param array<string> $fields Fields names
     */
    private function writeLocalExportFields(string $path, array $fields): void
    {
        file_put_contents($path, "<?php\n\$fields = " . var_export($fields, return: true) . ";\n");
        if (function_exists('opcache_invalidate')) {
            //file changes within the same second
            opcache_invalidate($path, force: true);
        }
    }

    /**
     * Test parents of members in CSV export
     */
    public function testMembersExportParents(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $child = $this->createMember([
            'nom_adh'       => 'Doe',
            'prenom_adh'    => 'Johny',
            'parents'       => [$member_two->id, $member_one->id],
            'fingerprint'   => 'FAKER' . $this->seed
        ]);
        $parents = [$member_one->id, $member_two->id];
        sort($parents);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($child->id), self::notNull($member_one->id)];
        $this->session->$filter_name = $filters;
        $request = $this->createRequest('csv-memberslist', [], 'POST');

        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('"Managed groups";"Parents"' . "\r\n", $body);
        $this->assertStringContainsString('"";"";"' . implode('|', $parents) . '"' . "\r\n", $body);
        $this->assertStringContainsString('"";"";""' . "\r\n", $body);

        //parents are not exported to who cannot see them
        $update = $this->zdb->update(\Galette\Entity\FieldsConfig::TABLE);
        $update->set(['visible' => \Galette\Entity\FieldsConfig::ADMIN])->where(['field_id' => 'parent_id']);
        $this->zdb->execute($update);
        $fc->load();
        $this->login->logOut();
        $this->getStaffMember($member_one);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        try {
            $this->session->$filter_name = $filters;
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('"Managed groups"' . "\r\n", $body);
            $this->assertStringNotContainsString('"Parents"', $body);
            $this->assertStringNotContainsString(implode('|', $parents), $body);
        } finally {
            $fc->installInit();
            $fc->load();
            unset($this->session->$filter_name);
            $this->login->logOut();
        }
    }

    /**
     * Test members groups in CSV export
     */
    public function testMembersExportGroups(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());

        $managed = $this->logGroupManager();
        $this->login->logOut();
        $member_one = $this->getMemberOne();

        $this->logSuperAdmin();
        $parent = $this->container->make(\Galette\Entity\Group::class);
        $parent->setName('Fédé');
        $this->assertTrue($parent->store());
        $child = $this->container->make(\Galette\Entity\Group::class);
        $child->setName('Section 33');
        $child->setParentGroup((int)$parent->getId());
        $this->assertTrue($child->store());
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups(
            $member_one,
            [
                $child->getId() . '|' . $child->getName(),
                $managed->getId() . '|' . $managed->getName()
            ]
        ));

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id)];
        $this->session->$filter_name = $filters;
        $request = $this->createRequest('csv-memberslist', [], 'POST');

        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('"Member number";"Groups";"Managed groups";"Parents"' . "\r\n", $body);
        $this->assertStringEndsWith(
            '"Fédé / Section 33|Managed by member one";"Managed by member one";""' . "\r\n",
            $body
        );
        $this->login->logOut();

        //group manager only sees groups they manage
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('Section 33', $body);
        $this->assertStringEndsWith(
            '"Managed by member one";"Managed by member one";""' . "\r\n",
            $body
        );

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test members dynamic fields in CSV export
     */
    public function testMembersExportDynamics(): void
    {
        $fc = $this->container->get(\Galette\Entity\FieldsConfig::class);
        $fc->installInit();
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\MembersController::getDefaultFilterName());

        $managed = $this->logGroupManager();
        $this->login->logOut();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();

        $this->logSuperAdmin();
        $this->assertTrue($this->container->make(\Galette\Repository\Groups::class, ['login' => $this->login])->addMemberToGroups(
            $member_one,
            [$managed->getId() . '|' . $managed->getName()]
        ));

        $this->createDynamicField(\Galette\DynamicFields\DynamicField::SEPARATOR, 'Extra');
        $phones = $this->createDynamicField(\Galette\DynamicFields\DynamicField::LINE, 'Phones', ['field_repeat' => 0]);
        $size = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::CHOICE,
            'Size',
            ['fixed_values' => "S\nM\nL"]
        );
        $certificate = $this->createDynamicField(\Galette\DynamicFields\DynamicField::DATE, 'Certificate');
        $volunteer = $this->createDynamicField(\Galette\DynamicFields\DynamicField::BOOLEAN, 'Volunteer');
        $notes = $this->createDynamicField(\Galette\DynamicFields\DynamicField::TEXT, 'Notes');
        $id_card = $this->createDynamicField(\Galette\DynamicFields\DynamicField::FILE, 'ID card');
        $internal = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Internal',
            ['field_perm' => \Galette\Entity\FieldsConfig::STAFF]
        );
        $nobody = $this->createDynamicField(
            \Galette\DynamicFields\DynamicField::LINE,
            'Nobody',
            ['field_perm' => \Galette\Entity\FieldsConfig::NOBODY]
        );

        $member_one_id = self::notNull($member_one->id);
        $member_two_id = self::notNull($member_two->id);
        $values = [
            [$member_one_id, $phones, 1, '0102030405'],
            [$member_one_id, $phones, 2, '0607080910'],
            [$member_one_id, $size, 1, '1'],
            [$member_one_id, $certificate, 1, '2026-03-01'],
            [$member_one_id, $volunteer, 1, '1'],
            [$member_one_id, $notes, 1, "First line\nSecond line"],
            [$member_one_id, $id_card, 1, 'id.pdf'],
            [$member_one_id, $internal, 1, 'secret'],
            [$member_one_id, $nobody, 1, 'hidden'],
            //imported choices may be stored as text
            [$member_two_id, $size, 1, 'XL'],
        ];
        $this->storeDynamicValues($values);

        $filters = new \Galette\Filters\MembersList($this->preferences);
        $filters->selected = [self::notNull($member_one->id), self::notNull($member_two->id)];
        $this->session->$filter_name = $filters;
        $request = $this->createRequest('csv-memberslist', [], 'POST');

        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '"Managed groups";"Parents";"Phones (occurrence 1)";"Phones (occurrence 2)";"Size";"Certificate";'
            . '"Volunteer";"Notes";"ID card";"Internal"' . "\r\n",
            $body
        );
        $this->assertStringNotContainsString('"Extra"', $body);
        $this->assertStringNotContainsString('Nobody', $body);
        $this->assertStringNotContainsString('hidden', $body);
        $this->assertStringContainsString(
            '"0102030405";"0607080910";"M";"2026-03-01";"Yes";"First line' . "\n" . 'Second line";"id.pdf";"secret"'
            . "\r\n",
            $body
        );
        //unchecked booleans are not stored, but still exported
        $this->assertStringContainsString('"";"";"XL";"";"No";"";"";""' . "\r\n", $body);
        $this->login->logOut();

        //group manager does not see staff fields, nor members out of their groups
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isStaff());
        $test_response = $this->app->handle($request);
        $this->assertSame(200, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'requested 2 member(s), only 1 are accessible or exist.');
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('Internal', $body);
        $this->assertStringNotContainsString('secret', $body);
        $this->assertStringNotContainsString('XL', $body);
        $this->assertStringEndsWith(
            '"0102030405";"0607080910";"M";"2026-03-01";"Yes";"First line' . "\n" . 'Second line";"id.pdf"'
            . "\r\n",
            $body
        );

        unset($this->session->$filter_name);
        $this->login->logOut();
    }

    /**
     * Test contributions CSV export
     */
    public function testContributionExport(): void
    {
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName('contributions', ['suffix' => 'csvexport']);
        unset($this->session->$filter_name);
        $this->getMemberOne();

        $route_name = 'csv-contributionslist';
        $request = $this->createRequest($route_name, [], 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again from filters
        $this->logSuperAdmin();
        $this->createContribution();
        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->selected = [$this->contrib->id];
        $this->session->$filter_name = $filters;

        $test_response = $this->app->handle($request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="filtered_contributionslist.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '"Contribution id";"Contributor";"Contribution type";"Amount";"Payment type";"Comments";"Date";"Start date of membership / Date of contribution";"End date of membership";"Transaction ID"',
            $body
        );
        $this->assertStringContainsString(
            '"' . $this->contrib->id . '";"DURAND René";"annual fee";"92.00";"Check";"FAKER20250912171952";"' . $this->contrib->date . '";"' . $this->contrib->begin_date . '";"' . $this->contrib->end_date . '";""',
            $body
        );
    }

    /**
     * Test contributions CSV export names each contribution's member
     */
    public function testContributionsExportMembersNames(): void
    {
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName('contributions', ['suffix' => 'csvexport']);

        $this->logSuperAdmin();
        $names = [];
        $ids = [];
        foreach (['getMemberOne', 'getMemberTwo'] as $getter) {
            $member = $this->$getter();
            //donations in money: no membership period to overlap
            $contrib = $this->createContrib(['id_type_cotis' => 5] + $this->getContribData());
            $ids[] = $contrib->id;
            $names[$contrib->id] = \Galette\Entity\Adherent::getNameWithCase($member->name, $member->surname);
        }
        $this->assertNotSame($names[$ids[0]], $names[$ids[1]]);

        $filters = new \Galette\Filters\ContributionsList($this->preferences);
        $filters->selected = $ids;
        $this->session->$filter_name = $filters;

        $test_response = $this->app->handle($this->createRequest('csv-contributionslist', [], 'POST'));
        $this->assertSame(200, $test_response->getStatusCode());
        $body = (string)$test_response->getBody();
        foreach ($names as $id => $name) {
            $this->assertStringContainsString('"' . $id . '";"' . $name . '";', $body);
        }
    }

    /**
     * Test contributions and scheduled payments CSV exports without selection
     */
    public function testExportsWithoutSelection(): void
    {
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        unset($this->session->{$controller->getFilterName('contributions', ['suffix' => 'csvexport'])});
        unset($this->session->{$controller->getFilterName(
            \Galette\Controllers\Crud\ScheduledPaymentController::getDefaultFilterName(),
            ['suffix' => 'csvexport']
        )});
        $this->logSuperAdmin();

        //nothing selected, as when the session that held the selection has expired
        $exports = [
            'csv-contributionslist' => ['filtered_contributionslist.csv', 'No contribution selected.'],
            'csv-scheduledPaymentslist' => ['filtered_scheduledpaymentslist.csv', 'No scheduled payment selected.'],
        ];
        foreach ($exports as $route_name => [$filename, $log]) {
            $test_response = $this->app->handle($this->createRequest($route_name, [], 'GET'));
            $this->expectLogEntry(\Analog\Analog::INFO, $log);
            $this->expectOK(
                $test_response,
                [
                    'Content-Description' => ['File Transfer'],
                    'Content-Type' => ['text/csv'],
                    'Content-Disposition' => ['attachment;filename="' . $filename . '"'],
                    'Pragma' => ['public'],
                    'Content-Transfer-Encoding' => ['binary'],
                    'Expires' => ['0'],
                    'Cache-Control' => ['must-revalidate']
                ]
            );
        }
        $this->login->logOut();
    }

    /**
     * Test scheduled payment CSV export
     */
    public function testScheduledPaymentExport(): void
    {
        $controller = $this->container->get(\Galette\Controllers\CsvController::class);
        $filter_name = $controller->getFilterName(\Galette\Controllers\Crud\ScheduledPaymentController::getDefaultFilterName(), ['suffix' => 'csvexport']);
        unset($this->session->$filter_name);
        $member_one = $this->getMemberOne();

        $route_name = 'csv-scheduledPaymentslist';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again from filters
        $this->logSuperAdmin();

        $contrib_data = $this->getContribData();
        $contrib_data['type_paiement_cotis'] = \Galette\Entity\PaymentType::SCHEDULED;
        $contrib_data[\Galette\Entity\Adherent::PK] = $member_one->id;
        $this->createContrib($contrib_data);

        $now = new DateTime();
        $data = [
            \Galette\Entity\Contribution::PK => $this->contrib->id,
            'id_paymenttype' => \Galette\Entity\PaymentType::CASH,
            'scheduled_date' => $now->format('Y-m-d'),
            'amount' => 10.0,
            'comment' => 'FAKER' . $this->seed
        ];

        $scheduledPayment = $this->container->make(\Galette\Entity\ScheduledPayment::class);
        $check = $scheduledPayment->check($data);
        if (count($scheduledPayment->getErrors())) {
            var_dump($scheduledPayment->getErrors());
        }
        $this->assertTrue($check);
        $this->assertTrue($scheduledPayment->store());

        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $filters->selected = [self::notNull($scheduledPayment->getId())];
        $this->session->$filter_name = $filters;

        $test_response = $this->app->handle($request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['text/csv'],
            'Content-Disposition' => ['attachment;filename="filtered_scheduledpaymentslist.csv"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);

        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '"Scheduled payment ID";"Contribution ID";"Payment type";"Record date";"Scheduled date";"Amount";"Paid";"Comments"',
            $body
        );
        $this->assertStringContainsString(
            '"' . $scheduledPayment->getId() . '";"' . $this->contrib->id . '";"Cash";"' . $now->format('Y-m-d') . '";"' . $now->format('Y-m-d') . '";"10.00";"0";"FAKER20250912171952"',
            $body
        );
    }

    /**
     * Test upload and import CSV file
     */
    public function testImportFile(): void
    {
        $route_name = 'uploadImportFile';
        $route_arguments = [];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');

        //login is required to access this page
        //Refused from authenticate middleware
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test again once logged-in as superadmin
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('import')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['warning_detected' => ['No file has been uploaded!']]);

        copy(GALETTE_TESTS_PATH . '/fixtures/import_file.csv', sys_get_temp_dir() . '/uploaded_file.csv');
        $uploaded_files = [
            'new_file' => new \Slim\Psr7\UploadedFile(
                sys_get_temp_dir() . '/uploaded_file.csv',
                'uploaded_file.csv',
                'text/csv'
            )
        ];
        $request = $request->withUploadedFiles($uploaded_files);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('import')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Your file has been successfully uploaded!']]);

        //check uploaded file
        $this->assertTrue(file_exists(GALETTE_IMPORTS_PATH . '/uploaded_file.csv'));
        $this->assertSame(
            file_get_contents(GALETTE_TESTS_PATH . '/fixtures/import_file.csv'),
            file_get_contents(GALETTE_IMPORTS_PATH . '/uploaded_file.csv')
        );

        //import file
        $model = new \Galette\Entity\ImportModel();
        $model->setFields(['nom_adh', 'prenom_adh', 'ville_adh', 'fingerprint']);
        $this->assertTrue($model->store($this->zdb));

        $members = $this->container->make(\Galette\Repository\Members::class);
        $this->assertCount(0, $members->getList());

        $route_name = 'doImport';
        $request = $this->createRequest($route_name, [], 'POST');
        $request = $request->withParsedBody(['import_file' => 'uploaded_file.csv']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('import')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['File \'uploaded_file.csv\' has been successfully imported :)']]);

        //2 members in CSV file has been imported
        $this->assertCount(2, $members->getList());

        //remove file
        unlink(GALETTE_IMPORTS_PATH . '/uploaded_file.csv');
        $this->login->logOut();
    }

    /**
     * Test importing groups managers requires to manage members
     */
    public function testImportManagersRequiresMemberManage(): void
    {
        $model = new \Galette\Entity\ImportModel();
        $model->setFields(['nom_adh', 'prenom_adh', \Galette\IO\CsvIn::MANAGED_GROUPS_FIELD]);
        $this->assertTrue($model->store($this->zdb));

        $this->getMemberOne();
        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:import');
        try {
            $mdata = $this->dataAdherentOne();
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

            $request = $this->createRequest('doImport', [], 'POST');
            $request = $request->withParsedBody(['import_file' => 'uploaded_file.csv']);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('import')]], $test_response->getHeaders());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to import groups managers without appropriate permissions');
            $this->expectFlashData([
                'error_detected' => ['You are not allowed to import groups managers; remove that column from the import model.']
            ]);
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:import');
            $this->assertTrue($model->remove($this->zdb));
            $this->login->logOut();
        }
    }

    /**
     * Test importing groups managers requires to manage members of every group
     */
    public function testImportManagersRequiresGlobalMemberManage(): void
    {
        $model = new \Galette\Entity\ImportModel();
        $model->setFields(['nom_adh', 'prenom_adh', \Galette\IO\CsvIn::MANAGED_GROUPS_FIELD]);
        $this->assertTrue($model->store($this->zdb));

        $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:import');
        $this->grantToRole(\Galette\Access\Roles::MANAGER, 'member:manage');
        try {
            //member:manage is granted on the managed group only
            $this->logGroupManager();
            $this->assertTrue($this->container->get(\Galette\Access\AccessControl::class)->can('member:manage'));

            $request = $this->createRequest('doImport', [], 'POST');
            $request = $request->withParsedBody(['import_file' => 'uploaded_file.csv']);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('import')]], $test_response->getHeaders());
            $this->expectLogEntry(\Analog\Analog::WARNING, 'Trying to import groups managers without appropriate permissions');
            $this->expectFlashData([
                'error_detected' => ['You are not allowed to import groups managers; remove that column from the import model.']
            ]);
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:import');
            $this->revokeFromRole(\Galette\Access\Roles::MANAGER, 'member:manage');
            $this->assertTrue($model->remove($this->zdb));
            $this->login->logOut();
        }
    }

    /**
     * Test members and contributions imports are granted apart
     */
    public function testImportsPermissions(): void
    {
        $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $page = $this->createRequest('import');
        $model = $this->createRequest('getContributionsImportModel');
        //import buttons are displayed along with files
        $path = GALETTE_IMPORTS_PATH . 'imports_permissions.csv';
        file_put_contents($path, '"id_adh"');
        $import = fn(string $route) => $this->app->handle(
            $this->createRequest($route, [], 'POST')->withParsedBody(['import_file' => 'missing.csv'])
        );

        try {
            //contributions only
            $this->grantToRole(\Galette\Access\Roles::MEMBER, 'contribution:import');
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->assertFalse($this->login->isStaff());

            $test_response = $this->app->handle($page);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('id="import_contributions"', $body);
            $this->assertStringContainsString('Contributions model', $body);
            $this->assertStringNotContainsString('id="import"', $body);
            $this->assertStringNotContainsString('Configure import model', $body);

            $test_response = $this->app->handle($model);
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertSame(
                ['attachment;filename="galette_contributions_import_model.csv"'],
                $test_response->getHeaders()['Content-Disposition']
            );
            $this->assertSame(
                CsvOut::UTF8_BOM . '"' . implode('";"', \Galette\IO\ContributionsCsvIn::COLUMNS) . "\"\r\n",
                (string)$test_response->getBody()
            );

            $this->expectAuthMiddlewareRefused($import('doImport'));
            $this->expectAuthMiddlewareRefused($this->app->handle($this->createRequest('importModel')));
            $this->expectAuthMiddlewareRefused($this->app->handle($this->createRequest('getImportModel')));
            $this->login->logOut();

            //members only
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'contribution:import');
            $this->grantToRole(\Galette\Access\Roles::MEMBER, 'member:import');
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

            $test_response = $this->app->handle($page);
            $this->expectOK($test_response);
            $body = (string)$test_response->getBody();
            $this->assertStringContainsString('id="import"', $body);
            $this->assertStringContainsString('Configure import model', $body);
            $this->assertStringNotContainsString('id="import_contributions"', $body);
            $this->assertStringNotContainsString('Contributions model', $body);

            $this->expectAuthMiddlewareRefused($import('doImportContributions'));
            $this->expectAuthMiddlewareRefused($this->app->handle($model));
            $this->login->logOut();

            //none
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, 'member:import');
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $this->expectAuthMiddlewareRefused($this->app->handle($page));
            $this->expectAuthMiddlewareRefused($import('doImportContributions'));
            $this->expectAuthMiddlewareRefused($this->app->handle($model));
        } finally {
            $this->revokeFromRole(\Galette\Access\Roles::MEMBER, ['member:import', 'contribution:import']);
            unlink($path);
            $this->login->logOut();
        }
    }

    /**
     * Test contributions import
     */
    public function testContributionsImport(): void
    {
        //file name is displayed escaped
        $file = 'contributions_<import>&.csv';
        $escaped = 'contributions_&lt;import&gt;&amp;.csv';
        $path = GALETTE_IMPORTS_PATH . $file;
        $header = '"id_adh";"id_type_cotis";"montant_cotis"' . "\r\n";
        $member_id = $this->getMemberOne()->id;
        $import = fn(array $post) => $this->app->handle(
            $this->createRequest('doImportContributions', [], 'POST')->withParsedBody($post + ['import_file' => $file])
        );
        $count = function (): int {
            $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
            return $this->zdb->execute($select)->count();
        };

        //login is required
        $this->expectLogin($import([]));

        $this->logSuperAdmin();
        try {
            file_put_contents($path, CsvOut::UTF8_BOM . $header . '"' . $member_id . '";"donation in money";"15"' . "\r\n");
            $this->expectRedirect(
                $import([]),
                $this->routeparser->urlFor('import'),
                ['success_detected' => ['File \'' . $escaped . '\' has been successfully imported: 1 contribution created.']]
            );
            $this->assertSame(1, $count());
            $this->assertNull($this->session->import_file);

            //dry run stores nothing: only the contribution of the previous import, already committed, remains
            file_put_contents($path, $header . '"' . $member_id . '";"donation in money";"16"' . "\r\n");
            $this->expectRedirect(
                $import(['dryrun' => '1']),
                $this->routeparser->urlFor('import'),
                [
                    'success_detected' => [
                        'File \'' . $escaped . '\' can be imported: 1 contribution would be created, nothing has been stored (dry run).'
                    ]
                ]
            );
            $this->assertSame(1, $count());
            $this->assertSame($file, $this->session->import_file);

            //one invalid row: nothing is stored from the file, not even the valid rows around it
            $valid_row = '"' . $member_id . '";"donation in money";"%s"' . "\r\n";
            file_put_contents(
                $path,
                $header . sprintf($valid_row, '17') . '"0";"donation in money";"18"' . "\r\n" . sprintf($valid_row, '19')
            );
            $error = 'Line 3: no member found with id_adh "0"';
            $this->expectRedirect(
                $import([]),
                $this->routeparser->urlFor('import'),
                ['error_detected' => ['An error occurred while importing contributions', $error]]
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, $error);
            $this->assertSame(1, $count());

            //errors are listed, but not all of them
            $errors = [];
            $content = $header;
            for ($line = 2; $line <= 26; $line++) {
                $content .= '"0";"donation in money";"15"' . "\r\n";
                $errors[] = 'Line ' . $line . ': no member found with id_adh "0"';
            }
            file_put_contents($path, $content);
            $this->expectRedirect(
                $import([]),
                $this->routeparser->urlFor('import'),
                [
                    'error_detected' => [
                        'An error occurred while importing contributions',
                        ...array_slice($errors, 0, 20),
                        '... and 5 more errors.'
                    ]
                ]
            );
            foreach ($errors as $error) {
                $this->expectLogEntry(\Analog\Analog::ERROR, $error);
            }
            $this->assertSame(1, $count());
        } finally {
            unlink($path);
            $this->login->logOut();
        }
    }
}
