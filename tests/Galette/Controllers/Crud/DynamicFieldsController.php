<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers\Crud;

use Galette\Tests\GaletteRoutingTestCase;

use function Safe\filesize;
use function Safe\copy;
use function Safe\unlink;

/**
 * DynamicFields controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DynamicFieldsController extends GaletteRoutingTestCase
{
    protected int $seed = 20240529064653;

    /**
     * Test add page from controller
     */
    public function testAddPageDynamicField(): void
    {
        $route_name = 'addDynamicField';
        $route_arguments = [
            'form_name' => 'adh'
        ];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->expectOK($test_response);
    }

    /**
     * Test edit page from controller
     */
    public function testEditPageDynamicField(): void
    {
        $field_id = $this->createDynamicField();
        $route_name = 'editDynamicField';
        $route_arguments = [
            'id' => (string)$field_id,
            'form_name' => 'adh'
        ];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->expectOK($test_response);

        //test non-existing field
        $this->logSuperAdmin();
        $route_arguments['id'] = (string)++$field_id;
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unable to retrieve field information.']]);
    }

    /**
     * Test adding dynamic field from controller
     */
    public function testAddDynamicField(): void
    {
        $route_name = 'doAddDynamicField';
        $route_arguments = [
            'form_name' => 'adh'
        ];
        $request = $this->createRequest(
            route_name: $route_name,
            route_args: $route_arguments,
            method: 'POST',
            content_type: 'application/json'
        );
        $cfield_data = [
            'store' => true,
            'field_name' => 'Dynamic test field',
            'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
            'field_type' => (string)\Galette\DynamicFields\Line::LINE,
            'field_required' => '0',
            'form_name' => 'adh'
        ];
        $request = $request->withParsedBody($cfield_data);

        //login is required to access this page
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        //get new field id
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_name' => $cfield_data['field_name']]);
        $id = $this->zdb->executeRow($select)->field_id;

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editDynamicField', ['id' => (string)$id, 'form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(
            [
                'success_detected' => [
                    'Dynamic field has been successfully stored!'
                ]
            ]
        );
    }

    /**
     * Test cencelled adding dynamic field from controller
     */
    public function testAddCancelynamicField(): void
    {
        $route_name = 'doAddDynamicField';
        $route_arguments = [
            'form_name' => 'adh'
        ];
        $request = $this->createRequest(
            route_name: $route_name,
            route_args: $route_arguments,
            method: 'POST',
            content_type: 'application/json'
        );
        $cfield_data = [
            'store' => true,
            'field_name' => 'Dynamic test field',
            'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
            'field_type' => (string)\Galette\DynamicFields\Line::LINE,
            'field_required' => '0',
            'form_name' => 'adh',
            'cancel' => true
        ];
        $request = $request->withParsedBody($cfield_data);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
    }

    /**
     * Test adding dynamic field from controller with an error
     */
    public function testAddErrorDynamicField(): void
    {
        $request = $this->createRequest(
            route_name: 'addDynamicField',
            route_args: ['form_name' => 'adh'],
            method: 'POST',
            content_type: 'application/json'
        );

        $request = $request->withParsedBody(
            [
                'store' => true,
                //'field_name' => 'Dynamic test field', //explicitly omitted; this one is required.
                'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
                'field_type' => (string)\Galette\DynamicFields\Line::LINE,
                'field_required' => '0',
                'form_name' => 'adh'
            ]
        );

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('addDynamicField', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(
            [
                'error_detected' => [
                    'Missing required field name!'
                ]
            ]
        );
    }

    /**
     * Test updating dynamic field from controller
     */
    public function testUpdateDynamicField(): void
    {
        $field_id = $this->createDynamicField();

        $request = $this->createRequest(
            route_name: 'editDynamicField',
            route_args: ['id' => (string)$field_id, 'form_name' => 'adh'],
            method: 'POST',
            content_type: 'application/json'
        );
        $request = $request->withParsedBody(
            [
                'store' => true,
                'field_id' => $field_id,
                'field_name' => 'Dynamic test field (edited)',
                'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
                'field_type' => (string)\Galette\DynamicFields\Line::LINE,
                'field_required' => '0',
                'form_name' => 'adh'
            ]
        );

        //login is required to access this page
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(
            [
                'success_detected' => [
                    'Dynamic field has been successfully stored!'
                ]
            ]
        );

        //test non-existing field
        $request = $this->createRequest(
            route_name: 'editDynamicField',
            route_args: ['id' => (string)($field_id + 1), 'form_name' => 'adh'],
            method: 'POST',
            content_type: 'application/json'
        );
        $request = $request->withParsedBody(
            [
                'store' => true,
                'field_id' => $field_id + 1,
                'field_name' => 'Dynamic test field (edited)',
                'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
                'field_type' => (string)\Galette\DynamicFields\Line::LINE,
                'field_required' => '0',
                'form_name' => 'adh'
            ]
        );
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unable to retrieve field information.']]);
    }

    /**
     * Test canceled updating dynamic field from controller
     */
    public function testUpdateCancelDynamicField(): void
    {
        $field_id = $this->createDynamicField();

        $request = $this->createRequest(
            route_name: 'editDynamicField',
            route_args: ['id' => (string)$field_id, 'form_name' => 'adh'],
            method: 'POST',
            content_type: 'application/json'
        );
        $request = $request->withParsedBody(
            [
                'store' => true,
                'field_id' => $field_id,
                'field_name' => 'Dynamic test field (edited)',
                'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
                'field_type' => (string)\Galette\DynamicFields\Line::LINE,
                'field_required' => '0',
                'form_name' => 'adh',
                'cancel' => true
            ]
        );

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        //we should just be redirected to dynamic fields list
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([]);
    }

    /**
     * Test error updating dynamic field from controller
     */
    public function testUpdateErrorDynamicField(): void
    {
        $field_id = (string)$this->createDynamicField();

        $request = $this->createRequest(
            route_name: 'editDynamicField',
            route_args: ['id' => (string)$field_id, 'form_name' => 'adh'],
            method: 'POST',
            content_type: 'application/json'
        );
        $request = $request->withParsedBody(
            [
                'store' => true,
                'field_id' => $field_id,
                //'field_name' => 'Dynamic test field (edited)', //explicitly omitted; this one is required.
                'field_perm' => (string)\Galette\Entity\FieldsConfig::STAFF,
                'field_type' => (string)\Galette\DynamicFields\Line::LINE,
                'field_required' => '0',
                'form_name' => 'adh'
            ]
        );

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editDynamicField', ['id' => (string)$field_id, 'form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(
            [
                'error_detected' => [
                    'Missing required field name!'
                ]
            ]
        );
    }

    /**
     * Test remove page dynamic field from controller
     */
    public function testRemovePageDynamicField(): void
    {
        $field_id = $this->createDynamicField();
        $route_name = 'removeDynamicField';
        $route_arguments = [
            'id' => (string)$field_id,
            'form_name' => 'adh'
        ];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Remove dynamic field Dynamic test field', $body);
        $this->expectOK($test_response);

        //test with a field that does not exist
        $route_arguments = [
            'id' => (string)++$field_id,
            'form_name' => 'adh'
        ];
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Requested field does not exists!', $body);
        $this->expectOK($test_response);
    }

    /**
     * Test dynamic field removal from controller
     */
    public function testRemoveDynamicField(): void
    {
        $field_id = $this->createDynamicField();
        $route_name = 'doRemoveDynamicField';
        $route_arguments = [
            'id' => (string)$field_id,
            'form_name' => 'adh'
        ];

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Removal has not been confirmed!']]);

        //make sure field still exists
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id]);
        $result = $this->zdb->execute($select);
        $this->assertCount(1, $result);

        $this->logSuperAdmin();
        $request = $request->withParsedBody(['confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred on delete | Undefined array key "id"');
        $this->expectFlashData(['error_detected' => ['An error occurred trying to delete :(']]);

        //make sure field still exists
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id]);
        $result = $this->zdb->execute($select);
        $this->assertCount(1, $result);

        $this->logSuperAdmin();
        $request = $request->withParsedBody(['id' => (string)$field_id, 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        //make sure field no longer exists
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id]);
        $result = $this->zdb->execute($select);
        $this->assertCount(0, $result);

        //test with a field that does not exist
        $this->logSuperAdmin();
        $request = $request->withParsedBody(['id' => (string)$field_id, 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Requested field does not exists!']]);
    }

    /**
     * Test dynamic field removal from controller
     */
    public function testMoveDynamicField(): void
    {
        $field_id_1 = $this->createDynamicField();
        $field_id_2 = $this->createDynamicField('I like to move it :D');
        $route_name = 'moveDynamicField';
        $route_arguments = [
            'id' => (string)$field_id_2,
            'form_name' => 'adh',
            'direction' => \Galette\DynamicFields\DynamicField::MOVE_UP
        ];

        //check positions
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id_1]);
        $rank_1 = $this->zdb->executeRow($select)->field_index;
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id_2]);
        $rank_2 = $this->zdb->executeRow($select)->field_index;
        $this->assertGreaterThan($rank_1, $rank_2);

        //login is required to access this page
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Field has been successfully moved']]);

        //check new positions
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id_1]);
        $new_rank_1 = $this->zdb->executeRow($select)->field_index;
        $select = $this->zdb->select(\Galette\DynamicFields\DynamicField::TABLE)
            ->where(['field_id' => $field_id_2]);
        $new_rank_2 = $this->zdb->executeRow($select)->field_index;
        $this->assertNotEquals($new_rank_1, $rank_1);
        $this->assertNotEquals($new_rank_2, $rank_2);
        $this->assertGreaterThan($new_rank_2, $new_rank_1);

        //field that does not exist
        $this->logSuperAdmin();
        $route_arguments['id'] = (string)++$field_id_2;
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $test_response = $this->app->handle($request);
        $this->login->logout();
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('configureDynamicFields', ['form_name' => 'adh'])]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['An error occurred moving field :(']]);
    }

    /**
     * Test dynamic fields list
     */
    public function testList(): void
    {
        $field_id_1 = $this->createDynamicField();
        $field_id_2 = $this->createDynamicField('Second chance');
        $field_id_3 = $this->createDynamicField('Yet another field');

        $request = $this->createRequest(
            'configureDynamicFields',
            ['form_name' => 'adh']
        );

        //login is required to access this page
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //test with logged-in user
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->login->logout();

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Dynamic test field', $body);
        $this->assertStringContainsString(sprintf('href="/fields/dynamic/edit/adh/%1$s"', $field_id_1), $body);
        $this->assertStringContainsString('Second chance', $body);
        $this->assertStringContainsString(sprintf('href="/fields/dynamic/edit/adh/%1$s"', $field_id_2), $body);
        $this->assertStringContainsString('Yet another field', $body);
        $this->assertStringContainsString(sprintf('href="/fields/dynamic/edit/adh/%1$s"', $field_id_3), $body);
    }

    /**
     * Test getting dynamic file
     */
    public function testGetDynamicFile(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $field_id_1 = $this->createDynamicField(
            name: 'My file',
            type: \Galette\DynamicFields\DynamicField::FILE
        );
        $dynfile_id = 'info_field_' . $field_id_1 . '_1';

        $stored_file = GALETTE_FILES_PATH . sprintf('member_%1$s_field_%2$s_value_1', $member_one->id, $field_id_1);

        try {
            //create dynamic file
            $mdata = $this->dataAdherentOne();
            copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', sys_get_temp_dir() . '/galette_pro.png');
            $uploaded_files = [
                $dynfile_id => new \Slim\Psr7\UploadedFile(
                    fileNameOrStream: sys_get_temp_dir() . '/galette_pro.png',
                    name: 'galette_pro.png',
                    type: 'impage/png',
                    size: filesize(sys_get_temp_dir() . '/galette_pro.png'),
                    error: UPLOAD_ERR_OK
                )
            ];
            $member_request = $this->createRequest('doEditMember', ['id' => (string)$member_one->id], 'POST');
            $member_request = $member_request->withParsedBody($mdata + ['id_adh' => $member_one->id]);
            $member_request = $member_request->withUploadedFiles($uploaded_files);
            $test_response = $this->app->handle($member_request);
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);

            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_one->id,
                    'fid' => (string)$field_id_1,
                    'pos' => '1',
                    'name' => $dynfile_id
                ]
            );
            $test_response = $this->app->handle($request);
            $expected_headers = [
                'Content-Description' => ['File Transfer'],
                'Content-Type' => ['image/png'],
                'X-Content-Type-Options' => ['nosniff'],
                //the stored name, not the requested one
                'Content-Disposition' => ['attachment;filename="galette_pro.png"'],
                'Pragma' => ['public'],
                'Content-Transfer-Encoding' => ['binary'],
                'Expires' => ['0'],
                'Cache-Control' => ['must-revalidate']
            ];
            $this->expectOK($test_response, $expected_headers);

            //file does not exist
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_one->id,
                    'fid' => (string)$field_id_1,
                    'pos' => '2',
                    'name' => $dynfile_id
                ]
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                sprintf(
                    'A request has been made to get a dynamic file named `member_%1$s_field_%2$s_value_2` that does not exists.',
                    $member_one->id,
                    $field_id_1
                )
            );
            $this->expectFlashData(['error_detected' => ['The file does not exists or cannot be read :(']]);

            $this->login->logout();

            //no right on field
            $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_two->id,
                    'fid' => (string)$field_id_1,
                    'pos' => '1',
                    'name' => $dynfile_id
                ]
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_two->id])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
        } finally {
            $this->login->logout();
            if (file_exists($stored_file)) {
                unlink($stored_file);
            }
        }
    }

    /**
     * Test a member cannot get files of objects they cannot see
     */
    public function testGetOtherObjectDynamicFile(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $member_two = $this->getMemberTwo();
        $this->assertSame($member_two->id, $this->adh->id);
        $this->createContribution();
        $contrib_id = $this->contrib->id;
        $transaction = $this->container->make(\Galette\Entity\Transaction::class, ['login' => $this->login]);
        $this->assertTrue($transaction->check(
            [
                'id_adh' => $member_two->id,
                'trans_date' => (new \Safe\DateTime())->format('Y-m-d'),
                'trans_amount' => 92,
                'payment_type' => \Galette\Entity\PaymentType::CHECK,
                'trans_desc' => 'FAKER' . $this->seed
            ],
            [],
            []
        ));
        $this->assertTrue($transaction->store($this->history));
        $trans_id = $transaction->id;
        $this->login->logout();

        //fields members can read, so only access to their object is checked
        $adh_field_id = $this->createDynamicField(
            name: 'Member file',
            type: \Galette\DynamicFields\DynamicField::FILE,
            perm: \Galette\Entity\FieldsConfig::USER_READ
        );
        $contrib_field_id = $this->createDynamicField(
            name: 'Contribution file',
            type: \Galette\DynamicFields\DynamicField::FILE,
            form_name: 'contrib',
            perm: \Galette\Entity\FieldsConfig::USER_READ
        );
        $line_field_id = $this->createDynamicField(
            name: 'Member line',
            perm: \Galette\Entity\FieldsConfig::USER_READ
        );
        $trans_field_id = $this->createDynamicField(
            name: 'Transaction file',
            type: \Galette\DynamicFields\DynamicField::FILE,
            form_name: 'trans',
            perm: \Galette\Entity\FieldsConfig::USER_READ
        );

        $files = [
            sprintf('member_%1$s_field_%2$s_value_1', $member_one->id, $adh_field_id),
            sprintf('member_%1$s_field_%2$s_value_1', $member_two->id, $adh_field_id),
            sprintf('contrib_%1$s_field_%2$s_value_1', $contrib_id, $contrib_field_id),
            sprintf('trans_%1$s_field_%2$s_value_1', $trans_id, $trans_field_id)
        ];
        foreach ($files as $file) {
            copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', GALETTE_FILES_PATH . $file);
        }
        //files are sent along with their stored value only
        $values = [
            [$member_one->id, $adh_field_id, 'adh'],
            [$member_two->id, $adh_field_id, 'adh'],
            [$contrib_id, $contrib_field_id, 'contrib']
        ];
        foreach ($values as [$item_id, $field_id, $form_name]) {
            $insert = $this->zdb->insert(\Galette\Entity\DynamicFieldsHandle::TABLE);
            $insert->values([
                'item_id' => $item_id,
                'field_id' => $field_id,
                'field_form' => $form_name,
                'val_index' => 1,
                'field_val' => 'galette_pro.png'
            ]);
            $this->zdb->execute($insert);
        }

        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));

        try {
            //own file
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_one->id,
                    'fid' => (string)$adh_field_id,
                    'pos' => '1',
                    'name' => 'galette_pro.png'
                ]
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(200, $test_response->getStatusCode());
            $this->assertSame(['image/png'], $test_response->getHeader('Content-Type'));

            //another member file
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_two->id,
                    'fid' => (string)$adh_field_id,
                    'pos' => '1',
                    'name' => 'galette_pro.png'
                ]
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_two->id])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

            //another member contribution file
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'contrib',
                    'id' => (string)$contrib_id,
                    'fid' => (string)$contrib_field_id,
                    'pos' => '1',
                    'name' => 'galette_pro.png'
                ]
            );
            $test_response = $this->app->handle($request);
            //contribution is not loaded for a member who does not own it
            $this->expectLogEntry(\Analog\Analog::ERROR, sprintf('No contribution #%1$s', $contrib_id));
            $this->assertSame(['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'contributions'])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

            //another member transaction file
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'trans',
                    'id' => (string)$trans_id,
                    'fid' => (string)$trans_field_id,
                    'pos' => '1',
                    'name' => 'galette_pro.png'
                ]
            );
            $test_response = $this->app->handle($request);
            //transaction is not loaded for a member who does not own it
            $this->expectLogEntry(\Analog\Analog::ERROR, sprintf('No transaction #%1$s', $trans_id));
            $this->assertSame(['Location' => [$this->routeparser->urlFor('contributions', ['type' => 'transactions'])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

            //non-existing field
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_one->id,
                    'fid' => (string)($contrib_field_id + 1000),
                    'pos' => '1',
                    'name' => 'galette_pro.png'
                ]
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

            //a field that is not a file
            $request = $this->createRequest(
                'getDynamicFile',
                [
                    'form_name' => 'adh',
                    'id' => (string)$member_one->id,
                    'fid' => (string)$line_field_id,
                    'pos' => '1',
                    'name' => 'galette_pro.png'
                ]
            );
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('member', ['id' => (string)$member_one->id])]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
        } finally {
            $this->login->logout();
            foreach ($files as $file) {
                unlink(GALETTE_FILES_PATH . $file);
            }
        }
    }

    /**
     * Test a dynamic file stored in the settings
     */
    public function testGetPreferencesDynamicFile(): void
    {
        $this->logSuperAdmin();
        $field_id = $this->createDynamicField(
            name: 'Settings file',
            type: \Galette\DynamicFields\DynamicField::FILE,
            form_name: 'prefs'
        );

        //settings have no identifier of their own, their values are stored against 0
        $dynamics = $this->preferences->getDynamicFields();
        $dynamics->setValue(item: 0, field: $field_id, index: 1, value: 'galette_pro.png');
        $this->assertTrue($dynamics->storeValues(0));
        $filename = sprintf('prefs_0_field_%1$s_value_1', $field_id);
        copy(GALETTE_TESTS_PATH . '/fixtures/galette_pro.png', GALETTE_FILES_PATH . $filename);

        $file_url = $this->routeparser->urlFor(
            'getDynamicFile',
            [
                'form_name' => 'prefs',
                'id' => '0',
                'fid' => (string)$field_id,
                'pos' => '1',
                'name' => 'galette_pro.png'
            ]
        );

        //the stored file is linked from the settings
        $test_response = $this->app->handle($this->createRequest('preferences'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(sprintf('href="%1$s"', $file_url), $body);
        $this->assertStringContainsString('Choose another file', $body);

        $request = $this->createRequest(
            'getDynamicFile',
            [
                'form_name' => 'prefs',
                'id' => '0',
                'fid' => (string)$field_id,
                'pos' => '1',
                'name' => 'galette_pro.png'
            ]
        );
        $test_response = $this->app->handle($request);
        $this->expectOK(
            $test_response,
            [
                'Content-Description' => ['File Transfer'],
                'Content-Type' => ['image/png'],
                'X-Content-Type-Options' => ['nosniff'],
                'Content-Disposition' => ['attachment;filename="galette_pro.png"'],
                'Pragma' => ['public'],
                'Content-Transfer-Encoding' => ['binary'],
                'Expires' => ['0'],
                'Cache-Control' => ['must-revalidate']
            ]
        );
        $this->login->logout();

        //the field is restricted to staff members
        $mdata = $this->dataAdherentOne();
        $this->getMemberOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
        $this->login->logout();

        unlink(GALETTE_FILES_PATH . $filename);
    }

    /**
     * Test values are escaped, once, on display and edit pages
     */
    public function testDisplayedValues(): void
    {
        $this->logSuperAdmin();
        $member = $this->getMemberOne();

        $values = [
            [\Galette\DynamicFields\DynamicField::LINE, 'https://galette.eu/?a=1&b="2"'],
            [\Galette\DynamicFields\DynamicField::LINE, "d'artagnan@galette.eu"],
            [\Galette\DynamicFields\DynamicField::LINE, '<b>line</b>'],
            [\Galette\DynamicFields\DynamicField::TEXT, "<i>first</i>\nsecond & last"],
            [\Galette\DynamicFields\DynamicField::FILE, 'R&D <1>.pdf']
        ];
        $field_id = 0;
        foreach ($values as $i => [$type, $value]) {
            $field_id = $this->createDynamicField(name: 'Field ' . $i, type: $type);
            $insert = $this->zdb->insert(\Galette\Entity\DynamicFieldsHandle::TABLE);
            $insert->values([
                'item_id' => $member->id,
                'field_id' => $field_id,
                'field_form' => 'adh',
                'val_index' => 1,
                'field_val' => $value
            ]);
            $this->zdb->execute($insert);
        }
        $file_href = sprintf(
            '<a href="/adh/%1$s/file/%2$s/1/R&amp;D &lt;1&gt;.pdf">',
            $member->id,
            $field_id
        );

        $test_response = $this->app->handle($this->createRequest('member', ['id' => (string)$member->id]));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();

        $url = 'https://galette.eu/?a=1&amp;b=&quot;2&quot;';
        $this->assertStringContainsString('<a href="' . $url . '" target="_blank"', $body);
        $this->assertStringContainsString('>' . $url . '</a>', $body);
        $email = 'd&#039;artagnan@galette.eu';
        $this->assertStringContainsString('<a href="mailto:' . $email . '">' . $email . '</a>', $body);
        $this->assertStringContainsString($file_href . 'R&amp;D &lt;1&gt;.pdf</a>', $body);
        $this->assertStringContainsString('&lt;b&gt;line&lt;/b&gt;', $body);
        $this->assertStringContainsString("&lt;i&gt;first&lt;/i&gt;<br />\nsecond &amp; last", $body);
        $this->assertStringNotContainsString('<b>line', $body);
        $this->assertStringNotContainsString('<i>first', $body);
        $this->assertStringNotContainsString('&amp;amp;', $body);
        $this->assertStringNotContainsString('&amp;lt;', $body);

        $test_response = $this->app->handle($this->createRequest('editMember', ['id' => (string)$member->id]));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('value="' . $url . '"', $body);
        $this->assertMatchesRegularExpression(
            '#' . preg_quote($file_href, '#') . '\s*R&amp;D &lt;1&gt;\.pdf\s#',
            $body
        );
        $this->assertStringNotContainsString('<b>line', $body);
        $this->assertStringNotContainsString('<i>first', $body);
        $this->assertStringNotContainsString('&amp;amp;', $body);
        $this->login->logOut();
    }

    /**
     * Create a dynamic field for tests
     *
     * @param string $name      Name of the field to create
     * @param int    $type      Type of the field to create (default to Line)
     * @param string $form_name Form the field belongs to (default to members)
     * @param int    $perm      Field permission (default to staff)
     *
     * @return int The created field id
     */
    private function createDynamicField(
        string $name = 'Dynamic test field',
        int $type = \Galette\DynamicFields\DynamicField::LINE,
        string $form_name = 'adh',
        int $perm = \Galette\Entity\FieldsConfig::STAFF
    ): int {
        //create field
        $field_data = [
            'field_name' => $name,
            'field_perm' => (string)$perm,
            'field_type' => (string)$type,
            'field_required' => '0',
            'form_name' => $form_name
        ];

        $df = \Galette\DynamicFields\DynamicField::getFieldType($this->zdb, $type);
        $stored = $df->store($field_data);
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $df->getErrors() + $df->getWarnings()
            )
        );
        return self::notNull($df->getId());
    }
}
