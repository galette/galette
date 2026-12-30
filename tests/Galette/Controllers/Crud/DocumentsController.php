<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Slim\Psr7\UploadedFile;

use function Safe\copy;
use function Safe\filesize;
use function Safe\unlink;

/**
 * Documents controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DocumentsController extends GaletteRoutingTestCase
{
    protected int $seed = 20250916084243;
    private string $pdf_filename = 'status.pdf';
    private int $pdf_filesize = 2048;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        try {
            unlink(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename);
        } catch (\Throwable) {
            //ignore
        }

        parent::tearDown();
    }

    /**
     * Copy fixture file to temp dir
     */
    private function copyFixture(): void
    {
        copy(GALETTE_TESTS_PATH . '/fixtures/' . $this->pdf_filename, sys_get_temp_dir() . '/' . $this->pdf_filename);
    }

    /**
     * Returns an array of uploaded file for document tests
     *
     * @param bool $useFakeFile Use fake/predefined path and size if true, real file if false
     *
     * @return array{document_file: UploadedFile}
     */
    private function getUploadedDocument(bool $useFakeFile = true): array
    {
        $filename = $useFakeFile ? '/tmp/' . $this->pdf_filename : sys_get_temp_dir() . '/' . $this->pdf_filename;
        $filesize = $useFakeFile ? $this->pdf_filesize : filesize(sys_get_temp_dir() . '/' . $this->pdf_filename);

        return [
            'document_file' => new UploadedFile(
                fileNameOrStream: $filename,
                name: $this->pdf_filename,
                type: 'application/pdf',
                size: $filesize,
                error: UPLOAD_ERR_OK
            )
        ];
    }

    /**
     * Returns a fresh document instance (PDF status of the association)
     *
     * @param int $visibility Visibility of the document
     */
    private function createStatusDocument(int $visibility = \Galette\Entity\FieldsConfig::ALL): \Galette\Entity\Document
    {
        $this->copyFixture();
        $uploaded_files = $this->getUploadedDocument(useFakeFile: false);
        $post = [
            'document_type' => \Galette\Repository\Documents::STATUS,
            'comment' => 'Status of the association',
            'visible' => $visibility
        ];
        $document = new \Galette\Entity\Document($this->zdb);
        $this->assertTrue($document->store($post, $uploaded_files, $this->preferences));
        $this->assertTrue(file_exists(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename));

        return $document;
    }

    /**
     * Test documents list
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testList(): void
    {
        $this->logSuperAdmin();
        $member_one = $this->getMemberOne();
        $this->login->logOut();

        $route_name = 'documentsList';
        $request = $this->createRequest($route_name);

        //Refused from authenticate middleware
        //all document routes require document:manage, no need to test each one.
        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //simple members do not have access
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member_one->login);
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);

        //superadmin have access
        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('No document yet', $body);
        $this->assertStringNotContainsString('id="documents_filters"', $body);

        //filters remain when they are the reason why nothing is displayed
        $filter_request = $this->createRequest('documentsFilter', [], 'POST')
            ->withParsedBody(['filename_filter' => 'does not exist']);
        $this->app->handle($filter_request);
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('Nothing matches these filters.', $body);
        $this->assertStringContainsString('id="documents_filters"', $body);
        $this->app->handle($filter_request->withParsedBody(['clear_filter' => '']));
        $body = (string)$this->app->handle($request)->getBody();
        $this->assertStringContainsString('No document yet', $body);

        //create one document
        $document = $this->getDocumentInstance();
        $uploaded_files = $this->getUploadedDocument();
        $post = [
            'document_type' => \Galette\Repository\Documents::STATUS,
            'comment' => 'Status of the association',
            'visible' => \Galette\Entity\FieldsConfig::ALL
        ];
        $this->assertTrue($document->store($post, $uploaded_files, $this->preferences));

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '1 document',
            $body
        );

        //staff have access
        $staff_member = $this->getStaffMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '1 document',
            $body
        );
        $this->assertStringContainsString('Add a document', $body);

        $this->resetStaffStatus($staff_member, $member_one);

        //set member as admin
        $adm_member = $this->getAdminMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            '1 document',
            $body
        );

        //reset admin status
        $this->resetAdminStatus($adm_member);

        $g1 = $this->container->make(\Galette\Entity\Group::class);
        $g1->setName('Group 1');
        $this->assertTrue($g1->store());
        $this->assertTrue($g1->setManagers([$member_one]));

        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertFalse($this->login->isAdmin());
        $this->assertFalse($this->login->isStaff());
        $this->assertTrue($this->login->isGroupManager($g1->getId()));

        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
    }

    /**
     * Test documents list
     */
    public function testPublicList(): void
    {
        $route_name = 'documentsPublicList';
        $request = $this->createRequest($route_name);

        //public pages are not active by default
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(302, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Unauthorized']]);

        // enable public page
        $this->preferences->pref_publicpages_visibility_documents = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $this->assertTrue($this->preferences->store());

        $test_response = $this->app->handle($request);

        //reset
        $this->preferences->pref_publicpages_visibility_documents = \Galette\Enums\PublicPageVisibility::StaffOnly->value;
        $this->assertTrue($this->preferences->store());

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'No document',
            $body
        );
    }

    /**
     * Test documents add page
     */
    public function testAddPage(): void
    {
        $this->logSuperAdmin();
        //a known list, whatever previous tests left behind
        $this->preferences->pref_upload_extensions = 'pdf odt';

        $route_name = 'addDocument';
        $request = $this->createRequest($route_name);

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'Add document',
            $body
        );
        //the file input only offers, and the tip names, the allowed extensions
        $this->assertStringContainsString('accept=".pdf,.odt"', $body);
        $this->assertStringContainsString(
            '<br/>Allowed extensions: pdf, odt</span>',
            $body
        );

        $this->login->logOut();
    }

    /**
     * Test documents edit page
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testEditPage(): void
    {
        //create one document
        $document = $this->getDocumentInstance();
        $uploaded_files = $this->getUploadedDocument();
        $post = [
            'document_type' => \Galette\Repository\Documents::STATUS,
            'comment' => 'Status of the association',
            'visible' => \Galette\Entity\FieldsConfig::ALL
        ];
        $this->assertTrue($document->store($post, $uploaded_files, $this->preferences));

        $route_name = 'editDocument';
        $route_arguments = ['id' => (string)$document->getId()];

        $this->logSuperAdmin();
        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $this->expectNoLogEntry();
        $this->expectFlashData([]);

        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString(
            'Edit document',
            $body
        );
        $this->assertStringContainsString(
            sprintf('<input type="hidden" name="id" id="id" value="%1$s"/>', $document->getId()),
            $body
        );

        $this->login->logout();
    }

    /**
     * Test add document
     */
    public function testAddDocument(): void
    {
        $route_name = 'doAddDocument';

        //login is required to access this page
        $request = $this->createRequest($route_name, [], 'POST');

        $this->copyFixture();
        $uploaded_files = $this->getUploadedDocument(useFakeFile: false);
        $post = [
            'document_type' => \Galette\Repository\Documents::STATUS,
            'comment' => 'Status of the association',
            'visible' => \Galette\Entity\FieldsConfig::ALL
        ];
        $request = $request->withParsedBody($post);
        $request = $request->withUploadedFiles($uploaded_files);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('documentsList')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Document has been successfully stored!']]);

        //check document file is present
        $this->assertTrue(file_exists(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename));

        $this->login->logout();
    }

    /**
     * Test add document with an empty form
     */
    public function testAddEmptyDocument(): void
    {
        $route_name = 'doAddDocument';

        $request = $this->createRequest($route_name, [], 'POST');
        $post = [
            'document_type' => '',
            'comment' => '',
            'visible' => \Galette\Entity\FieldsConfig::ALL
        ];
        $request = $request->withParsedBody($post);
        $request = $request->withUploadedFiles([
            'document_file' => new UploadedFile(
                fileNameOrStream: '',
                name: '',
                type: '',
                size: 0,
                error: UPLOAD_ERR_NO_FILE
            )
        ]);

        $this->logSuperAdmin();
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('addDocument')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData([
            'error_detected' => [
                '- Mandatory field Document type empty.',
                'No file was uploaded'
            ]
        ]);

        //documents directory is still there, and nothing has been stored
        $this->assertTrue(is_dir(GALETTE_DOCUMENTS_PATH));
        $this->assertCount(0, $this->zdb->execute($this->zdb->select(\Galette\Entity\Document::TABLE)));

        $this->login->logout();
    }

    /**
     * Test edit document
     */
    public function testEditDocument(): void
    {
        $this->logSuperAdmin();

        $document = $this->createStatusDocument();

        $route_name = 'doEditDocument';
        $route_arguments = ['id' => (string)$document->getId()];
        $request = $this->createRequest($route_name, $route_arguments, 'POST');
        $post = [
            'document_type' => $document->getType(),
            'comment' => 'Edited comment',
            'visible' => $document->getPermission(),
        ];

        $request = $request->withParsedBody($post);

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('documentsList')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Document has been successfully stored!']]);

        //type cannot be emptied
        $post['document_type'] = '';
        $request = $request->withParsedBody($post);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editDocument', $route_arguments)]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['- Mandatory field Document type empty.']]);

        //file is still there
        $this->assertTrue(file_exists(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename));
        $this->login->logout();
    }

    /**
     * Test list filters can be emptied
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testListFilter(): void
    {
        $this->logSuperAdmin();

        $controller = new \Galette\Controllers\Crud\DocumentsController($this->container);
        $filter_name = $controller->getFilterName($controller->getDefaultFilterName());
        unset($this->session->$filter_name);

        $post = function (array $body) use ($filter_name): \Galette\Filters\DocumentsList {
            $request = $this->createRequest('documentsFilter', [], 'POST');
            $request = $request->withParsedBody($body);
            $test_response = $this->app->handle($request);
            $this->assertSame(['Location' => [$this->routeparser->urlFor('documentsList')]], $test_response->getHeaders());
            $this->assertSame(301, $test_response->getStatusCode());
            $this->expectNoLogEntry();
            $this->expectFlashData([]);

            $filter = $this->session->$filter_name;
            $this->assertInstanceOf(\Galette\Filters\DocumentsList::class, $filter);
            return $filter;
        };

        $filter = $post(['filename_filter' => 'statuts', 'type_filter' => 'statutes']);
        $this->assertSame('statuts', $filter->filename_filter);
        $this->assertSame('statutes', $filter->type_filter);

        //emptied fields no longer filter the list
        $filter = $post(['filename_filter' => '', 'type_filter' => '']);
        $this->assertNull($filter->filename_filter);
        $this->assertNull($filter->type_filter);

        unset($this->session->$filter_name);
    }

    /**
     * Test remove document page
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testRemovePage(): void
    {
        $this->logSuperAdmin();

        $document = $this->getDocumentInstance();
        $uploaded_files = $this->getUploadedDocument();
        $post = [
            'document_type' => \Galette\Repository\Documents::STATUS,
            'comment' => 'Status of the association',
            'visible' => \Galette\Entity\FieldsConfig::ALL
        ];
        $this->assertTrue($document->store($post, $uploaded_files, $this->preferences));

        $route_name = 'removeDocument';
        $route_arguments = ['id' => (string)$document->getId()];

        $request = $this->createRequest($route_name, $route_arguments);
        $test_response = $this->app->handle($request);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Delete document', $body);
        $this->expectOK($test_response);
    }

    /**
     * Test delete document
     */
    public function testDeleteDocument(): void
    {
        $this->logSuperAdmin();

        $document = $this->createStatusDocument();
        $route_name = 'doRemoveDocument';

        $request = $this->createRequest($route_name, ['id' => (string)$document->getID()], 'POST');
        $request = $request->withParsedBody(['id' => $document->getID()]);

        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('documentsList')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['Removal has not been confirmed!']]);

        $request = $request->withParsedBody(['id' => $document->getId(), 'confirm' => true]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('documentsList')]],
            $test_response->getHeaders()
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);

        $this->assertFalse(file_exists(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename));
    }

    /**
     * Documents hidden from the list can neither be changed nor removed
     */
    public function testRestrictedDocument(): void
    {
        $member_one = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $list_url = $this->routeparser->urlFor('documentsList');
        $refused = ['error_detected' => ['You do not have permission for requested URL.']];

        $this->logSuperAdmin();
        $document = $this->createStatusDocument(\Galette\Entity\FieldsConfig::ADMIN);
        $id = $document->getId();
        $route_arguments = ['id' => (string)$id];
        $post = [
            'document_type' => $document->getType(),
            'comment' => 'Edited comment',
            'visible' => \Galette\Entity\FieldsConfig::ALL,
        ];
        $this->login->logOut();

        $edit_page = $this->createRequest('editDocument', $route_arguments);
        $edit = $this->createRequest('doEditDocument', $route_arguments, 'POST')->withParsedBody($post);
        $remove = $this->createRequest('doRemoveDocument', $route_arguments, 'POST')
            ->withParsedBody(['id' => $id, 'confirm' => true]);

        $staff_member = $this->getStaffMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());

        //restricted to administrators, then inaccessible
        foreach ([\Galette\Entity\FieldsConfig::ADMIN, \Galette\Entity\FieldsConfig::NOBODY] as $visible) {
            $update = $this->zdb->update(\Galette\Entity\Document::TABLE);
            $update->set(['visible' => $visible])->where([\Galette\Entity\Document::PK => $id]);
            $this->zdb->execute($update);

            $test_response = $this->app->handle($edit_page);
            $this->expectRedirect($test_response, $list_url, $refused);
            $this->assertStringNotContainsString($this->pdf_filename, (string)$test_response->getBody());

            $this->expectRedirect($this->app->handle($edit), $list_url, $refused);
            $this->expectRedirect($this->app->handle($remove), $list_url, $refused);

            $stored = new \Galette\Entity\Document($this->zdb, $id);
            $this->assertSame($visible, $stored->getPermission());
            $this->assertSame('Status of the association', $stored->getComment());
            $this->assertTrue(file_exists(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename));
        }
        $this->expectNoLogEntry();

        //a document that does not exist is not created
        $missing = ['id' => (string)($id + 1)];
        $request = $this->createRequest('doEditDocument', $missing, 'POST')->withParsedBody($post);
        $this->expectRedirect($this->app->handle($request), $list_url, $refused);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred loading document #' . ($id + 1));
        $this->assertCount(1, $this->zdb->execute($this->zdb->select(\Galette\Entity\Document::TABLE)));

        $this->resetStaffStatus($staff_member, $member_one);

        //administrators still handle inaccessible documents
        $adm_member = $this->getAdminMember($member_one);
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isAdmin());

        $test_response = $this->app->handle($edit_page);
        $this->expectOK($test_response);
        $this->assertStringContainsString($this->pdf_filename, (string)$test_response->getBody());

        $this->expectRedirect(
            $this->app->handle($edit),
            $list_url,
            ['success_detected' => ['Document has been successfully stored!']]
        );
        $stored = new \Galette\Entity\Document($this->zdb, $id);
        $this->assertSame(\Galette\Entity\FieldsConfig::ALL, $stored->getPermission());
        $this->assertSame('Edited comment', $stored->getComment());

        $update = $this->zdb->update(\Galette\Entity\Document::TABLE);
        $update->set(['visible' => \Galette\Entity\FieldsConfig::NOBODY])->where([\Galette\Entity\Document::PK => $id]);
        $this->zdb->execute($update);
        $this->expectRedirect(
            $this->app->handle($remove),
            $list_url,
            ['success_detected' => ['Successfully deleted!']]
        );
        $this->assertFalse(file_exists(GALETTE_DOCUMENTS_PATH . '/' . $this->pdf_filename));

        $this->resetAdminStatus($adm_member);
    }

    /**
     * Test get document file
     */
    public function testGetDocument(): void
    {
        //visible only to admins
        $document = $this->createStatusDocument(\Galette\Entity\FieldsConfig::ADMIN);

        $this->logSuperAdmin();
        $route_name = 'getDocumentFile';
        $route_arguments = ['id' => (string)$document->getId()];
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $expected_headers = [
            'Content-Description' => ['File Transfer'],
            'Content-Type' => ['application/pdf'],
            'X-Content-Type-Options' => ['nosniff'],
            'Content-Disposition' => ['attachment;filename="' . $this->pdf_filename . '"'],
            'Pragma' => ['public'],
            'Content-Transfer-Encoding' => ['binary'],
            'Expires' => ['0'],
            'Cache-Control' => ['must-revalidate']
        ];
        $this->expectOK($test_response, $expected_headers);
        $body = (string)$test_response->getBody();
        $this->assertMatchesRegularExpression('/^%PDF-\d\.\d/', $body);

        //this route carries no middleware and is gated on the access level
        //alone: a session still owing a second factor must not get the file
        $this->login->requireTwoFactor();
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
        $this->login->validateTwoFactor();

        $this->login->logout();

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectNoLogEntry();
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);
    }

    /**
     * Visitors get documents as long as they can see the public page
     */
    public function testGetPublicDocument(): void
    {
        $document = $this->createStatusDocument();
        $request = $this->createRequest('getDocumentFile', ['id' => (string)$document->getId()]);

        //public page is not active by default
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['error_detected' => ['You do not have permission for requested URL.']]);

        $this->preferences->pref_publicpages_visibility_documents = \Galette\Enums\PublicPageVisibility::Everyone->value;
        $test_response = $this->app->handle($request);
        $this->preferences->pref_publicpages_visibility_documents = \Galette\Enums\PublicPageVisibility::StaffOnly->value;
        $this->assertSame(200, $test_response->getStatusCode());

        //members do not need the public page
        $member = $this->getMemberOne();
        $this->assertTrue($this->login->logIn(self::notNull($member->login), 'J^B-()f7kWz'));
        $this->assertSame(200, $this->app->handle($request)->getStatusCode());
        $this->login->logout();
    }

    /**
     * Test get document file
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testGetMissingDocument(): void
    {
        $this->logSuperAdmin();

        $document = $this->getDocumentInstance();
        $uploaded_files = $this->getUploadedDocument();
        $post = [
            'document_type' => \Galette\Repository\Documents::STATUS,
            'comment' => 'Status of the association',
            'visible' => \Galette\Entity\FieldsConfig::ALL
        ];
        $this->assertTrue($document->store($post, $uploaded_files, $this->preferences));

        $route_name = 'getDocumentFile';
        $route_arguments = ['id' => (string)$document->getId()];
        $request = $this->createRequest($route_name, $route_arguments);

        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('slash')]], $test_response->getHeaders());
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectLogEntry(\Analog\Analog::WARNING, 'A request has been made to get a document file named `' . $this->pdf_filename . '` that does not exists.');
        $this->expectFlashData(['error_detected' => ['The file does not exists or cannot be read :(']]);
        $this->login->logout();
    }
}
