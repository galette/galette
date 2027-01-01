<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\Entity\FieldsConfig;
use Galette\Entity\Adherent;
use Galette\DynamicFields\DynamicField;
use Galette\IO\CsvOut;
use Galette\Tests\GaletteTestCase;

use function Safe\filesize;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function Safe\unlink;

/**
 * CsvIn tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CsvIn extends GaletteTestCase
{
    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(\Galette\Entity\Group::GROUPSUSERS_TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\Group::GROUPSMANAGERS_TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\Group::TABLE);
        $delete->where('parent_group IS NOT NULL');
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\Group::TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\DynamicFieldsHandle::TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(DynamicField::TABLE);
        $this->zdb->execute($delete);
        //cleanup dynamic translations
        $delete = $this->zdb->delete(\Galette\Core\L10n::TABLE);
        $delete->where([
            'text_orig' => [
                'Dynamic choice field',
                'Dynamic date field',
                'Dynamic text field'
            ]
        ]);
        $this->zdb->execute($delete);

        //remove model
        $delete = $this->zdb->delete(\Galette\Entity\ImportModel::TABLE);
        $this->zdb->execute($delete);
        parent::tearDown();
    }

    /**
     * Import text CSV file
     *
     * @param string[]                                           $fields         Fields name to use at import
     * @param string                                             $file_name      File name
     * @param array<string, string[]>                            $flash_messages Expected flash messages from doImport route
     * @param array<string, array<string, string|int|bool|null>> $members_list   List of faked members data
     * @param ?int                                               $count_before   Count before insertions. Defaults to 0 if null.
     * @param ?int                                               $count_after    Count after insertions. Default to $count_before + count $members_list
     * @param string[]                                           $values         Textual values for dynamic choices fields
     * @param bool                                               $dryrun         Run import in dry run mode
     * @param ?string                                            $homonyms       What to do with homonyms, as posted
     */
    private function doImportFileTest(
        array $fields,
        string $file_name,
        array $flash_messages,
        array $members_list,
        ?int $count_before = null,
        ?int $count_after = null,
        array $values = [],
        bool $dryrun = false,
        ?string $homonyms = null
    ): void {
        $count_before ??= 0;
        $count_after ??= $count_before + count($members_list);

        $this->logSuperAdmin();

        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getList();
        $this->assertCount(
            $count_before,
            $list,
            print_r(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1), return: true)
        );

        $this->getModel($fields);

        //get csv model file to add data in
        $controller = new \Galette\Controllers\CsvController($this->container);
        $this->container->injectOn($controller);

        $response = new \Slim\Psr7\Response();

        $response = $controller->getImportModel($response, $this->container->get(\Galette\Entity\ImportModel::class));
        $csvin = $this->container->get(\Galette\IO\CsvIn::class);

        $this->assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        $this->assertSame(['text/csv'], $headers['Content-Type']);
        $this->assertSame(
            ['attachment;filename="galette_import_model.csv"'],
            $headers['Content-Disposition']
        );

        $csvfile_model = $response->getBody()->__toString();
        $this->assertSame(
            CsvOut::UTF8_BOM . "\"" . implode("\";\"", $fields) . "\"\r\n",
            $csvfile_model
        );

        $contents = $csvfile_model;
        foreach ($members_list as $member) {
            $amember = [];
            foreach ($fields as $field) {
                $amember[$field] = $member[$field];
            }
            $contents .= "\"" . implode("\";\"", $amember) . "\"\r\n";
        }

        $path = GALETTE_CACHE_DIR . $file_name;
        $this->assertGreaterThan(0, file_put_contents($path, $contents));
        $uploaded_file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $path,
            name: $file_name,
            type: 'text/csv',
            size: filesize($path),
            error: UPLOAD_ERR_OK
        );
        $this->assertTrue($csvin->storeFile($uploaded_file));
        $this->assertTrue(file_exists($csvin->getDestDir() . $csvin->getFileName()));

        $post = [
            'import_file'   => $file_name
        ];
        if ($dryrun) {
            $post['dryrun'] = 1;
        }
        if ($homonyms !== null) {
            $post['homonyms'] = $homonyms;
        }

        $rfactory = new \Slim\Psr7\Factory\RequestFactory();
        /** @var \Slim\Psr7\Request $request */
        $request = $rfactory->createRequest('GET', 'http://localhost/models/csv');
        $request = $request->withParsedBody($post);

        $response = $controller->doImports($request, $response);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame($flash_messages, $this->flash_data['slimFlash']);
        $this->flash->clearMessages();

        $members = $this->container->make(\Galette\Repository\Members::class);
        $list = $members->getList();
        $this->assertCount($count_after, $list);

        if ($count_before != $count_after) {
            foreach ($list as $member) {
                if (!isset($members_list[$member->fingerprint])) {
                    continue;
                }
                $this->checkImportedMember(
                    member: $member,
                    created: $members_list[$member->fingerprint],
                    fields: $fields,
                    values: $values
                );
            }
        }

        $this->login->logOut();
    }

    /**
     * Check an imported member values
     *
     * @param mixed                               $member  Imported member, from members list
     * @param array<string, string|int|bool|null> $created Imported values
     * @param array<string>                       $fields  Imported fields
     * @param string[]                            $values  Textual values for dynamic choices fields
     */
    private function checkImportedMember(mixed $member, array $created, array $fields, array $values): void
    {
        foreach ($fields as $field) {
            if (
                in_array(
                    $field,
                    [\Galette\IO\CsvIn::GROUPS_FIELD, \Galette\IO\CsvIn::MANAGED_GROUPS_FIELD, \Galette\IO\CsvIn::PARENTS_FIELD]
                )
            ) {
                //checked by the test itself
                continue;
            }
            if (property_exists($member, $field)) {
                if ($field === \Galette\Entity\Status::PK && $created[$field] === null) {
                    $this->assertNotNull($member->$field);
                } elseif ($field === 'pref_lang' && $created[$field] === null) {
                    $this->assertNotNull($member->$field);
                } else {
                    $this->assertEquals($created[$field], $member->$field);
                }
            } else {
                $this->checkImportedDynamicField(member: (int)$member->id_adh, field: $field, created: $created, values: $values);
            }
        }
    }

    /**
     * Check an imported dynamic field value; a column may target an occurrence
     *
     * @param int                                 $member  Imported member id
     * @param string                              $field   Imported field
     * @param array<string, string|int|bool|null> $created Imported values
     * @param string[]                            $values  Textual values for dynamic choices fields
     */
    private function checkImportedDynamicField(int $member, string $field, array $created, array $values): void
    {
        $matches = [];
        if (!preg_match('/^dynfield_(\d+)(?:_(\d+))?$/', $field, $matches)) {
            throw new \RuntimeException("Unknown field $field");
        }

        $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => $member, 'deps' => ['dynamics' => true]]);
        $val_index = (int)($matches[2] ?? 1);

        $stored = null;
        foreach ($adh->getDynamicFields()->getValues((int)$matches[1]) as $occurrence) {
            if ((int)$occurrence['val_index'] === $val_index) {
                $stored = $occurrence;
                break;
            }
        }

        $expected = [
            'item_id'       => $adh->id,
            'field_form'    => 'adh',
            'val_index'     => $val_index,
            'field_val'     => $created[$field]
        ];
        if (isset($stored['text_val'])) {
            //choice, add textual value
            $expected['text_val'] = $values[$created[$field]];
        }

        $this->assertEquals($expected, $stored);
    }

    /**
     * Test CSV import loading
     */
    public function testImport(): void
    {
        $fields = ['nom_adh', 'ville_adh', 'bool_exempt_adh', 'fingerprint'];
        $file_name = 'test-import-atoum.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $members_list = $this->getMemberData1();
        $count_before = 0;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //missing name
        $file_name = 'test-import-atoum-noname.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Field nom_adh is required, but missing in row 3'
            ]
        ];

        $members_list = $this->getMemberData2NoName();
        $count_before = 10;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Field nom_adh is required, but missing in row 3');

        //test status import
        $fields = ['nom_adh', 'ville_adh', 'fingerprint', \Galette\Entity\Status::PK];
        $file_name = 'test-import-status-ko.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Status 42 does not exists!'
            ]
        ];
        $members_list = [
            'FAKER_STATUS' => [
                'nom_adh' => 'Status tests name',
                'ville_adh' => 'Status tests city',
                'fingerprint' => 'FAKER_STATUS',
                \Galette\Entity\Status::PK => 42 //non-existing status
            ]
        ];
        $count_before = 10;
        $count_after = 10;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Status 42 does not exists!');

        $members_list['FAKER_STATUS'][\Galette\Entity\Status::PK] = 1; //existing status
        $file_name = 'test-import-status-ok.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $count_after = 11;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //create with default status
        $members_list = [
            'FAKER_DEF_STATUS' => [
                'nom_adh' => 'Member with default status',
                'ville_adh' => 'Member with default status city',
                'fingerprint' => 'FAKER_DEF_STATUS',
                \Galette\Entity\Status::PK => null //no specified status
            ]
        ];
        $file_name = 'test-import-default-status.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $count_before = 11;
        $count_after = 12;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //check created member
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->where(['fingerprint' => 'FAKER_DEF_STATUS']);
        $result = self::notNull($this->zdb->execute($select)->current());
        $this->assertSame(
            $this->preferences->pref_statut ?? \Galette\Entity\Status::DEFAULT_STATUS,
            (int)$result[\Galette\Entity\Status::PK]
        );

        //test title import
        $fields = ['nom_adh', 'ville_adh', 'fingerprint', 'titre_adh'];
        $file_name = 'test-import-title-ko.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Title 42 does not exists!'
            ]
        ];
        $members_list = [
            'FAKER_TITLE' => [
                'nom_adh' => 'Title tests name',
                'ville_adh' => 'Status tests city',
                'fingerprint' => 'FAKER_TITLE',
                'titre_adh' => 42 //non-existing title
            ]
        ];
        $count_before = 12;
        $count_after = 12;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Title 42 does not exists!');

        $members_list['FAKER_TITLE']['titre_adh'] = \Galette\Entity\Title::MR; //existing title
        $file_name = 'test-import-title-ok.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $count_after = 13;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //test email unicity
        $fields = ['nom_adh', 'email_adh', 'fingerprint'];
        $file_name = 'test-import-email-duplicate.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Email address mail@domain.com is already used! (from another member in import)'
            ]
        ];
        $members_list = [
            'FAKER_MAIL_1' => [
                'nom_adh' => 'Member email 1',
                'email_adh' => 'mail@domain.com',
                'fingerprint' => 'FAKER_MAIL_1'
            ],
            'FAKER_MAIL_12' => [
                'nom_adh' => 'Member email 2',
                'email_adh' => 'mail@domain.com',
                'fingerprint' => 'FAKER_MAIL_2'
            ]
        ];
        $count_before = 13;
        $count_after = 13;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Email address mail@domain.com is already used! (from another member in import)'
        );

        $file_name = 'test-import-email-ok.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $members_list = [
            'FAKER_MAIL_1' => [
                'nom_adh' => 'Member email 1',
                'email_adh' => 'mail@domain.com',
                'fingerprint' => 'FAKER_MAIL_1'
            ]
        ];
        $count_before = 13;
        $count_after = 14;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //get created member
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->where(['fingerprint' => 'FAKER_MAIL_1']);
        $result = self::notNull($this->zdb->execute($select)->current());
        $this->assertSame('mail@domain.com', $result['email_adh']);

        $file_name = 'test-import-email-duplicate-again.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Email address mail@domain.com is already used! (from member ' . $result['id_adh'] . ')'
            ]
        ];
        $members_list = [
            'FAKER_MAIL_12' => [
                'nom_adh' => 'Member email 2',
                'email_adh' => 'mail@domain.com',
                'fingerprint' => 'FAKER_MAIL_2'
            ]
        ];
        $count_before = 14;
        $count_after = 14;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            'Email address mail@domain.com is already used! (from member ' . $result['id_adh'] . ')'
        );

        //test lang import
        $fields = ['nom_adh', 'ville_adh', 'fingerprint', 'pref_lang'];
        $file_name = 'test-import-lang-ko.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Unknown lang (NO_EX)'
            ]
        ];
        $members_list = [
            'FAKER_LANG' => [
                'nom_adh' => 'Lang tests name',
                'ville_adh' => 'Lang tests city',
                'fingerprint' => 'FAKER_LANG',
                'pref_lang' => 'NO_EX' //non-existing lang
            ]
        ];
        $count_before = 14;
        $count_after = 14;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] Unknown lang (NO_EX)'
        );

        $members_list['FAKER_LANG']['pref_lang'] = 'fr_FR'; //existing title
        $file_name = 'test-import-lang-ok.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $count_after = 15;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //create with default lang
        $members_list = [
            'FAKER_DEF_LANG' => [
                'nom_adh' => 'Member with default lang',
                'ville_adh' => 'Member with default lang city',
                'fingerprint' => 'FAKER_DEF_LANG',
                'pref_lang' => null //no specified lang
            ]
        ];
        $file_name = 'test-import-default-lang.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $count_before = 15;
        $count_after = 16;
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //check created member
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->where(['fingerprint' => 'FAKER_DEF_LANG']);
        $result = self::notNull($this->zdb->execute($select)->current());
        $this->assertSame(
            $this->preferences->pref_lang,
            $result['pref_lang']
        );
    }

    /**
     * Get CSV import model
     *
     * @param string[] $fields Fields list
     */
    protected function getModel(array $fields): \Galette\Entity\ImportModel
    {
        $model = new \Galette\Entity\ImportModel();
        $this->assertTrue($model->remove($this->zdb));

        $model->setFields($fields);
        $this->assertTrue($model->store($this->zdb));
        $this->assertTrue($model->load($this->zdb));
        return $model;
    }

    /**
     * Test dynamic translation has been added properly
     *
     * @param string $text_orig Original text
     * @param string $lang      Lang text has been added in
     */
    protected function checkDynamicTranslation(string $text_orig, string $lang = 'fr_FR.utf8'): void
    {
        $langs = array_keys($this->i18n->getArrayList());
        $select = $this->zdb->select(\Galette\Core\L10n::TABLE);
        $select->columns([
            'text_locale',
            'text_nref',
            'text_trans'
        ]);
        $select->where(['text_orig' => $text_orig]);
        $results = $this->zdb->execute($select);
        $this->assertCount(count($langs), $results);

        foreach ($results as $result) {
            $this->assertTrue(in_array(str_replace('.utf8', '', $result['text_locale']), $langs));
            $this->assertSame(1, (int)$result['text_nref']);
            $this->assertSame(
                ($result['text_locale'] == 'en_US' ? $text_orig : ''),
                $result['text_trans']
            );
        }
    }

    /**
     * Test import with dynamic fields
     */
    public function testImportDynamics(): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic text field',
            'field_perm'        => FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::TEXT,
            'field_required'    => 1,
            'field_repeat'      => 1
        ];

        $df = DynamicField::getFieldType($this->zdb, $field_data['field_type']);

        $stored = $df->store($field_data);
        $error_detected = $df->getErrors();
        $warning_detected = $df->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $df->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $df->getWarnings()));
        //check if dynamic translation has been added
        $this->checkDynamicTranslation($field_data['field_name']);

        $select = $this->zdb->select(DynamicField::TABLE);
        $select->columns(['num' => new \Laminas\Db\Sql\Expression('COUNT(1)')]);
        $result = $this->zdb->executeRow($select);
        $this->assertSame(1, (int)$result->num);

        $fields = ['nom_adh', 'ville_adh', 'dynfield_' . $df->getId(), 'fingerprint'];
        $file_name = 'test-import-atoum-dyn.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $members_list = $this->getMemberData1();
        foreach ($members_list as &$data) {
            $data['dynfield_' . $df->getId()] = 'Dynamic field value for ' . $data['fingerprint'];
        }
        unset($data);
        $count_before = 0;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //missing name
        //$fields does not change from previous
        $file_name = 'test-import-atoum-dyn-noname.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Field nom_adh is required, but missing in row 3'
            ]
        ];
        $members_list = $this->getMemberData2NoName();
        foreach ($members_list as &$data) {
            $data['dynfield_' . $df->getId()] = 'Dynamic field value for ' . $data['fingerprint'];
        }
        unset($data);

        $count_before = 10;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] Field nom_adh is required, but missing in row 3'
        );

        //missing required dynamic field
        //$fields does not change from previous
        $file_name = 'test-import-atoum-dyn-nodyn.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'Missing required field Dynamic text field'
            ]
        ];
        $members_list = $this->getMemberData2();
        $i = 0;
        foreach ($members_list as &$data) {
            //two lines without required dynamic field.
            $data['dynfield_' . $df->getId()] = (($i == 2 || $i == 5) ? ''
                : 'Dynamic field value for ' . $data['fingerprint']);
            ++$i;
        }
        unset($data);

        $count_before = 10;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] Missing required field Dynamic text field'
        );

        //cleanup members and dynamic fields values
        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\DynamicFieldsHandle::TABLE);
        $this->zdb->execute($delete);

        //new dynamic field, of type choice.
        $values = [
            'First value',
            'Second value',
            'Third value'
        ];
        $cfield_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic choice field',
            'field_perm'        => FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::CHOICE,
            'field_required'    => 0,
            'field_repeat'      => 1,
            'fixed_values'      => implode("\n", $values)
        ];

        $cdf = DynamicField::getFieldType($this->zdb, $cfield_data['field_type']);

        $stored = $cdf->store($cfield_data);
        $error_detected = $cdf->getErrors();
        $warning_detected = $cdf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $cdf->getErrors() + $cdf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $cdf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $cdf->getWarnings()));
        //check if dynamic translation has been added
        $this->checkDynamicTranslation($cfield_data['field_name']);

        $select = $this->zdb->select(DynamicField::TABLE);
        $select->columns(['num' => new \Laminas\Db\Sql\Expression('COUNT(1)')]);
        $result = $this->zdb->executeRow($select);
        $this->assertSame(2, (int)$result->num);

        $this->assertSame($values, $cdf->getValues());

        $fields = ['nom_adh', 'ville_adh', 'dynfield_' . $cdf->getId(), 'fingerprint'];
        $file_name = 'test-import-atoum-dyn-cdyn.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $members_list = $this->getMemberData1();
        foreach ($members_list as &$data) {
            //two lines without required dynamic field.
            $data['dynfield_' . $cdf->getId()] = random_int(0, 2);
        }
        unset($data);

        $count_before = 0;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after,
            values: $values
        );

        //cleanup members and dynamic fields values
        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\DynamicFieldsHandle::TABLE);
        $this->zdb->execute($delete);

        //new dynamic field, of type date.
        $cfield_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic date field',
            'field_perm'        => FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::DATE,
            'field_required'    => 0,
            'field_repeat'      => 1
        ];

        $cdf = DynamicField::getFieldType($this->zdb, $cfield_data['field_type']);

        $stored = $cdf->store($cfield_data);
        $error_detected = $cdf->getErrors();
        $warning_detected = $cdf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $cdf->getErrors() + $cdf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $cdf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $cdf->getWarnings()));
        //check if dynamic translation has been added
        $this->checkDynamicTranslation($cfield_data['field_name']);

        $select = $this->zdb->select(DynamicField::TABLE);
        $select->columns(['num' => new \Laminas\Db\Sql\Expression('COUNT(1)')]);
        $result = $this->zdb->executeRow($select);
        $this->assertSame(3, (int)$result->num);


        $fields = ['nom_adh', 'ville_adh', 'dynfield_' . $cdf->getId(), 'fingerprint'];
        $file_name = 'test-import-atoum-cdyn-date.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];
        $members_list = $this->getMemberData1();
        foreach ($members_list as &$data) {
            //two lines without required dynamic field.
            $data['dynfield_' . $cdf->getId()] = $data['date_crea_adh'];
        }
        unset($data);

        $count_before = 0;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );

        //Test with a bad date
        //$fields does not change from previous
        $file_name = 'test-import-atoum-cdyn-baddate.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                '- Wrong date format (Y-m-d) for Dynamic date field!'
            ]
        ];
        $members_list = $this->getMemberData2();
        $i = 0;
        foreach ($members_list as &$data) {
            //two lines without required dynamic field.
            $data['dynfield_' . $cdf->getId()] = (($i == 2 || $i == 5) ? '20200513' : $data['date_crea_adh']);
            ++$i;
        }
        unset($data);

        $count_before = 10;
        $count_after = 10;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] - Wrong date format (Y-m-d) for Dynamic date field!'
        );
    }

    /**
     * Test import of several occurrences of a repeatable dynamic field
     */
    public function testImportDynamicOccurrences(): void
    {
        $field_data = [
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic repeatable dates',
            'field_perm'        => FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::DATE,
            'field_required'    => 0,
            'field_repeat'      => 3
        ];

        $df = DynamicField::getFieldType($this->zdb, $field_data['field_type']);
        $this->assertTrue(
            $df->store($field_data),
            implode(' ', $df->getErrors() + $df->getWarnings())
        );
        $this->assertTrue($df->isRepeatable());
        $this->checkDynamicTranslation($field_data['field_name']);

        $fid = self::notNull($df->getId());
        $fields = ['nom_adh', 'ville_adh', 'dynfield_' . $fid . '_1', 'dynfield_' . $fid . '_2', 'fingerprint'];
        $file_name = 'test-import-atoum-dyn-occurrences.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];

        $members_list = $this->getMemberData1();
        foreach ($members_list as &$data) {
            $data['dynfield_' . $fid . '_1'] = $data['date_crea_adh'];
            $data['dynfield_' . $fid . '_2'] = '2024-06-12';
        }
        unset($data);

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: 0,
            count_after: 10
        );

        //both occurrences made it, and nothing else did
        $this->logSuperAdmin();
        $members = $this->container->make(\Galette\Repository\Members::class);
        foreach ($members->getList() as $member) {
            $adh = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$member->id_adh, 'deps' => ['dynamics' => true]]);
            $this->assertCount(2, $adh->getDynamicFields()->getValues($fid));
        }
        $this->login->logOut();

        //cleanup members and dynamic fields values
        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $this->zdb->execute($delete);
        $delete = $this->zdb->delete(\Galette\Entity\DynamicFieldsHandle::TABLE);
        $this->zdb->execute($delete);

        //a column with no occurrence number still targets the first one
        $fields = ['nom_adh', 'ville_adh', 'dynfield_' . $fid, 'fingerprint'];
        $file_name = 'test-import-atoum-dyn-occurrence-default.csv';
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];

        $members_list = $this->getMemberData1();
        foreach ($members_list as &$data) {
            $data['dynfield_' . $fid] = $data['date_crea_adh'];
        }
        unset($data);

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: 0,
            count_after: 10
        );
    }

    /**
     * Test non existing file
     */
    public function testNoFile(): void
    {
        $cin = $this->container->get(\Galette\IO\CsvIn::class);
        $this->assertSame(
            $cin::INVALID_FILE,
            $cin->import(
                'non-existing-file.csv',
                $this->members_fields,
                $this->members_fields_cats,
                true
            )
        );
        $this->assertSame(
            ['File non-existing-file.csv cannot be open!'],
            $cin->getErrors()
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] File non-existing-file.csv cannot be open!'
        );

        //file name is escaped, errors are displayed as HTML
        $this->assertSame(
            $cin::INVALID_FILE,
            $cin->import(
                '<b>missing</b>.csv',
                $this->members_fields,
                $this->members_fields_cats,
                true
            )
        );
        $this->assertSame(
            ['File &lt;b&gt;missing&lt;/b&gt;.csv cannot be open!'],
            $cin->getErrors()
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] File &lt;b&gt;missing&lt;/b&gt;.csv cannot be open!'
        );
    }

    /**
     * Test a file beginning with a byte order mark
     */
    public function testImportByteOrderMark(): void
    {
        $this->logSuperAdmin();
        $this->getModel(['nom_adh', 'ville_adh', 'fingerprint']);
        $file_name = 'test-import-bom.csv';
        file_put_contents(
            GALETTE_IMPORTS_PATH . $file_name,
            \Galette\IO\CsvOut::UTF8_BOM . '"nom_adh";"ville_adh";"fingerprint"' . "\r\n"
            . '"Durand";"Paris";"FAKER_BOM"' . "\r\n"
        );

        try {
            $cin = $this->container->make(\Galette\IO\CsvIn::class);
            $this->assertTrue(
                $cin->import(
                    $file_name,
                    $this->members_fields,
                    $this->members_fields_cats,
                    false
                )
            );
            $this->assertSame([], $cin->getErrors());

            $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
            $select->where(['nom_adh' => 'Durand', 'ville_adh' => 'Paris']);
            $this->assertCount(1, $this->zdb->execute($select));
        } finally {
            unlink(GALETTE_IMPORTS_PATH . $file_name);
        }
    }

    /**
     * Test files outside the imports directory cannot be imported
     */
    public function testFileOutsideImportsDirectory(): void
    {
        $file_name = 'outside-imports.csv';
        file_put_contents(GALETTE_EXPORTS_PATH . $file_name, "nom_adh\nOutside\n");

        try {
            $paths = [
                '../exports/' . $file_name,
                GALETTE_EXPORTS_PATH . $file_name,
                '..',
                '.'
            ];
            foreach ($paths as $path) {
                $cin = $this->container->make(\Galette\IO\CsvIn::class);
                $this->assertSame(
                    $cin::INVALID_FILE,
                    $cin->import(
                        $path,
                        $this->members_fields,
                        $this->members_fields_cats,
                        true
                    ),
                    $path
                );
                $this->assertSame(
                    [sprintf('File %1$s cannot be open!', $path)],
                    $cin->getErrors()
                );
                $this->expectLogEntry(
                    \Analog\Analog::ERROR,
                    sprintf('[Galette\IO\CsvIn] File %1$s cannot be open!', $path)
                );
            }
        } finally {
            unlink(GALETTE_EXPORTS_PATH . $file_name);
        }
    }

    /**
     * Test a quoted value left open is refused
     */
    public function testUnclosedQuote(): void
    {
        $this->logSuperAdmin();
        $this->getModel(['nom_adh', 'ville_adh', 'fingerprint']);
        $file_name = 'test-unclosed-quote.csv';
        $header = '"nom_adh";"ville_adh";"fingerprint"' . "\r\n";
        $import = function (string $contents) use ($file_name): array {
            file_put_contents(GALETTE_IMPORTS_PATH . $file_name, $contents);
            $cin = $this->container->make(\Galette\IO\CsvIn::class);
            $result = $cin->import(
                $file_name,
                $this->members_fields,
                $this->members_fields_cats,
                true
            );
            return [$result, $cin->getErrors()];
        };

        try {
            //a quoted value may span several lines
            $this->assertSame(
                [true, []],
                $import($header . '"Durand";"Paris";"FAKER' . "\r\n" . 'on two lines"' . "\r\n")
            );

            //a quote within a value that does not begin with one is just a character
            $this->assertSame(
                [true, []],
                $import($header . '"Durand";Paris";"FAKER"' . "\r\n")
            );

            //next lines would be read as part of an unclosed value
            $this->assertSame(
                [\Galette\IO\CsvIn::INVALID_FILE, ['A quoted value is not closed (row 1)']],
                $import($header . '"Durand";"Paris";"FAKER' . "\r\n" . 'Dupont;Lyon;FAKER' . "\r\n")
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, 'A quoted value is not closed (row 1)');

            //an escaped quote does not close a value
            $this->assertSame(
                [\Galette\IO\CsvIn::INVALID_FILE, ['A quoted value is not closed (row 2)']],
                $import(
                    $header . '"Durand";"Paris";"FAKER"' . "\r\n"
                    . '"Dupont";"Lyon";"FAKER\\"' . "\r\n" . 'Martin;Lille;FAKER' . "\r\n"
                )
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, 'A quoted value is not closed (row 2)');
        } finally {
            unlink(GALETTE_IMPORTS_PATH . $file_name);
        }
    }

    /**
     * Test empty file
     */
    public function testEmptyFile(): void
    {
        $fields = ['nom_adh', 'ville_adh', 'fingerprint'];
        $file_name = 'test-empty-file.csv';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                'File is empty!'
            ]
        ];

        $members_list = [];
        $count_before = 0;
        $count_after = 0;

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: $count_before,
            count_after: $count_after
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'File is empty!');
    }

    /**
     * Test members are attached to their parents
     */
    public function testImportParents(): void
    {
        $this->seed = 95842354;
        $one = self::notNull($this->getMemberOne()->id);
        $two = self::notNull($this->getMemberTwo()->id);
        $fields = ['nom_adh', 'fingerprint', \Galette\IO\CsvIn::PARENTS_FIELD];

        //models made when a member had a single parent name the column parent_id
        $this->assertSame(
            ['nom_adh', \Galette\IO\CsvIn::PARENTS_FIELD],
            $this->getModel(['nom_adh', 'parent_id'])->getFields()
        );

        //parents are members that exist
        $file_name = 'test-import-parents-unknown.csv';
        $errors = [
            'someone is not the identifier of a member, it cannot be a parent!',
            'Member 999999 does not exist, it cannot be a parent!'
        ];
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'error_detected' => ['File does not comply with requirements.', ...$errors]
            ],
            members_list: [
                'FAKER_PARENTS_1' => [
                    'nom_adh' => 'Unknown parents',
                    'fingerprint' => 'FAKER_PARENTS_1',
                    'parents' => $one . '|someone|999999'
                ]
            ],
            count_before: 2,
            count_after: 2
        );
        foreach ($errors as $error) {
            $this->expectLogEntry(\Analog\Analog::ERROR, $error);
        }

        $file_name = 'test-import-parents.csv';
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'success_detected' => [
                    "File '$file_name' has been successfully imported :)"
                ]
            ],
            members_list: [
                'FAKER_PARENTS_1' => [
                    'nom_adh' => 'Two parents',
                    'fingerprint' => 'FAKER_PARENTS_1',
                    'parents' => $two . ' | ' . $one
                ],
                'FAKER_PARENTS_2' => [
                    'nom_adh' => 'One parent',
                    'fingerprint' => 'FAKER_PARENTS_2',
                    'parents' => (string)$two
                ],
                'FAKER_PARENTS_3' => [
                    'nom_adh' => 'No parent',
                    'fingerprint' => 'FAKER_PARENTS_3',
                    'parents' => ''
                ]
            ],
            count_before: 2,
            count_after: 5
        );

        $select = $this->zdb->select(\Galette\Entity\Adherent::PARENTS_TABLE, 'links');
        $select->join(
            ['children' => PREFIX_DB . \Galette\Entity\Adherent::TABLE],
            'links.' . \Galette\Entity\Adherent::PK . '=children.' . \Galette\Entity\Adherent::PK,
            ['nom_adh']
        )->order(['children.nom_adh', 'links.id_parent']);
        $parents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $parents[$row->nom_adh][] = (int)$row->id_parent;
        }
        $both = [$one, $two];
        sort($both);
        $this->assertSame(['One parent' => [$two], 'Two parents' => $both], $parents);
    }

    /**
     * Test members are attached to groups
     */
    public function testImportGroups(): void
    {
        $fede = $this->createGroup('Fédé');
        $fede_33 = $this->createGroup('Section 33', $fede);
        $fede_47 = $this->createGroup('Section 47', $fede);
        $other = $this->createGroup('Other');
        $other_33 = $this->createGroup('Section 33', $other);

        $fields = ['nom_adh', 'fingerprint', 'groups', 'groups_managed'];

        //same name under two parents
        $file_name = 'test-import-groups-ambiguous.csv';
        $error = 'Several groups are named "Section 33" (row 1), use the full name of one of them: '
            . 'Fédé / Section 33, Other / Section 33';
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'error_detected' => [
                    'File does not comply with requirements.',
                    $error
                ]
            ],
            members_list: [
                'FAKER_GROUPS_1' => [
                    'nom_adh' => 'Ambiguous',
                    'fingerprint' => 'FAKER_GROUPS_1',
                    'groups' => 'Section 33',
                    'groups_managed' => ''
                ]
            ],
            count_before: 0,
            count_after: 0
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, $error);

        //unknown group
        $file_name = 'test-import-groups-unknown.csv';
        $error = 'Group "Section 99" does not exist (row 2)';
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'error_detected' => [
                    'File does not comply with requirements.',
                    $error
                ]
            ],
            members_list: [
                'FAKER_GROUPS_1' => [
                    'nom_adh' => 'Known',
                    'fingerprint' => 'FAKER_GROUPS_1',
                    'groups' => 'Section 47',
                    'groups_managed' => ''
                ],
                'FAKER_GROUPS_2' => [
                    'nom_adh' => 'Unknown',
                    'fingerprint' => 'FAKER_GROUPS_2',
                    'groups' => 'Section 47|Section 99',
                    'groups_managed' => ''
                ]
            ],
            count_before: 0,
            count_after: 0
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, $error);

        $members_list = [
            'FAKER_GROUPS_1' => [
                'nom_adh' => 'Two groups',
                'fingerprint' => 'FAKER_GROUPS_1',
                'groups' => 'Fédé / Section 33 | Section 47',
                'groups_managed' => ''
            ],
            'FAKER_GROUPS_2' => [
                'nom_adh' => 'Manager',
                'fingerprint' => 'FAKER_GROUPS_2',
                'groups' => 'Other / Section 33',
                'groups_managed' => 'Other / Section 33|Other'
            ],
            'FAKER_GROUPS_3' => [
                'nom_adh' => 'No group',
                'fingerprint' => 'FAKER_GROUPS_3',
                'groups' => '',
                'groups_managed' => ''
            ]
        ];

        //dry run stores nothing
        $file_name = 'test-import-groups-dryrun.csv';
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'success_detected' => [
                    "File '$file_name' can be imported, nothing has been stored (dry run)."
                ]
            ],
            members_list: $members_list,
            count_before: 0,
            count_after: 0,
            dryrun: true
        );
        $this->assertSame([], $this->getGroupsMembers(\Galette\Entity\Group::GROUPSUSERS_TABLE));
        $this->assertSame([], $this->getGroupsMembers(\Galette\Entity\Group::GROUPSMANAGERS_TABLE));

        $file_name = 'test-import-groups.csv';
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'success_detected' => [
                    "File '$file_name' has been successfully imported :)"
                ]
            ],
            members_list: $members_list,
            count_before: 0,
            count_after: 3
        );

        $this->assertSame(
            [
                'Manager' => [$other_33],
                'Two groups' => [$fede_33, $fede_47]
            ],
            $this->getGroupsMembers(\Galette\Entity\Group::GROUPSUSERS_TABLE)
        );
        $this->assertSame(
            ['Manager' => [$other, $other_33]],
            $this->getGroupsMembers(\Galette\Entity\Group::GROUPSMANAGERS_TABLE)
        );
    }

    /**
     * Create a group
     *
     * @param string $name   Group name
     * @param ?int   $parent Parent group id
     *
     * @return int Created group id
     */
    private function createGroup(string $name, ?int $parent = null): int
    {
        $group = $this->container->make(\Galette\Entity\Group::class);
        $group->setName($name);
        if ($parent !== null) {
            $group->setParentGroup($parent);
        }
        $this->assertTrue($group->store());
        return (int)$group->getId();
    }

    /**
     * Get groups ids per member name from a groups members or managers table
     *
     * @param string $table Table name
     *
     * @return array<string, int[]>
     */
    private function getGroupsMembers(string $table): array
    {
        $select = $this->zdb->select($table, 'g');
        $select->join(
            ['a' => PREFIX_DB . Adherent::TABLE],
            'a.' . Adherent::PK . '=g.' . Adherent::PK,
            ['nom_adh']
        );

        $list = [];
        foreach ($this->zdb->execute($select) as $row) {
            $list[$row->nom_adh][] = (int)$row->{\Galette\Entity\Group::PK};
        }
        foreach ($list as &$ids) {
            sort($ids);
        }
        ksort($list);
        return $list;
    }

    /**
     * Test a failure while storing rolls back the whole file
     */
    public function testImportRollback(): void
    {
        //both rows pass the file check, the second one fails once the first is stored
        $fields = ['nom_adh', 'login_adh', 'fingerprint'];
        $file_name = 'test-import-rollback.csv';
        $members_list = [
            'FAKER_ROLLBACK_1' => [
                'nom_adh' => 'First',
                'login_adh' => 'samelogin',
                'fingerprint' => 'FAKER_ROLLBACK_1'
            ],
            'FAKER_ROLLBACK_2' => [
                'nom_adh' => 'Second',
                'login_adh' => 'samelogin',
                'fingerprint' => 'FAKER_ROLLBACK_2'
            ]
        ];
        $flash_messages = [
            'error_detected' => [
                'An error occurred while importing members',
                'An error occurred storing member at row 2 (SECOND ):',
                '- This username is already in use, please choose another one!'
            ]
        ];

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: 0,
            count_after: 0
        );
        //rolled back to its savepoint: the test transaction survives
        $this->assertTrue($this->zdb->inTransaction());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Some errors has been thew attempting to edit/store a member');
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred storing member at row 2 (SECOND ):');
        $this->expectLogEntry(\Analog\Analog::ERROR, '- This username is already in use, please choose another one!');
    }

    /**
     * Test values completed when members are stored
     */
    public function testImportStoredValues(): void
    {
        $fields = ['nom_adh', 'login_adh', 'societe_adh', 'date_crea_adh', 'mdp_adh', 'bool_admin_adh', 'activite_adh', 'fingerprint'];
        $file_name = 'test-import-stored-values.csv';
        //keys do not match fingerprints: imported values are checked here, not compared one by one
        $members_list = [
            'stored' => [
                'nom_adh' => 'Stored',
                'login_adh' => 'stored_login',
                'societe_adh' => 'Stored company',
                'date_crea_adh' => ' ',
                'mdp_adh' => 'Imported password 1!',
                'bool_admin_adh' => '',
                'activite_adh' => '',
                'fingerprint' => 'FAKER_STORED'
            ]
        ];
        $flash_messages = [
            'success_detected' => ["File '$file_name' has been successfully imported :)"]
        ];

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list
        );

        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->where(['login_adh' => 'stored_login']);
        $row = self::notNull($this->zdb->execute($select)->current());
        $member = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$row->id_adh]);

        $this->assertSame('Stored company', $member->company_name);
        $this->assertTrue($member->isCompany());
        $this->assertTrue(password_verify('Imported password 1!', $row->mdp_adh));
        $this->assertSame((new \Safe\DateTime())->format('Y-m-d'), $row->date_crea_adh);
        $this->assertFalse($member->isAdmin());
        $this->assertFalse($member->isActive());
    }

    /**
     * Test rows with the same name as a member, or as a previous row
     */
    public function testImportHomonyms(): void
    {
        $this->seed = 95842354;
        $member = $this->getMemberOne();

        $fields = ['nom_adh', 'prenom_adh', 'login_adh', 'fingerprint'];
        $members_list = [
            'FAKER_HOMONYM_1' => [
                'nom_adh' => 'DURAND',
                'prenom_adh' => 'rene',
                'login_adh' => 'homonym_1',
                'fingerprint' => 'FAKER_HOMONYM_1'
            ],
            'FAKER_HOMONYM_2' => [
                'nom_adh' => 'Martin',
                'prenom_adh' => 'Paul',
                'login_adh' => 'homonym_2',
                'fingerprint' => 'FAKER_HOMONYM_2'
            ],
            'FAKER_HOMONYM_3' => [
                'nom_adh' => 'paul',
                'prenom_adh' => 'MARTIN',
                'login_adh' => 'homonym_3',
                'fingerprint' => 'FAKER_HOMONYM_3'
            ]
        ];
        $warnings = [
            'Row 1 (DURAND Rene) has the same name as: DURAND René (#' . $member->id . ')',
            'Row 3 (PAUL Martin) has the same name as: row 2'
        ];

        //stopped by default, as in dry run
        foreach ([true, false] as $dryrun) {
            $this->doImportFileTest(
                fields: $fields,
                file_name: 'test-import-homonyms-' . (int)$dryrun . '.csv',
                flash_messages: [
                    'warning_detected' => $warnings,
                    'error_detected' => [
                        'Some rows have the same name as a member or as a previous row: choose to skip them, or to import them anyway.'
                    ]
                ],
                members_list: $members_list,
                count_before: 1,
                count_after: 1,
                dryrun: $dryrun
            );
        }

        //skipped
        $file_name = 'test-import-homonyms-skip.csv';
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'warning_detected' => [...$warnings, '2 rows have been skipped.'],
                'success_detected' => ["File '$file_name' has been successfully imported :)"]
            ],
            members_list: $members_list,
            count_before: 1,
            count_after: 2,
            homonyms: \Galette\IO\CsvIn::HOMONYMS_SKIP
        );
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns(['login_adh'])->where->like('fingerprint', 'FAKER_HOMONYM_%');
        $logins = [];
        foreach ($this->zdb->execute($select) as $row) {
            $logins[] = $row->login_adh;
        }
        $this->assertSame(['homonym_2'], $logins);

        //imported anyway
        $file_name = 'test-import-homonyms-anyway.csv';
        $members_list = ['FAKER_HOMONYM_4' => ['login_adh' => 'homonym_4', 'fingerprint' => 'FAKER_HOMONYM_4'] + $members_list['FAKER_HOMONYM_1']];
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'warning_detected' => [$warnings[0]],
                'success_detected' => ["File '$file_name' has been successfully imported :)"]
            ],
            members_list: $members_list,
            count_before: 2,
            count_after: 3,
            homonyms: \Galette\IO\CsvIn::HOMONYMS_IMPORT
        );

        //not checked when turned off
        $this->preferences->pref_bool_dedup_check = false;
        $file_name = 'test-import-homonyms-off.csv';
        $members_list = ['FAKER_HOMONYM_5' => ['login_adh' => 'homonym_5', 'fingerprint' => 'FAKER_HOMONYM_5'] + $members_list['FAKER_HOMONYM_4']];
        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: [
                'success_detected' => ["File '$file_name' has been successfully imported :)"]
            ],
            members_list: $members_list,
            count_before: 3,
            count_after: 4
        );
        $this->preferences->pref_bool_dedup_check = true;
    }

    /**
     * Test an import cannot update an existing member
     */
    public function testImportCannotUpdateExistingMember(): void
    {
        $this->seed = 95842354;
        $member = $this->getMemberOne();
        $login = $member->login;
        $email = $member->email;

        $fields = ['id_adh', 'nom_adh', 'login_adh', 'email_adh', 'fingerprint'];
        $file_name = 'test-import-id-adh.csv';
        $members_list = [
            'FAKER_ID_ADH' => [
                'id_adh' => $member->id,
                'nom_adh' => 'Takeover',
                'login_adh' => 'takeover_login',
                'email_adh' => 'takeover@example.com',
                'fingerprint' => 'FAKER_ID_ADH'
            ]
        ];
        $error = 'Import model cannot contain the member identifier, existing members cannot be updated by an import.';
        $flash_messages = [
            'error_detected' => [
                'File does not comply with requirements.',
                $error
            ]
        ];

        $this->doImportFileTest(
            fields: $fields,
            file_name: $file_name,
            flash_messages: $flash_messages,
            members_list: $members_list,
            count_before: 1,
            count_after: 1
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, $error);

        $reloaded = $this->container->make(\Galette\Entity\Adherent::class, ['args' => (int)$member->id]);
        $this->assertSame($login, $reloaded->login);
        $this->assertSame($email, $reloaded->email);
        $this->assertSame($member->name, $reloaded->name);
    }

    /**
     * Test missing columns
     */
    public function testMissingColumn(): void
    {
        $csvin = $this->container->get(\Galette\IO\CsvIn::class);

        $fields = ['nom_adh', 'ville_adh', 'fingerprint'];
        $file_name = 'test-import-missing-column.csv';
        $this->getModel($fields);

        $contents = "\"" . implode("\";\"", $fields) . "\"\r\n";
        $fields = ['nom_adh', 'fingerprint'];
        $members_list = $this->getMemberData1();

        foreach ($members_list as $member) {
            $amember = [];
            foreach ($fields as $field) {
                $amember[$field] = $member[$field];
            }
            $contents .= "\"" . implode("\";\"", $amember) . "\"\r\n";
        }

        $path = GALETTE_CACHE_DIR . $file_name;
        $this->assertGreaterThan(0, file_put_contents($path, $contents));
        $uploaded_file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $path,
            name: $file_name,
            type: 'text/csv',
            size: filesize($path),
            error: UPLOAD_ERR_OK
        );
        $this->assertTrue($csvin->storeFile($uploaded_file));
        $this->assertTrue(file_exists($csvin->getDestDir() . $csvin->getFileName()));

        $this->assertSame(
            $csvin::INVALID_FILE,
            $csvin->import(
                $file_name,
                $this->members_fields,
                $this->members_fields_cats,
                true
            )
        );
        $this->assertSame(
            ['Fields count mismatch... There should be 3 fields and there are 2 (row 1)'],
            $csvin->getErrors()
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] Fields count mismatch... There should be 3 fields and there are 2 (row 1)'
        );

        $csvin = $this->container->get(\Galette\IO\CsvIn::class);
        $file_name = 'test-import-missing-column-headers.csv';
        $fields = ['nom_adh', 'fingerprint'];
        $members_list = $this->getMemberData1();

        $contents = "\"" . implode("\";\"", $fields) . "\"\r\n";
        foreach ($members_list as $member) {
            $amember = [];
            foreach ($fields as $field) {
                $amember[$field] = $member[$field];
            }
            $contents .= "\"" . implode("\";\"", $amember) . "\"\r\n";
        }

        $path = GALETTE_CACHE_DIR . $file_name;
        $this->assertGreaterThan(0, file_put_contents($path, $contents));
        $uploaded_file = new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $path,
            name: $file_name,
            type: 'text/csv',
            size: filesize($path),
            error: UPLOAD_ERR_OK
        );
        $this->assertTrue($csvin->storeFile($uploaded_file));
        $this->assertTrue(file_exists($csvin->getDestDir() . $csvin->getFileName()));

        $this->assertSame(
            $csvin::INVALID_FILE,
            $csvin->import(
                $file_name,
                $this->members_fields,
                $this->members_fields_cats,
                true
            )
        );
        $this->assertSame(
            ['Fields count mismatch... There should be 3 fields and there are 2 (row 0)'],
            $csvin->getErrors()
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            '[Galette\IO\CsvIn] Fields count mismatch... There should be 3 fields and there are 2 (row 0)'
        );
    }

    /**
     * Get first set of member data
     *
     * @return array<string, array<string, string|int|bool|null>>
     */
    private function getMemberData1(): array
    {
        return [
            'FAKER_0' =>  [
                'nom_adh' => 'Boucher',
                'prenom_adh' => 'Roland',
                'ville_adh' => 'Dumas',
                'cp_adh' => '61276',
                'adresse_adh' => '5, chemin de Meunier',
                'email_adh' => 'remy44@lopez.net',
                'login_adh' => 'jean36',
                'mdp_adh' => 'HM~OCSl[]UkZp%Y',
                'mdp_adh2' => 'HM~OCSl[]UkZp%Y',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => true,
                'bool_display_info' => false,
                'sexe_adh' => 1,
                'prof_adh' => 'Technicien géomètre',
                'titre_adh' => null,
                'ddn_adh' => '1914-03-22',
                'lieu_naissance' => 'Laurent-sur-Guyot',
                'pseudo_adh' => 'tgonzalez',
                'pays_adh' => null,
                'tel_adh' => '+33 8 93 53 99 52',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-03-09',
                'pref_lang' => 'br',
                'fingerprint' => 'FAKER_0',
            ],
            'FAKER_1' =>   [
                'nom_adh' => 'Lefebvre',
                'prenom_adh' => 'François',
                'ville_adh' => 'Laine',
                'cp_adh' => '53977',
                'adresse_adh' => '311, rue de Costa',
                'email_adh' => 'astrid64@masse.fr',
                'login_adh' => 'olivier.pierre',
                'mdp_adh' => '.4y/J>yN_QUh7Bw@NW>)',
                'mdp_adh2' => '.4y/J>yN_QUh7Bw@NW>)',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => false,
                'sexe_adh' => 2,
                'prof_adh' => 'Conseiller relooking',
                'titre_adh' => null,
                'ddn_adh' => '1989-10-31',
                'lieu_naissance' => 'Collet',
                'pseudo_adh' => 'agnes.evrard',
                'pays_adh' => null,
                'tel_adh' => '0288284193',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2019-11-29',
                'pref_lang' => 'oc',
                'fingerprint' => 'FAKER_1',
            ],
            'FAKER_2' =>   [
                'nom_adh' => 'Lemaire',
                'prenom_adh' => 'Georges',
                'ville_adh' => 'Teixeira-sur-Mer',
                'cp_adh' => '40141',
                'adresse_adh' => 'place Guillaume',
                'email_adh' => 'lefort.vincent@club-internet.fr',
                'login_adh' => 'josette46',
                'mdp_adh' => '(IqBaAIR4mRx',
                'mdp_adh2' => '(IqBaAIR4mRx',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 0,
                'prof_adh' => 'Assistant logistique',
                'titre_adh' => null,
                'ddn_adh' => '1935-09-07',
                'lieu_naissance' => 'Ponsboeuf',
                'pseudo_adh' => 'fgay',
                'pays_adh' => null,
                'tel_adh' => '+33 7 45 45 19 81',
                'activite_adh' => true,
                'id_statut' => 8,
                'date_crea_adh' => '2019-02-03',
                'pref_lang' => 'uk',
                'fingerprint' => 'FAKER_2',
            ],
            'FAKER_3' =>   [
                'nom_adh' => 'Paul',
                'prenom_adh' => 'Thibaut',
                'ville_adh' => 'Mallet-sur-Prevost',
                'cp_adh' => '50537',
                'adresse_adh' => '246, boulevard Daniel Mendes',
                'email_adh' => 'ihamel@pinto.fr',
                'login_adh' => 'josephine.fabre',
                'mdp_adh' => '`2LrQcb9Utgm=Y\\S$',
                'mdp_adh2' => '`2LrQcb9Utgm=Y\\S$',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 0,
                'prof_adh' => 'Aide à domicile',
                'titre_adh' => null,
                'ddn_adh' => '1961-09-17',
                'lieu_naissance' => 'Gomez',
                'pseudo_adh' => 'chauvin.guillaume',
                'pays_adh' => 'Hong Kong',
                'tel_adh' => '+33 5 48 57 32 28',
                'activite_adh' => true,
                'id_statut' => 1,
                'date_crea_adh' => '2017-11-20',
                'pref_lang' => 'nb_NO',
                'fingerprint' => 'FAKER_3',
                'societe_adh' => 'Jacques',
                'is_company' => true,
            ],
            'FAKER_4' =>   [
                'nom_adh' => 'Pascal',
                'prenom_adh' => 'Isaac',
                'ville_adh' => 'Jourdanboeuf',
                'cp_adh' => '93966',
                'adresse_adh' => '5, boulevard de Boucher',
                'email_adh' => 'valerie.becker@gmail.com',
                'login_adh' => 'lucie08',
                'mdp_adh' => '|%+wtMW{l4mRx',
                'mdp_adh2' => '|%+wtMW{l4mRx',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Bruiteur',
                'titre_adh' => null,
                'ddn_adh' => '1953-12-11',
                'lieu_naissance' => 'Foucher',
                'pseudo_adh' => 'sauvage.dorothee',
                'pays_adh' => 'Bangladesh',
                'tel_adh' => '+33 4 75 14 66 56',
                'activite_adh' => false,
                'id_statut' => 9,
                'date_crea_adh' => '2018-08-16',
                'pref_lang' => 'en_US',
                'fingerprint' => 'FAKER_4',
            ],
            'FAKER_5' =>   [
                'nom_adh' => 'Morvan',
                'prenom_adh' => 'Joseph',
                'ville_adh' => 'Noel',
                'cp_adh' => '05069',
                'adresse_adh' => 'place de Barthelemy',
                'email_adh' => 'claunay@tele2.fr',
                'login_adh' => 'marthe.hoarau',
                'mdp_adh' => '\'C?}vJAU>:-iE',
                'mdp_adh2' => '\'C?}vJAU>:-iE',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Opérateur du son',
                'titre_adh' => null,
                'ddn_adh' => '1938-05-11',
                'lieu_naissance' => 'Beguedan',
                'pseudo_adh' => 'andre.guillou',
                'pays_adh' => null,
                'tel_adh' => '09 26 70 06 55',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2018-09-28',
                'pref_lang' => 'ca',
                'fingerprint' => 'FAKER_5',
            ],
            'FAKER_6' =>   [
                'nom_adh' => 'Lebreton',
                'prenom_adh' => 'Emmanuelle',
                'ville_adh' => 'Lefevre',
                'cp_adh' => '29888',
                'adresse_adh' => '98, rue Moulin',
                'email_adh' => 'zacharie77@ruiz.fr',
                'login_adh' => 'marianne.collin',
                'mdp_adh' => '=jG{wyE4mRx',
                'mdp_adh2' => '=jG{wyE4mRx',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Galeriste',
                'titre_adh' => null,
                'ddn_adh' => '2001-02-01',
                'lieu_naissance' => 'Berthelot',
                'pseudo_adh' => 'ferreira.rene',
                'pays_adh' => 'Tuvalu',
                'tel_adh' => '+33 (0)7 47 56 89 70',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2018-01-13',
                'pref_lang' => 'es',
                'fingerprint' => 'FAKER_6',
            ],
            'FAKER_7' =>   [
                'nom_adh' => 'Maurice',
                'prenom_adh' => 'Capucine',
                'ville_adh' => 'Renaultdan',
                'cp_adh' => '59 348',
                'adresse_adh' => '56, avenue Grenier',
                'email_adh' => 'didier.emmanuel@tiscali.fr',
                'login_adh' => 'william.herve',
                'mdp_adh' => '#7yUz#qToZ\'',
                'mdp_adh2' => '#7yUz#qToZ\'',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Cintrier-machiniste',
                'titre_adh' => null,
                'ddn_adh' => '1984-04-17',
                'lieu_naissance' => 'Rolland',
                'pseudo_adh' => 'roger27',
                'pays_adh' => 'Antilles néerlandaises',
                'tel_adh' => '0922523762',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-02-13',
                'pref_lang' => 'br',
                'fingerprint' => 'FAKER_7',
                'societe_adh' => 'Mace',
                'is_company' => true,
            ],
            'FAKER_8' =>   [
                'nom_adh' => 'Hubert',
                'prenom_adh' => 'Lucy',
                'ville_adh' => 'Lagarde',
                'cp_adh' => '22 829',
                'adresse_adh' => '3, rue Pénélope Marie',
                'email_adh' => 'zoe02@morvan.com',
                'login_adh' => 'bernard.agathe',
                'mdp_adh' => '@9di}eJyc"0s_d(',
                'mdp_adh2' => '@9di}eJyc"0s_d(',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 2,
                'prof_adh' => 'Facteur',
                'titre_adh' => null,
                'ddn_adh' => '2008-01-13',
                'lieu_naissance' => 'Ribeiro',
                'pseudo_adh' => 'julien.isabelle',
                'pays_adh' => 'Mexique',
                'tel_adh' => '0809527977',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2019-06-26',
                'pref_lang' => 'de_DE',
                'fingerprint' => 'FAKER_8',
            ],
            'FAKER_9' =>   [
                'nom_adh' => 'Goncalves',
                'prenom_adh' => 'Corinne',
                'ville_adh' => 'LesageVille',
                'cp_adh' => '15728',
                'adresse_adh' => '18, rue de Pinto',
                'email_adh' => 'julien.clement@dbmail.com',
                'login_adh' => 'xavier.nicolas',
                'mdp_adh' => '<W0XdOj2Gp|@;W}gWh]',
                'mdp_adh2' => '<W0XdOj2Gp|@;W}gWh]',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Eleveur de volailles',
                'titre_adh' => null,
                'ddn_adh' => '2013-09-12',
                'lieu_naissance' => 'Breton',
                'pseudo_adh' => 'louis.pruvost',
                'pays_adh' => null,
                'tel_adh' => '+33 (0)6 80 24 46 58',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-08-09',
                'pref_lang' => 'br',
                'fingerprint' => 'FAKER_9',
            ]
        ];
    }

    /**
     * Get second set of member data
     * two lines without name.
     *
     * @return array<string, array<string, string|int|bool|null>>
     */
    private function getMemberData2(): array
    {
        return  [
            'FAKER_0' =>  [
                'nom_adh' => 'Goncalves',
                'prenom_adh' => 'Margot',
                'ville_adh' => 'Alves',
                'cp_adh' => '76254',
                'adresse_adh' => '43, impasse Maurice Imbert',
                'email_adh' => 'guillou.richard@yahoo.fr',
                'login_adh' => 'suzanne.mathieu',
                'mdp_adh' => 'Thihk2z04mRx',
                'mdp_adh2' => 'Thihk2z04mRx',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 2,
                'prof_adh' => 'Cueilleur de cerises',
                'titre_adh' => null,
                'ddn_adh' => '2020-04-24',
                'lieu_naissance' => 'Poulain-les-Bains',
                'pseudo_adh' => 'olivier.roux',
                'pays_adh' => 'République Dominicaine',
                'tel_adh' => '08 95 04 73 14',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-07-31',
                'pref_lang' => 'ca',
                'fingerprint' => 'FAKER_0',
            ],
            'FAKER_1' =>  [
                'nom_adh' => 'Da Silva',
                'prenom_adh' => 'Augustin',
                'ville_adh' => 'Perrin-sur-Masson',
                'cp_adh' => '31519',
                'adresse_adh' => '154, place Boulay',
                'email_adh' => 'marc60@moreno.fr',
                'login_adh' => 'hoarau.maryse',
                'mdp_adh' => '\\9Si%r/FAmz.HE4!{Q\\',
                'mdp_adh2' => '\\9Si%r/FAmz.HE4!{Q\\',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 2,
                'prof_adh' => 'Séismologue',
                'titre_adh' => null,
                'ddn_adh' => '1988-06-26',
                'lieu_naissance' => 'Martel',
                'pseudo_adh' => 'hchevalier',
                'pays_adh' => 'Kiribati',
                'tel_adh' => '04 55 49 80 92',
                'activite_adh' => true,
                'id_statut' => 1,
                'date_crea_adh' => '2020-06-02',
                'pref_lang' => 'fr_FR',
                'fingerprint' => 'FAKER_1',
            ],
            'FAKER_2' =>  [
                'nom_adh' => 'Doe',
                'prenom_adh' => 'Laetitia',
                'ville_adh' => 'SimonBourg',
                'cp_adh' => '90351',
                'adresse_adh' => '147, chemin de Chauvet',
                'email_adh' => 'jean.joseph@pinto.fr',
                'login_adh' => 'marianne.bourgeois',
                'mdp_adh' => '[oT:"ExE',
                'mdp_adh2' => '[oT:"ExE',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 0,
                'prof_adh' => 'Porteur de hottes',
                'titre_adh' => null,
                'ddn_adh' => '2010-03-13',
                'lieu_naissance' => 'Gallet',
                'pseudo_adh' => 'abarre',
                'pays_adh' => 'Kirghizistan',
                'tel_adh' => '07 47 63 11 31',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-10-28',
                'pref_lang' => 'ar',
                'fingerprint' => 'FAKER_2',
            ],
            'FAKER_3' =>  [
                'nom_adh' => 'Cordier',
                'prenom_adh' => 'Olivier',
                'ville_adh' => 'Lacroixboeuf',
                'cp_adh' => '58 787',
                'adresse_adh' => '77, place Gilbert Perrier',
                'email_adh' => 'adelaide07@yahoo.fr',
                'login_adh' => 'riou.sebastien',
                'mdp_adh' => '%"OC/UniE46',
                'mdp_adh2' => '%"OC/UniE46',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => false,
                'sexe_adh' => 2,
                'prof_adh' => 'Oenologue',
                'titre_adh' => null,
                'ddn_adh' => '2010-10-08',
                'lieu_naissance' => 'Leger',
                'pseudo_adh' => 'frederique.bernier',
                'pays_adh' => null,
                'tel_adh' => '+33 2 50 03 01 12',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-08-14',
                'pref_lang' => 'ar',
                'fingerprint' => 'FAKER_3',
            ],
            'FAKER_4' =>  [
                'nom_adh' => 'Robert',
                'prenom_adh' => 'Grégoire',
                'ville_adh' => 'Delannoy-sur-Mer',
                'cp_adh' => '41185',
                'adresse_adh' => '15, boulevard de Pierre',
                'email_adh' => 'normand.matthieu@orange.fr',
                'login_adh' => 'guilbert.louis',
                'mdp_adh' => 'y(,HodJF*j',
                'mdp_adh2' => 'y(,HodJF*j',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 2,
                'prof_adh' => 'Mannequin détail',
                'titre_adh' => null,
                'ddn_adh' => '1974-05-14',
                'lieu_naissance' => 'Barbe-sur-Laurent',
                'pseudo_adh' => 'stoussaint',
                'pays_adh' => 'Îles Mineures Éloignées des États-Unis',
                'tel_adh' => '+33 (0)1 30 50 01 54',
                'activite_adh' => true,
                'id_statut' => 3,
                'date_crea_adh' => '2018-12-05',
                'pref_lang' => 'it_IT',
                'fingerprint' => 'FAKER_4',
                'societe_adh' => 'Chretien Martineau S.A.',
                'is_company' => true,
            ],
            'FAKER_5' =>   [
                'nom_adh' => 'Doe',
                'prenom_adh' => 'Charles',
                'ville_adh' => 'Charpentier-sur-Lebrun',
                'cp_adh' => '99129',
                'adresse_adh' => '817, chemin de Bonnin',
                'email_adh' => 'guillou.augustin@live.com',
                'login_adh' => 'dominique80',
                'mdp_adh' => '~g??E0HE$A>2"e*C7+Kw',
                'mdp_adh2' => '~g??E0HE$A>2"e*C7+Kw',
                'bool_admin_adh' => true,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 0,
                'prof_adh' => 'Commandant de police',
                'titre_adh' => null,
                'ddn_adh' => '2007-03-26',
                'lieu_naissance' => 'Boutin',
                'pseudo_adh' => 'virginie.jacquet',
                'pays_adh' => null,
                'tel_adh' => '0393209420',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2018-02-17',
                'pref_lang' => 'fr_FR',
                'fingerprint' => 'FAKER_5',
            ],
            'FAKER_6' =>  [
                'nom_adh' => 'Thierry',
                'prenom_adh' => 'Louis',
                'ville_adh' => 'Henry',
                'cp_adh' => '98 144',
                'adresse_adh' => '383, avenue Éléonore Bouchet',
                'email_adh' => 'bernard.elodie@orange.fr',
                'login_adh' => 'ubreton',
                'mdp_adh' => 'lTBT@,hsE`co?C2=',
                'mdp_adh2' => 'lTBT@,hsE`co?C2=',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => false,
                'sexe_adh' => 2,
                'prof_adh' => 'Endocrinologue',
                'titre_adh' => null,
                'ddn_adh' => '1994-07-19',
                'lieu_naissance' => 'Pagesdan',
                'pseudo_adh' => 'diallo.sebastien',
                'pays_adh' => null,
                'tel_adh' => '+33 5 72 28 24 81',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-03-16',
                'pref_lang' => 'en_US',
                'fingerprint' => 'FAKER_6',
            ],
            'FAKER_7' =>   [
                'nom_adh' => 'Delattre',
                'prenom_adh' => 'Susanne',
                'ville_adh' => 'Roche-les-Bains',
                'cp_adh' => '37 104',
                'adresse_adh' => '44, rue Suzanne Guilbert',
                'email_adh' => 'tmartel@wanadoo.fr',
                'login_adh' => 'lebreton.alexandre',
                'mdp_adh' => '{(3mCWC7[YL]n',
                'mdp_adh2' => '{(3mCWC7[YL]n',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 0,
                'prof_adh' => 'Gérant d\'hôtel',
                'titre_adh' => null,
                'ddn_adh' => '1914-05-16',
                'lieu_naissance' => 'Traore',
                'pseudo_adh' => 'helene59',
                'pays_adh' => null,
                'tel_adh' => '0383453389',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-02-03',
                'pref_lang' => 'oc',
                'fingerprint' => 'FAKER_7',
            ],
            'FAKER_8' =>   [
                'nom_adh' => 'Peltier',
                'prenom_adh' => 'Inès',
                'ville_adh' => 'Thierry-sur-Carre',
                'cp_adh' => '80690',
                'adresse_adh' => '43, impasse Texier',
                'email_adh' => 'qdubois@mendes.fr',
                'login_adh' => 'julie.carlier',
                'mdp_adh' => '.ATai-E6%LIxE{',
                'mdp_adh2' => '.ATai-E6%LIxE{',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Gynécologue',
                'titre_adh' => null,
                'ddn_adh' => '1988-05-29',
                'lieu_naissance' => 'Dijoux-sur-Michaud',
                'pseudo_adh' => 'wpierre',
                'pays_adh' => null,
                'tel_adh' => '01 32 14 47 74',
                'activite_adh' => true,
                'id_statut' => 9,
                'date_crea_adh' => '2020-03-28',
                'pref_lang' => 'ar',
                'fingerprint' => 'FAKER_8',
            ],
            'FAKER_9' =>  [
                'nom_adh' => 'Marchand',
                'prenom_adh' => 'Audrey',
                'ville_adh' => 'Lenoirdan',
                'cp_adh' => '06494',
                'adresse_adh' => '438, place de Carre',
                'email_adh' => 'luc42@yahoo.fr',
                'login_adh' => 'margot.bousquet',
                'mdp_adh' => 'FH,q5udclwM(',
                'mdp_adh2' => 'FH,q5udclwM(',
                'bool_admin_adh' => false,
                'bool_exempt_adh' => false,
                'bool_display_info' => true,
                'sexe_adh' => 1,
                'prof_adh' => 'Convoyeur garde',
                'titre_adh' => null,
                'ddn_adh' => '1977-09-02',
                'lieu_naissance' => 'Arnaud-sur-Antoine',
                'pseudo_adh' => 'gerard66',
                'pays_adh' => null,
                'tel_adh' => '+33 1 46 04 81 87',
                'activite_adh' => true,
                'id_statut' => 5,
                'date_crea_adh' => '2019-05-16',
                'pref_lang' => 'fr_FR',
                'fingerprint' => 'FAKER_9',
            ]
        ];
    }

    /**
     * Get second set of member data but two lines without name.
     *
     * @return array<string, array<string, string|int|bool|null>>
     */
    private function getMemberData2NoName(): array
    {
        $data = $this->getMemberData2();
        $data['FAKER_2']['nom_adh'] = '';
        $data['FAKER_5']['nom_adh'] = '';
        return $data;
    }

    /**
     * Test a line longer than 1000 bytes is read as a single row
     */
    public function testImportLongLine(): void
    {
        $this->logSuperAdmin();
        $this->getModel(['nom_adh', 'info_public_adh', 'fingerprint']);
        $file_name = 'test-import-long-line.csv';
        $info = str_repeat('Lorem ipsum dolor sit amet. ', 60);
        file_put_contents(
            GALETTE_IMPORTS_PATH . $file_name,
            '"nom_adh";"info_public_adh";"fingerprint"' . "\r\n"
            . 'Durand;' . $info . ';FAKER_LONG' . "\r\n"
        );

        try {
            $cin = $this->container->make(\Galette\IO\CsvIn::class);
            $this->assertTrue(
                $cin->import(
                    $file_name,
                    $this->members_fields,
                    $this->members_fields_cats,
                    false
                )
            );
            $this->assertSame([], $cin->getErrors());

            $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
            $select->where(['nom_adh' => 'Durand']);
            $results = $this->zdb->execute($select);
            $this->assertCount(1, $results);
            $this->assertSame(trim($info), trim($this->notNull($results->current())->info_public_adh));
        } finally {
            unlink(GALETTE_IMPORTS_PATH . $file_name);
        }
    }

    /**
     * Test exported values are imported as they were stored
     */
    public function testImportExportedValues(): void
    {
        $this->logSuperAdmin();
        $fields = ['nom_adh', 'prof_adh', 'info_public_adh', 'tel_adh', 'fingerprint'];
        $this->getModel($fields);
        $file_name = 'test-import-exported.csv';
        $rows = [
            ['Formula', '=1+1', '- one' . "\n" . '- two', '+33612345678', 'FAKER_1'],
            ['Quoted', "'=1+1", "''@home", '+33 6 12 34 56 78', 'FAKER_2'],
            ['Regular', "'s-Hertogenbosch", 'a=b', '-', 'FAKER_3']
        ];
        file_put_contents(
            GALETTE_IMPORTS_PATH . $file_name,
            (new CsvOut())->export(
                rs: $rows,
                separator: CsvOut::DEFAULT_SEPARATOR,
                quote: CsvOut::DEFAULT_QUOTE,
                titles: $fields
            )
        );

        try {
            $cin = $this->container->make(\Galette\IO\CsvIn::class);
            $this->assertTrue(
                $cin->import(
                    $file_name,
                    $this->members_fields,
                    $this->members_fields_cats,
                    false
                )
            );
            $this->assertSame([], $cin->getErrors());

            foreach ($rows as $row) {
                $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
                $select->columns($fields)->where(['fingerprint' => $row[4]]);
                $results = $this->zdb->execute($select);
                $this->assertCount(1, $results);
                $stored = (array)self::notNull($results->current());
                $this->assertSame($row[1], $stored['prof_adh']);
                $this->assertSame($row[2], $stored['info_public_adh']);
                $this->assertSame($row[3], $stored['tel_adh']);
            }
        } finally {
            unlink(GALETTE_IMPORTS_PATH . $file_name);
        }
    }

    /**
     * Test an error once the transaction has ended is reported, not hidden by another rollback
     */
    public function testImportErrorAfterCommit(): void
    {
        $this->logSuperAdmin();
        $file_name = 'test-import-after-commit.csv';

        //a database whose transaction ends before its commit fails; on its own connection,
        //it does not see the tests transaction: the import uses default fields
        $zdb = new class extends \Galette\Core\Db {
            /**
             * End the transaction, then fail as an after commit callback would
             */
            public function commit(): void
            {
                $this->rollback();
                throw new \RuntimeException('Commit callback failed');
            }
        };

        try {
            $cin = $this->container->make(\Galette\IO\CsvIn::class, ['zdb' => $zdb]);
            $fields = $cin->getDefaultFields();
            $row = array_fill_keys($fields, '');
            $row['nom_adh'] = 'Durand';
            $row['adresse_adh'] = '1 rue de la Paix';
            $row['cp_adh'] = '75000';
            $row['ville_adh'] = 'Paris';
            $row['login_adh'] = 'durand_import';
            file_put_contents(
                GALETTE_IMPORTS_PATH . $file_name,
                implode(';', $fields) . "\r\n" . implode(';', $row) . "\r\n"
            );

            $res = $cin->import(
                $file_name,
                $this->members_fields,
                $this->members_fields_cats,
                false
            );
            $this->assertSame(['Commit callback failed'], $cin->getErrors());
            $this->assertSame(\Galette\IO\CsvIn::DATA_IMPORT_ERROR, $res);
            $this->assertFalse($zdb->inTransaction());
            $this->expectLogEntry(
                \Analog\Analog::ERROR,
                'Members import from ' . $file_name . ' failed, changes have been rolled back'
            );
            $this->expectLogEntry(\Analog\Analog::ERROR, '[Galette\IO\CsvIn] Commit callback failed');
        } finally {
            unlink(GALETTE_IMPORTS_PATH . $file_name);
        }
    }
}
