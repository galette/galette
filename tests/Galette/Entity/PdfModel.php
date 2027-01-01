<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Safe\DateTime;
use Galette\DynamicFields\DynamicField;
use Galette\Tests\GaletteTestCase;

use function Safe\base64_decode;
use function Safe\filesize;
use function Safe\getimagesizefromstring;
use function Safe\imagecreatetruecolor;
use function Safe\imagepng;
use function Safe\preg_match;

/**
 * PDF model tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfModel extends GaletteTestCase
{
    protected int $seed = 95842354;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();

        $models = new \Galette\Repository\PdfModels($this->zdb, $this->preferences, $this->login);
        $res = $models->installInit(check_first: false);
        $this->assertTrue($res);

        $this->adh = $this->container->make(\Galette\Entity\Adherent::class);
        $this->contrib = $this->container->make(\Galette\Entity\Contribution::class);
    }

    /**
     * Test expected patterns
     */
    public function testExpectedPatterns(): void
    {
        $model = new class (
            zdb: $this->zdb,
            preferences: $this->preferences,
            login: $this->login,
            i18n: $this->i18n,
            routeparser: $this->routeparser,
            type: 1
        ) extends \Galette\Entity\PdfModel {
        };

        $main_expected = [
            'asso_name'          => '/{ASSO_NAME}/',
            'asso_slogan'        => '/{ASSO_SLOGAN}/',
            'asso_address'       => '/{ASSO_ADDRESS}/',
            'asso_address_multi' => '/{ASSO_ADDRESS_MULTI}/',
            'asso_phone_number'  => '/{ASSO_PHONE}/',
            'asso_email'         => '/{ASSO_EMAIL}/',
            'asso_website'       => '/{ASSO_WEBSITE}/',
            'asso_logo'          => '/{ASSO_LOGO}/',
            'asso_print_logo'    => '/{ASSO_PRINT_LOGO}/',
            'date_now'           => '/{DATE_NOW}/',
            'login_uri'          => '/{LOGIN_URI}/',
            'asso_footer'        => '/{ASSO_FOOTER}/',
            'documents_uri'      => '/{DOCUMENTS_URI}/',
            'documents_status'   => '/{DOCUMENTS_STATUS}/',
            'documents_rules'    => '/{DOCUMENTS_RULES}/',
            'documents_adhesion' => '/{DOCUMENTS_ADHESION}/',
            'documents_minutes'  => '/{DOCUMENTS_MINUTES}/',
            'documents_votes'    => '/{DOCUMENTS_VOTES}/',
        ];
        $this->assertSame($main_expected, $model->getPatterns());

        $model = $this->container->make(\Galette\Entity\PdfMain::class);
        $this->assertSame($main_expected, $model->getPatterns());

        $expected = $main_expected + [
            'adh_title'         => '/{TITLE_ADH}/',
            'adh_id'            => '/{ID_ADH}/',
            'adh_num'           => '/{NUM_ADH}/',
            'adh_name'          => '/{NAME_ADH}/',
            'adh_last_name'     => '/{LAST_NAME_ADH}/',
            'adh_first_name'    => '/{FIRST_NAME_ADH}/',
            'adh_nickname'      => '/{NICKNAME_ADH}/',
            'adh_gender'        => '/{GENDER_ADH}/',
            'adh_birth_date'    => '/{ADH_BIRTH_DATE}/',
            'adh_birth_place'   => '/{ADH_BIRTH_PLACE}/',
            'adh_creation_date' => '/{ADH_CREATION_DATE}/',
            'adh_profession'    => '/{PROFESSION_ADH}/',
            'adh_company'       => '/{COMPANY_ADH}/',
            'adh_address'       => '/{ADDRESS_ADH}/',
            'adh_address_multi' => '/{ADDRESS_ADH_MULTI}/',
            'adh_zip'           => '/{ZIP_ADH}/',
            'adh_town'          => '/{TOWN_ADH}/',
            'adh_country'       => '/{COUNTRY_ADH}/',
            'adh_phone'         => '/{PHONE_ADH}/',
            'adh_mobile'        => '/{MOBILE_ADH}/',
            'adh_email'         => '/{EMAIL_ADH}/',
            'adh_login'         => '/{LOGIN_ADH}/',
            'adh_main_group'    => '/{GROUP_ADH}/',
            'adh_groups'        => '/{GROUPS_ADH}/',
            'adh_dues'          => '/{ADH_DUES}/',
            'days_remaining'    => '/{DAYS_REMAINING}/',
            'days_expired'      => '/{DAYS_EXPIRED}/',
            '_adh_company'      => '/{COMPANY_NAME_ADH}/',
            '_adh_last_name'    => '/{LASTNAME_ADH}/',
            '_adh_first_name'   => '/{FIRSTNAME_ADH}/',
            '_adh_login'        => '/{LOGIN}/',
            '_adh_email'        => '/{MAIL_ADH}/',
        ];
        $model = $this->container->make(\Galette\Entity\PdfAdhesionFormModel::class);
        $this->assertSame($expected, $model->getPatterns());

        $expected += [
            'contrib_label'     => '/{CONTRIB_LABEL}/',
            'contrib_amount'    => '/{CONTRIB_AMOUNT}/',
            'contrib_amount_letters' => '/{CONTRIB_AMOUNT_LETTERS}/',
            'contrib_amount_currency' => '/{CONTRIB_AMOUNT_CURRENCY}/',
            'contrib_date'      => '/{CONTRIB_DATE}/',
            'contrib_year'      => '/{CONTRIB_YEAR}/',
            'contrib_comment'   => '/{CONTRIB_COMMENT}/',
            'contrib_bdate'     => '/{CONTRIB_BEGIN_DATE}/',
            'contrib_edate'     => '/{CONTRIB_END_DATE}/',
            'contrib_id'        => '/{CONTRIB_ID}/',
            'contrib_payment'   => '/{CONTRIB_PAYMENT_TYPE}/',
            'contrib_info'       => '/{CONTRIB_INFO}/',
            '_contrib_label'     => '/{CONTRIBUTION_LABEL}/',
            '_contrib_amount'    => '/{CONTRIBUTION_AMOUNT}/',
            '_contrib_amount_letters' => '/{CONTRIBUTION_AMOUNT_LETTERS}/',
            '_contrib_amount_currency' => '/{CONTRIBUTION_AMOUNT_CURRENCY}/',
            '_contrib_date'      => '/{CONTRIBUTION_DATE}/',
            '_contrib_year'      => '/{CONTRIBUTION_YEAR}/',
            '_contrib_comment'   => '/{CONTRIBUTION_COMMENT}/',
            '_contrib_bdate'     => '/{CONTRIBUTION_BEGIN_DATE}/',
            '_contrib_edate'     => '/{CONTRIBUTION_END_DATE}/',
            '_contrib_id'        => '/{CONTRIBUTION_ID}/',
            '_contrib_payment'   => '/{CONTRIBUTION_PAYMENT_TYPE}/',
            '_contrib_info'      => '/{CONTRIBUTION_INFO}/',
            '__contrib_label'    => '/{CONTRIB_TYPE}/',
            'deadline'           => '/{DEADLINE}/'
        ];
        $model = $this->container->make(\Galette\Entity\PdfInvoice::class);
        $this->assertSame($expected, $model->getPatterns());

        $model = $this->container->make(\Galette\Entity\PdfReceipt::class);
        $this->assertSame($expected, $model->getPatterns());
    }

    /**
     * Types provider
     *
     * @return array<int, array{type: int, expected: string}> Types and expected classes
     */
    public static function typesProvider(): array
    {
        return [
            [
                'type'  => \Galette\Entity\PdfModel::MAIN_MODEL,
                'expected'  => \Galette\Entity\PdfMain::class
            ], [
                'type'  => \Galette\Entity\PdfModel::INVOICE_MODEL,
                'expected'  => \Galette\Entity\PdfInvoice::class
            ], [
                'type'  => \Galette\Entity\PdfModel::RECEIPT_MODEL,
                'expected'  => \Galette\Entity\PdfReceipt::class
            ], [
                'type'  => \Galette\Entity\PdfModel::ADHESION_FORM_MODEL,
                'expected'  => \Galette\Entity\PdfAdhesionFormModel::class
            ], [
                'type'  => 0,
                'expected'  => \Galette\Entity\PdfMain::class
            ]
        ];
    }

    /**
     * Test getTypeClass
     *
     * @param int    $type     Requested type
     * @param string $expected Expected class name
     */
    #[DataProvider('typesProvider')]
    public function testGetTypeClass(int $type, string $expected): void
    {
        $this->assertSame($expected, \Galette\Entity\PdfModel::getTypeClass($type));
    }

    /**
     * Create dynamic field
     *
     * @param array<string, string|int> $field_data Field data
     */
    private function createDynamicField(array $field_data): DynamicField
    {
        $this->assertIsInt($field_data['field_type']);
        $adf = DynamicField::getFieldType($this->zdb, $field_data['field_type']);

        $stored = $adf->store($field_data);
        $error_detected = $adf->getErrors();
        $warning_detected = $adf->getWarnings();
        $this->assertTrue(
            $stored,
            implode(
                ' ',
                $adf->getErrors() + $adf->getWarnings()
            )
        );
        $this->assertEmpty($error_detected, implode(' ', $adf->getErrors()));
        $this->assertEmpty($warning_detected, implode(' ', $adf->getWarnings()));

        return $adf;
    }

    /**
     * Test every occurrence of a repeatable field reaches the replacements
     */
    public function testRepeatedOccurrencesReplacements(): void
    {
        $adf = $this->createDynamicField([
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic repeatable line',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::LINE,
            'field_required'    => 0,
            'field_repeat'      => 3
        ]);
        $this->assertTrue($adf->isRepeatable());

        //an invoice also carries contribution patterns, they all need a replacement
        $cdf = $this->createDynamicField([
            'form_name'         => 'contrib',
            'field_form'        => 'contrib',
            'field_name'        => 'Dynamic contribution date',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::DATE,
            'field_required'    => 1,
            'field_repeat'      => 1
        ]);

        $pk = \Galette\Entity\PdfModel::PK;
        $rs = new \ArrayObject([
            $pk => 42,
            'model_name' => 'Test model',
            'model_title' => 'Repeated occurrences',
            'model_subtitle' => 'The subtitle',
            'model_header' => null,
            'model_footer' => null,
            'model_body' => 'dynvalue: {DYNFIELD_' . $adf->getId() . '_ADH}',
            'model_styles' => null,
            'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
        ], \ArrayObject::ARRAY_AS_PROPS);
        $model = $this->container->make(\Galette\Entity\PdfInvoice::class, ['args' => $rs]);

        //two occurrences share a value: both have to show up
        $data = $this->dataAdherentOne() + [
            'info_field_' . $adf->getId() . '_1' => 'Same value',
            'info_field_' . $adf->getId() . '_2' => 'Another value',
            'info_field_' . $adf->getId() . '_3' => 'Same value'
        ];
        $this->createMember($data);
        $model->setMember($this->adh);

        $this->createPdfContribution($cdf);
        $model->setContribution($this->contrib);

        $this->assertSame(
            'dynvalue: Same value<br/>Another value<br/>Same value',
            $model->hbody
        );
    }

    /**
     * Test boolean and file dynamic fields replacements
     */
    public function testBooleanAndFileReplacements(): void
    {
        $bdf = $this->createDynamicField([
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic boolean',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::BOOLEAN,
            'field_required'    => 0,
            'field_repeat'      => 1
        ]);
        $fdf = $this->createDynamicField([
            'form_name'         => 'adh',
            'field_name'        => 'Dynamic file',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::FILE,
            'field_required'    => 0,
            'field_repeat'      => 3
        ]);

        $pk = \Galette\Entity\PdfModel::PK;
        $rs = new \ArrayObject([
            $pk => 42,
            'model_name' => 'Test model',
            'model_title' => 'Boolean and file',
            'model_subtitle' => 'The subtitle',
            'model_header' => null,
            'model_footer' => null,
            'model_body' => 'bool: {DYNFIELD_' . $bdf->getId() . '_ADH} file: {DYNFIELD_' . $fdf->getId() . '_ADH}',
            'model_styles' => null,
            'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
        ], \ArrayObject::ARRAY_AS_PROPS);
        $model = $this->container->make(\Galette\Entity\PdfAdhesionFormModel::class, ['args' => $rs]);

        $this->createMember($this->dataAdherentOne() + [
            'info_field_' . $bdf->getId() . '_1' => '1'
        ]);
        //files are stored by their upload; an empty occurrence is left out
        foreach ([1 => 'first.pdf', 2 => '', 3 => 'third.pdf'] as $index => $name) {
            $insert = $this->zdb->insert(\Galette\Entity\DynamicFieldsHandle::TABLE);
            $insert->values([
                'item_id' => $this->adh->id,
                'field_id' => $fdf->getId(),
                'field_form' => 'adh',
                'val_index' => $index,
                'field_val' => $name
            ]);
            $this->zdb->execute($insert);
        }
        $member = $this->container->make(\Galette\Entity\Adherent::class);
        $this->assertTrue($member->load(self::notNull($this->adh->id)));
        $model->setMember($member);

        $links = '';
        foreach ([1 => 'first.pdf', 3 => 'third.pdf'] as $index => $name) {
            $links .= sprintf(
                '<a href="%1$s%2$s">%3$s</a>',
                $this->preferences->getURL(),
                $this->routeparser->urlFor(
                    'getDynamicFile',
                    [
                        'form_name' => 'adh',
                        'id' => (string)$this->adh->id,
                        'fid' => (string)$fdf->getId(),
                        'pos' => (string)$index,
                        'name' => $name
                    ]
                ),
                $name
            );
        }
        $this->assertSame('bool: Yes file: ' . $links, $model->hbody);
    }

    /**
     * Test model replacements
     */
    public function testReplacements(): void
    {
        //create dynamic fields
        $field_data = [
            'form_name'        => 'adh',
            'field_name'        => 'Dynamic text field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::TEXT,
            'field_required'    => 1,
            'field_repeat'      => 1
        ];
        $adf = $this->createDynamicField($field_data);

        $field_data = [
            'form_name'         => 'contrib',
            'field_form'        => 'contrib',
            'field_name'        => 'Dynamic date field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_WRITE,
            'field_type'        => DynamicField::DATE,
            'field_required'    => 1,
            'field_repeat'      => 1
        ];
        $cdf = $this->createDynamicField($field_data);

        $field_data = [
            'form_name'        => 'prefs',
            'field_name'        => 'Settings line field',
            'field_perm'        => \Galette\Entity\FieldsConfig::USER_READ,
            'field_type'        => DynamicField::LINE,
            'field_required'    => 0,
            'field_repeat'      => 1
        ];
        $pdf = $this->createDynamicField($field_data);

        $preferences = [];
        foreach ($this->preferences->getDefaults() as $key => $value) {
            $preferences[$key] = $value;
        }
        $preferences['pref_currency'] = 'EUR';

        //create a value for the dynamic field
        $post = [
            'info_field_' . $pdf->getId() . '_1' => 'A dynamic value in settings \o/',
        ];

        $post = array_merge($preferences, $post);

        $this->assertTrue(
            $this->preferences->check($post, $this->login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $this->assertTrue($this->preferences->store());

        //prepare model
        $pk = \Galette\Entity\PdfModel::PK;
        $rs = new \ArrayObject([
            $pk => 42,
            'model_name' => 'Test model',
            'model_title' => 'A simple tmodel for tests',
            'model_subtitle' => 'The subtitle',
            'model_header' => null,
            'model_footer' => null,
            'model_body' => 'name: {NAME_ADH} login: {LOGIN_ADH} birthdate: {ADH_BIRTH_DATE} created: {ADH_CREATION_DATE} dynlabel: {LABEL_DYNFIELD_'
            . $adf->getId() . '_ADH} dynvalue: {INPUT_DYNFIELD_' . $adf->getId() . '_ADH} '
            . '- enddate: {CONTRIB_END_DATE} amount: {CONTRIB_AMOUNT} ({CONTRIB_AMOUNT_LETTERS}) with currency: {CONTRIB_AMOUNT_CURRENCY} dynlabel: '
            . '{LABEL_DYNFIELD_' . $cdf->getId() . '_CONTRIB} dynvalue: {INPUT_DYNFIELD_' . $cdf->getId() . '_CONTRIB}'
            . ' pref dynlabel: {LABEL_DYNFIELD_' . $pdf->getId() . '_PREFS} pref dynvalue: {DYNFIELD_' . $pdf->getId() . '_PREFS}',
            'model_styles' => null,
            'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
        ], \ArrayObject::ARRAY_AS_PROPS);
        $model = $this->container->make(\Galette\Entity\PdfInvoice::class, ['args' => $rs]);

        $data = $this->dataAdherentOne() + [
            'info_field_' . $adf->getId() . '_1' => 'My value (:'
        ];
        $this->createMember($data);
        $model->setMember($this->adh);

        $this->createPdfContribution($cdf);
        $model->setContribution($this->contrib);

        $this->assertStringContainsString(
            '<td id="pdf_assoname"><strong id="asso_name">Galette</strong><br/></td>',
            $model->hheader
        );

        //logo is embedded, PHPUnit regular expression constraint fails on such a long subject
        $this->assertSame(
            1,
            preg_match(
                '/<td id="pdf_logo"><img src="data:image\/[a-z]+;base64,[A-Za-z0-9+\/=]++" width="\d+" height="\d+" alt="" \/><\/td>/',
                $model->hheader
            )
        );

        $this->assertSame(
            '<div id="pdf_footer">
    Association Galette - Galette
-
  <br/>
    
</div>',
            $model->hfooter
        );

        $this->assertNotEmpty($this->adh->creation_date);
        $this->assertSame(
            'name: DURAND René login: arthur.hamon' . $this->seed . ' birthdate: ' . $data['ddn_adh'] . ' created: ' . $this->adh->creation_date . ' dynlabel: Dynamic text field dynvalue: '
            . 'My value (: '
            . '- enddate: ' . $this->contrib->end_date . ' amount: 92 (ninety-two) with currency: €92.00 dynlabel: Dynamic date field '
            . 'dynvalue: 2020-12-03 pref dynlabel: Settings line field pref dynvalue: A dynamic value in settings \o/',
            $model->hbody
        );

        $legend = $model->getLegend();
        $this->assertCount(4, $legend);
        $this->assertArrayHasKey('main', $legend);
        $this->assertArrayHasKey('member', $legend);
        $this->assertArrayHasKey('documents', $legend);
        $this->assertArrayHasKey('contribution', $legend);

        $this->assertCount(15, $legend['main']['patterns']);
        $this->assertCount(35, $legend['member']['patterns']);
        $this->assertTrue(isset($legend['member']['patterns']['label_dynfield_' . $adf->getId() . '_adh']));
        $this->assertCount(6, $legend['documents']['patterns']);
        $this->assertCount(29, $legend['contribution']['patterns']);
        $this->assertTrue(isset($legend['contribution']['patterns']['label_dynfield_' . $cdf->getId() . '_contrib']));
    }

    /**
     * Test documents replacements
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDocumentsReplacements(): void
    {
        $status = $this->createDocument('status.pdf', \Galette\Repository\Documents::STATUS, \Galette\Entity\FieldsConfig::ALL);
        $status_old = $this->createDocument('status-2020.pdf', \Galette\Repository\Documents::STATUS, \Galette\Entity\FieldsConfig::USER_READ);
        $noaccess = $this->createDocument('noaccess.pdf', \Galette\Repository\Documents::STATUS, \Galette\Entity\FieldsConfig::NOBODY);
        //"$10" must not be read as a backreference
        $other = $this->createDocument('budget_$10.pdf', 'An other document type', \Galette\Entity\FieldsConfig::STAFF);

        $pk = \Galette\Entity\PdfModel::PK;
        $rs = new \ArrayObject([
            $pk => 42,
            'model_name' => 'Test model',
            'model_title' => null,
            'model_subtitle' => null,
            'model_header' => null,
            'model_footer' => null,
            'model_body' => 'doc: {DOCUMENT_' . $other->getId() . '} status: {DOCUMENTS_STATUS} rules: {DOCUMENTS_RULES}'
                . ' noaccess: {DOCUMENT_' . $noaccess->getId() . '} page: {DOCUMENTS_URI}',
            'model_styles' => null,
            'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
        ], \ArrayObject::ARRAY_AS_PROPS);
        $model = $this->container->make(\Galette\Entity\PdfMain::class, ['args' => $rs]);

        $base_url = $this->preferences->getURL();
        $link = (fn(\Galette\Entity\Document $document): string => sprintf(
            '<a href="%1$s%2$s">%3$s</a>',
            $base_url,
            $this->routeparser->urlFor('getDocumentFile', ['id' => (string)$document->getId()]),
            $document->getDocumentFilename()
        ));

        //an inaccessible document has no pattern, it is left as is
        $this->assertSame(
            'doc: ' . $link($other)
            . ' status: <ul><li>' . $link($status) . '</li><li>' . $link($status_old) . '</li></ul>'
            . ' rules: '
            . ' noaccess: {DOCUMENT_' . $noaccess->getId() . '}'
            . ' page: ' . $base_url . $this->routeparser->urlFor('documentsPublicList'),
            $model->hbody
        );

        $legend = $model->getLegend();
        $this->assertArrayHasKey('documents', $legend);
        $patterns = $legend['documents']['patterns'];
        $this->assertIsArray($patterns);
        $this->assertCount(9, $patterns);
        $this->assertSame('/{DOCUMENT_' . $other->getId() . '}/', $patterns['document_' . $other->getId()]['pattern']);
        $this->assertSame('Link to document "budget_$10.pdf" (Staff member)', $patterns['document_' . $other->getId()]['title']);
        $this->assertArrayNotHasKey('document_' . $noaccess->getId(), $patterns);
        $this->assertSame('Links to "Association status" documents', $patterns['documents_status']['title']);

        //documents change between patterns and values: a removed one is emptied, a new one is ignored
        $delete = $this->zdb->delete(\Galette\Entity\Document::TABLE);
        $delete->where([\Galette\Entity\Document::PK => $other->getId()]);
        $this->zdb->execute($delete);
        $this->createDocument('new.pdf', \Galette\Repository\Documents::RULES, \Galette\Entity\FieldsConfig::ALL);
        $model->setDocuments();

        $this->assertStringStartsWith('doc:  status: ', $model->hbody);
    }

    /**
     * Test logos are embedded twice as large as they are displayed
     */
    public function testLogosReplacements(): void
    {
        $source = sys_get_temp_dir() . '/galette-upload-' . uniqid() . '.png';
        imagepng(imagecreatetruecolor(1200, 400), $source);
        $this->assertTrue((new \Galette\Core\Logo())->storeFile(new \Slim\Psr7\UploadedFile(
            fileNameOrStream: $source,
            name: 'logo.png',
            size: filesize($source),
            error: UPLOAD_ERR_OK
        )));

        try {
            $rs = new \ArrayObject([
                \Galette\Entity\PdfModel::PK => 42,
                'model_name' => 'Test model',
                'model_title' => null,
                'model_subtitle' => null,
                'model_header' => null,
                'model_footer' => null,
                'model_body' => '{ASSO_LOGO}|{ASSO_PRINT_LOGO}',
                'model_styles' => null,
                'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
            ], \ArrayObject::ARRAY_AS_PROPS);
            $model = $this->container->make(\Galette\Entity\PdfMain::class, ['args' => $rs]);

            $logos = explode('|', $model->hbody);
            $this->assertCount(2, $logos);
            foreach ($logos as $logo) {
                $this->assertSame(
                    1,
                    preg_match('#^<img src="data:image/png;base64,([^"]+)" width="200" height="67" alt="" />$#', $logo, $matches)
                );
                $this->assertArrayHasKey(1, $matches);
                [$width, $height] = getimagesizefromstring(base64_decode($matches[1]));
                $this->assertSame([400, 133], [$width, $height]);
            }
        } finally {
            $this->assertTrue((new \Galette\Core\Logo())->delete());
        }
    }

    /**
     * Test plain values are escaped in PDF, values stored as HTML are not
     */
    public function testPlainValuesAreEscaped(): void
    {
        $ids = $this->createMemberWithMarkupLikeValues();

        $pk = \Galette\Entity\PdfModel::PK;
        $rs = new \ArrayObject([
            $pk => 42,
            'model_name' => 'Test model',
            'model_title' => null,
            'model_subtitle' => null,
            'model_header' => null,
            'model_footer' => null,
            'model_body' => '{NICKNAME_ADH}|{LABEL_DYNFIELD_' . $ids['line'] . '_ADH}|{DYNFIELD_' . $ids['line'] . '_ADH}'
                . '|{DYNFIELD_' . $ids['choice'] . '_ADH}',
            'model_styles' => null,
            'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
        ], \ArrayObject::ARRAY_AS_PROPS);
        $model = $this->container->make(\Galette\Entity\PdfAdhesionFormModel::class, ['args' => $rs]);
        $model->setMember($this->adh);

        $this->assertSame(
            'Tom &amp;amp; Jerry|Notes &amp; co|R &amp; D|Bed &amp;amp; breakfast',
            $model->hbody
        );
    }

    /**
     * Test multiline address replacements
     */
    public function testMultilineAddressReplacements(): void
    {
        $pk = \Galette\Entity\PdfModel::PK;
        $rs = new \ArrayObject([
            $pk => 42,
            'model_name' => 'Test model',
            'model_title' => null,
            'model_subtitle' => null,
            'model_header' => null,
            'model_footer' => null,
            'model_body' => 'asso: {ASSO_ADDRESS_MULTI} adh: {ADDRESS_ADH_MULTI}',
            'model_styles' => null,
            'model_parent' => \Galette\Entity\PdfModel::MAIN_MODEL
        ], \ArrayObject::ARRAY_AS_PROPS);
        $model = $this->container->make(\Galette\Entity\PdfAdhesionFormModel::class, ['args' => $rs]);

        $data = $this->dataAdherentOne();
        $data['adresse_adh'] = "66, boulevard De Oliveira\nBâtiment B, 3rd floor";
        $this->createMember($data);
        $model->setMember($this->adh);

        $asso_address = $this->preferences->getPostalAddress();
        //make sure the tested addresses are relevant
        $this->assertStringContainsString("\n", $asso_address);
        $this->assertStringContainsString("\n", $this->adh->getAddress());

        $this->assertSame(
            sprintf(
                'asso: %s adh: 66, boulevard De Oliveira<br/>Bâtiment B, 3rd floor',
                str_replace("\n", '<br/>', $asso_address)
            ),
            $model->hbody
        );

        //no leftover newline, it would be rendered as an extra leading space
        $this->assertStringNotContainsString("\n", $model->hbody);
    }

    /**
     * Create test contribution in database
     *
     * @param DynamicField $cdf Contribution dynamic field
     */
    protected function createPdfContribution(DynamicField $cdf): void
    {
        $bdate = new DateTime(); // 2020-11-07
        $bdate->sub(new \DateInterval('P5M')); // 2020-06-07
        $bdate->add(new \DateInterval('P3D')); // 2020-06-10

        $edate = clone $bdate;
        $edate->add(new \DateInterval('P1Y'));

        $dyndate = new DateTime('2020-12-03 22:56:53');

        $data = [
            'id_adh' => $this->adh->id,
            'id_type_cotis' => 1,
            'montant_cotis' => 92,
            'type_paiement_cotis' => 3,
            'info_cotis' => 'FAKER' . $this->seed,
            'date_enreg' => $bdate->format('Y-m-d'),
            'date_debut_cotis' => $bdate->format('Y-m-d'),
            'date_fin_cotis' => $edate->format('Y-m-d'),
            'info_field_' . $cdf->getId() . '_1' => $dyndate->format('Y-m-d')
        ];
        $this->logSuperAdmin();
        $this->createContrib($data);
        $this->login->logout();
    }

    /**
     * Test labels of member variables are translated
     */
    public function testMemberVariablesLabels(): void
    {
        $this->i18n->changeLanguage('fr_FR');
        $model = $this->container->make(\Galette\Entity\PdfAdhesionFormModel::class);
        $patterns = $model->getLegend()['member']['patterns'];
        $this->assertIsArray($patterns);

        $this->assertSame('Titre', $patterns['adh_title']['title']);
        $this->assertSame('Identifiant', $patterns['adh_login']['title']);
        $this->assertSame('Identifiant', $patterns['_adh_login']['title']);
    }

    /**
     * Test model storage in db
     */
    public function testStorage(): void
    {
        $model = $this->container->make(\Galette\Entity\PdfInvoice::class);

        $orig_title = $model->title;
        $this->assertSame('_T("Invoice") {CONTRIBUTION_YEAR}-{CONTRIBUTION_ID}', $orig_title);

        $model->title = 'Another test';
        $this->assertTrue($model->store());

        $model = $this->container->make(\Galette\Entity\PdfInvoice::class);
        $this->assertSame('Another test', $model->title);
    }
}
