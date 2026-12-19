<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Entity\ContributionsTypes;
use Galette\Tests\GaletteRoutingTestCase;

/**
 * Contributions types controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ContributionsTypesController extends GaletteRoutingTestCase
{
    protected int $seed = 20261011103000;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(ContributionsTypes::TABLE);
        $delete->where->like('libelle_type_cotis', 'Test type %');
        $this->zdb->execute($delete);

        $defaults = $this->preferences->getDefaults();
        $this->preferences->pref_beg_membership = $defaults['pref_beg_membership'];
        $this->preferences->pref_membership_ext = $defaults['pref_membership_ext'];

        parent::tearDown();
    }

    /**
     * Test contributions types are managed by staff only
     */
    public function testAccess(): void
    {
        $this->grantToRole(\Galette\Access\Roles::MANAGER, ['contribution:create', 'transaction:attach']);

        $this->logGroupManager();
        $requests = [
            $this->createRequest('contributionsTypes'),
            $this->createRequest('editContributionType', ['id' => '1']),
            $this->createRequest('doAddContributionType', [], 'POST')
                ->withParsedBody(['libelle_type_cotis' => 'Test type by manager', 'cotis_extension' => '0']),
            $this->createRequest('doEditContributionType', ['id' => '1'], 'POST')
                ->withParsedBody(['libelle_type_cotis' => 'Test type by manager', 'cotis_extension' => '0']),
        ];
        foreach ($requests as $request) {
            $this->expectAuthMiddlewareRefused($this->app->handle($request));
        }
        $this->login->logOut();

        $select = $this->zdb->select(ContributionsTypes::TABLE);
        $select->where(['libelle_type_cotis' => 'Test type by manager', 'cotis_extension' => '0']);
        $this->assertCount(0, $this->zdb->execute($select));

        $this->logSuperAdmin();
        $request = $this->createRequest('doAddContributionType', [], 'POST')
            ->withParsedBody(['libelle_type_cotis' => 'Test type by admin', 'cotis_extension' => '0']);
        $test_response = $this->app->handle($request);
        $this->assertSame(['Location' => [$this->routeparser->urlFor('contributionsTypes')]], $test_response->getHeaders());

        $select = $this->zdb->select(ContributionsTypes::TABLE);
        $select->where(['libelle_type_cotis' => 'Test type by admin', 'cotis_extension' => '0']);
        $this->assertCount(1, $this->zdb->execute($select));
    }

    /**
     * Test keeping translations when a label changes
     */
    public function testRenameKeepsTranslations(): void
    {
        $this->logSuperAdmin();
        $this->i18n->changeLanguage('en_US');
        $l10n = $this->container->get(\Galette\Core\L10n::class);

        $ctype = new ContributionsTypes($this->zdb);
        $this->assertTrue($ctype->add(label: 'Test type to rename', description: '', amount: null, extension: 0));
        $id = $ctype->getIdByLabel('Test type to rename');
        $this->assertTrue($l10n->updateDynamicTranslation('Test type to rename', 'fr_FR.utf8', 'Type de test à renommer'));

        //edit form proposes to keep translations
        $test_response = $this->app->handle($this->createRequest('editContributionType', ['id' => (string)$id]));
        $this->assertStringContainsString(
            'name="keep_translations" id="libelle_type_cotis-keep-translations" value="1" checked="checked"',
            (string)$test_response->getBody()
        );

        $request = $this->createRequest('doEditContributionType', ['id' => (string)$id], 'POST')
            ->withParsedBody([
                'libelle_type_cotis' => 'Test type renamed',
                'cotis_extension' => '0',
                'keep_translations' => '1'
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame('Type de test à renommer', $l10n->getDynamicTranslation('Test type renamed', 'fr_FR.utf8'));

        //unchecked box: translations are reset
        $request = $this->createRequest('doEditContributionType', ['id' => (string)$id], 'POST')
            ->withParsedBody([
                'libelle_type_cotis' => 'Test type renamed again',
                'cotis_extension' => '0'
            ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(301, $test_response->getStatusCode());
        $this->assertSame('', $l10n->getDynamicTranslation('Test type renamed again', 'fr_FR.utf8'));

        //core labels have no checkbox
        $test_response = $this->app->handle($this->createRequest('editContributionType', ['id' => '1']));
        $body = (string)$test_response->getBody();
        $this->assertStringNotContainsString('name="keep_translations"', $body);
        $this->assertStringContainsString('libelle_type_cotis-translation-hint', $body);
    }

    /**
     * Test the kind of a contribution type sets its extension
     */
    public function testKindSetsExtension(): void
    {
        $this->logSuperAdmin();

        $cases = [
            //a donation never extends membership, whatever the extension
            'Test type donation' => [['cotis_kind' => 'donation', 'cotis_extension' => '3'], ContributionsTypes::DONATION_TYPE],
            //a fee always does: no extension means the default one
            'Test type fee default' => [['cotis_kind' => 'fee', 'cotis_extension' => '0'], ContributionsTypes::DEFAULT_TYPE],
            'Test type fee months' => [['cotis_kind' => 'fee', 'cotis_extension' => '3'], 3],
            //without a kind, the extension is stored as posted
            'Test type no kind' => [['cotis_extension' => '0'], ContributionsTypes::DONATION_TYPE],
        ];
        foreach ($cases as $label => [$post, $expected]) {
            $request = $this->createRequest('doAddContributionType', [], 'POST')
                ->withParsedBody(['libelle_type_cotis' => $label] + $post);
            $this->app->handle($request);

            $select = $this->zdb->select(ContributionsTypes::TABLE);
            $select->where(['libelle_type_cotis' => $label]);
            $row = $this->zdb->execute($select)->current();
            $this->assertNotNull($row, $label);
            $this->assertSame($expected, (int)$row->cotis_extension, $label);
        }

        //an existing fee becomes a donation
        $ctype = new ContributionsTypes($this->zdb);
        $id = $ctype->getIdByLabel('Test type fee months');
        $this->assertIsInt($id);
        $request = $this->createRequest('doEditContributionType', ['id' => (string)$id], 'POST')
            ->withParsedBody([
                'libelle_type_cotis' => 'Test type fee months',
                'cotis_kind' => 'donation',
                'cotis_extension' => '3'
            ]);
        $this->app->handle($request);
        $this->assertTrue($ctype->load($id));
        $this->assertSame(ContributionsTypes::DONATION_TYPE, $ctype->extension);
    }

    /**
     * Test the kind and the extension shown in the list and the form
     */
    public function testExtensionLabels(): void
    {
        $this->logSuperAdmin();
        $this->i18n->changeLanguage('en_US');

        //rolling membership: the default extension is a number of months
        $this->preferences->pref_beg_membership = '';
        $this->preferences->pref_membership_ext = 12;
        $body = (string)$this->app->handle($this->createRequest('contributionsTypes'))->getBody();
        $this->assertStringContainsString('As set in preferences (12 months)', $body);
        $this->assertMatchesRegularExpression('/<option\s+value="5"/', $body);
        $this->assertStringContainsString('Membership fee', $body);
        $this->assertStringContainsString('Donation', $body);
        $this->assertStringNotContainsString('Until the end of the membership period', $body);

        //the form of a donation hides the extension
        $body = (string)$this->app->handle($this->createRequest('editContributionType', ['id' => '4']))->getBody();
        $this->assertMatchesRegularExpression('/class="field inline cotis-extension-field displaynone"/', $body);
        $this->assertMatchesRegularExpression('/<option\s+value="donation"\s+selected="selected"/', $body);

        //the form of a fee shows it
        $body = (string)$this->app->handle($this->createRequest('editContributionType', ['id' => '1']))->getBody();
        $this->assertStringContainsString('class="field inline cotis-extension-field"', $body);
        $this->assertMatchesRegularExpression('/<option\s+value="fee"\s+selected="selected"/', $body);

        //fixed beginning date: membership lasts until the end of the period, months are not offered
        $this->preferences->pref_beg_membership = '01/09';
        $this->preferences->pref_membership_ext = '';
        $body = (string)$this->app->handle($this->createRequest('contributionsTypes'))->getBody();
        $this->assertStringContainsString('Until the end of the membership period (31/08)', $body);
        $this->assertStringNotContainsString('As set in preferences', $body);
        $this->assertDoesNotMatchRegularExpression('/<option\s+value="5"/', $body);
    }

    /**
     * Post a contribution type with an amount
     *
     * @param string $amount Posted amount
     * @param ?int   $id     Contribution type id, null to add one
     */
    private function postAmount(string $amount, ?int $id = null): void
    {
        $this->flash_data = [];
        $this->app->handle(
            $this->createRequest(
                $id === null ? 'doAddContributionType' : 'doEditContributionType',
                $id === null ? [] : ['id' => (string)$id],
                'POST'
            )->withParsedBody([
                'libelle_type_cotis' => 'Test type amount',
                'cotis_extension' => '0',
                'amount' => $amount
            ])
        );
    }

    /**
     * Get stored types with an amount
     *
     * @return list<array{int, float}> Identifiers and amounts
     */
    private function getStoredAmounts(): array
    {
        $select = $this->zdb->select(ContributionsTypes::TABLE);
        $select->where(['libelle_type_cotis' => 'Test type amount']);
        $stored = [];
        foreach ($this->zdb->execute($select) as $row) {
            $stored[] = [(int)$row->id_type_cotis, (float)$row->amount];
        }
        return $stored;
    }

    /**
     * Test posted amounts
     */
    public function testAmount(): void
    {
        $this->logSuperAdmin();

        foreach (['ten', '-1', '12.345'] as $amount) {
            $this->postAmount($amount);
            $this->assertSame([], $this->getStoredAmounts(), $amount);
        }

        $this->postAmount('12,50');
        $stored = $this->getStoredAmounts();
        $this->assertCount(1, $stored);
        [$id, $amount] = $stored[0];
        $this->assertSame(12.5, $amount);

        $this->preferences->pref_currency = 'XPF';
        try {
            $this->postAmount('12.40', $id);
            $this->expectFlashData(['error_detected' => [
                'Amounts have no decimals in the currency of the association',
                sprintf('Contribution type #%1$s has not been updated', $id)
            ]]);
            $this->assertSame([[$id, 12.5]], $this->getStoredAmounts());

            //already stored
            $this->postAmount('12.50', $id);
            $this->expectFlashData(['success_detected' => [
                sprintf('Contribution type #%1$s has been successfully updated!', $id)
            ]]);

            $this->postAmount('13', $id);
            $this->assertSame([[$id, 13.0]], $this->getStoredAmounts());
            $this->flash_data = [];
        } finally {
            $this->preferences->pref_currency = '';
        }
    }
}
