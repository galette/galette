<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Laminas\Db\Adapter\Adapter;

/**
 * Text tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Texts extends GaletteTestCase
{
    protected int $seed = 20260912203300;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Test getList
     */
    public function testGetList(): void
    {
        $count_texts = 13;
        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts->installInit();

        $list = $texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG);
        $this->assertCount($count_texts, $list);

        foreach (array_keys($this->i18n->getArrayList()) as $lang) {
            $list = $texts->getRefs($lang);
            $this->assertCount($count_texts, $list);
        }

        if ($this->zdb->isPostgres()) {
            $select = $this->zdb->select($this->zdb->getSequenceName($texts::TABLE, $texts::PK));
            $select->columns(['last_value']);
            $results = $this->zdb->execute($select);
            $result = $results->current();
            $this->assertGreaterThanOrEqual($count_texts, $result->last_value, 'Incorrect texts sequence ' . $result->last_value);

            $this->zdb->db->query(
                'SELECT setval(\'' . $this->zdb->getSequenceName($texts::TABLE, $texts::PK, prefixed: true) . '\', 1)',
                Adapter::QUERY_MODE_EXECUTE
            );
        }

        //reinstall texts
        $texts->installInit(check_first: false);

        $list = $texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG);
        $this->assertCount($count_texts, $list);

        if ($this->zdb->isPostgres()) {
            $select = $this->zdb->select($this->zdb->getSequenceName($texts::TABLE, $texts::PK));
            $select->columns(['last_value']);
            $results = $this->zdb->execute($select);
            $result = $results->current();
            $this->assertGreaterThanOrEqual(12, $result->last_value, 'Incorrect texts sequence ' . $result->last_value);
        }
    }

    /**
     * Test existing texts are kept on update, and missing ones restored
     */
    public function testInstallInitKeepsExisting(): void
    {
        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts->installInit(check_first: false);
        $count = count($texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG));

        $where = ['tref' => 'sub', 'tlang' => \Galette\Core\I18n::DEFAULT_LANG];
        $update = $this->zdb->update($texts::TABLE);
        $update->set(['tbody' => 'My own body'])->where($where);
        $this->zdb->execute($update);

        $delete = $this->zdb->delete($texts::TABLE);
        $delete->where(['tref' => 'pwd', 'tlang' => \Galette\Core\I18n::DEFAULT_LANG]);
        $this->zdb->execute($delete);

        $this->assertTrue($texts->installInit());
        $this->assertCount($count, $texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG));

        $select = $this->zdb->select($texts::TABLE);
        $select->where($where);
        $this->assertSame('My own body', $this->zdb->execute($select)->current()->tbody);

        //nothing missing
        $this->assertTrue($texts->installInit());
        $this->assertSame('My own body', $this->zdb->execute($select)->current()->tbody);
    }

    /**
     * Test the password recovery link is present in the mail
     *
     * @see https://bugs.galette.eu/issues/2033
     */
    public function testChangePasswordURI(): void
    {
        $member = $this->getMemberOne();

        $password = new \Galette\Core\Password($this->zdb);
        $this->assertTrue($password->generateNewPassword($member->id));

        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts
            ->setMember($member)
            ->setNoContribution()
            ->setLinkValidity()
            ->setChangePasswordURI($password);

        $texts->getTexts('pwd', \Galette\Core\I18n::DEFAULT_LANG);
        $body = $texts->getBody();

        $expected = $this->preferences->getURL() . $this->routeparser->urlFor(
            'password-recovery',
            ['hash' => $password->getToken()]
        );

        //the member has no way to set a new password without that link
        $this->assertStringNotContainsString('{CHG_PWD_URI}', $body);
        $this->assertStringContainsString($expected, $body);
    }

    /**
     * Test texts can be instantiated before preferences are loaded, as during installation
     */
    public function testInstantiateWithoutGlobalPreferences(): void
    {
        global $preferences;
        $preferences = null;

        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $this->assertArrayHasKey('documents_uri', $texts->getPatterns());
    }

    /**
     * Test documents links in mails, as plain text
     */
    #[AllowMockObjectsWithoutExpectations]
    public function testDocumentsReplacements(): void
    {
        $status = $this->createDocument('status.pdf', \Galette\Repository\Documents::STATUS, \Galette\Entity\FieldsConfig::ALL);
        //an HTML entity in a file name must not be decoded
        $minutes = $this->createDocument('minutes&amp;2026.pdf', \Galette\Repository\Documents::MINUTES, \Galette\Entity\FieldsConfig::USER_READ);

        $update = $this->zdb->update(\Galette\Entity\Texts::TABLE);
        $update
            ->set(['tbody' => 'status: {DOCUMENTS_STATUS} minutes: {DOCUMENT_' . $minutes->getId() . '}'])
            ->where(['tref' => 'pwd', 'tlang' => \Galette\Core\I18n::DEFAULT_LANG]);
        $this->zdb->execute($update);

        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts
            ->setMember($this->getMemberOne())
            ->setNoContribution();
        $texts->getTexts('pwd', \Galette\Core\I18n::DEFAULT_LANG);

        $url = (fn(\Galette\Entity\Document $document): string => $this->preferences->getURL()
            . $this->routeparser->urlFor('getDocumentFile', ['id' => (string)$document->getId()]));

        $this->assertSame(
            'status: - status.pdf (' . $url($status) . ') minutes: minutes&amp;2026.pdf (' . $url($minutes) . ')',
            $texts->getBody()
        );
    }

    /**
     * Test plain values keep their text in mails
     */
    public function testPlainValuesKeepTheirText(): void
    {
        $ids = $this->createMemberWithMarkupLikeValues();

        $update = $this->zdb->update(\Galette\Entity\Texts::TABLE);
        $update
            ->set([
                'tbody' => '{NICKNAME_ADH}|{LABEL_DYNFIELD_' . $ids['line'] . '_ADH}|{DYNFIELD_' . $ids['line'] . '_ADH}'
                    . '|{DYNFIELD_' . $ids['choice'] . '_ADH}'
            ])
            ->where(['tref' => 'pwd', 'tlang' => \Galette\Core\I18n::DEFAULT_LANG]);
        $this->zdb->execute($update);

        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts
            ->setMember($this->adh)
            ->setNoContribution();
        $texts->getTexts('pwd', \Galette\Core\I18n::DEFAULT_LANG);

        //an entity typed in a plain value is kept as typed; a stored HTML value is decoded once
        $this->assertSame(
            'Tom &amp; Jerry|Notes & co|R & D|Bed &amp; breakfast',
            $texts->getBody()
        );
    }
}
