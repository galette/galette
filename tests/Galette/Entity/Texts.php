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
        $this->zdb->execute($this->zdb->delete(\Galette\Entity\Texts::TABLE));
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Get texts
     */
    private function getTexts(): \Galette\Entity\Texts
    {
        return $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
    }

    /**
     * Get stored texts
     *
     * @return list<array<string, mixed>>
     */
    private function getStored(): array
    {
        return $this->zdb->execute($this->zdb->select(\Galette\Entity\Texts::TABLE))->toArray();
    }

    /**
     * Get state of a text in the list
     *
     * @param string $ref  Reference
     * @param string $lang Language
     */
    private function getListedState(string $ref, string $lang): string
    {
        return array_column($this->getTexts()->getRefs($lang), 'state', 'tref')[$ref];
    }

    /**
     * Test default texts are used in all languages, and never stored
     */
    public function testDefaults(): void
    {
        $texts = $this->getTexts();
        foreach (array_keys($this->i18n->getArrayList()) as $lang) {
            $refs = $texts->getRefs($lang);
            $this->assertCount(17, $refs);
            foreach ($refs as $ref) {
                $this->assertSame($texts::STATE_DEFAULT, $ref['state']);
                $text = $texts->getTexts($ref['tref'], $lang);
                $this->assertSame($lang, $text->tlang);
                //labels of the list are in the language of the user
                $this->assertSame($texts->getDefault($ref['tref'], $this->i18n->getID())['tcomment'] ?? null, $ref['tcomment']);
                $this->assertFalse($ref['tref'] === 'pwd' && $ref['to_admin']);
                $this->assertNull($ref['plugin']);
                $this->assertStringContainsString("\n\n", $text->tbody, $lang . ' ' . $ref['tref']);
                $this->assertDoesNotMatchRegularExpression('/{(BR|NEWLINE)}/', $text->tbody, $lang . ' ' . $ref['tref']);
            }
        }

        $this->assertStringStartsWith('Hello,', $texts->getTexts('pwd', 'en_US')->tbody);
        $this->assertNotSame($texts->getTexts('pwd', 'en_US')->tbody, $texts->getTexts('pwd', 'fr_FR')->tbody);
        $this->assertSame([], $this->getStored());
    }

    /**
     * Test a default text saved as is remains the default one
     */
    public function testSaveUnchanged(): void
    {
        $texts = $this->getTexts();
        foreach (array_keys($this->i18n->getArrayList()) as $lang) {
            foreach ($texts->getRefs($lang) as $ref) {
                $text = $texts->getTexts($ref['tref'], $lang);
                //as browsers send it
                $body = str_replace("\n", "\r\n", $text->tbody);
                $this->assertTrue($texts->setTexts(ref: $ref['tref'], lang: $lang, subject: $text->tsubject, body: $body));
            }
        }
        $this->assertSame([], $this->getStored());
    }

    /**
     * Test customizing a text, then going back to the default one
     */
    public function testCustomize(): void
    {
        $texts = $this->getTexts();
        $default = $texts->getTexts('pwd', 'fr_FR');

        //the subject alone is enough
        $this->assertTrue($texts->setTexts(ref: 'pwd', lang: 'fr_FR', subject: 'Mon sujet', body: $default->tbody));
        $text = $texts->getTexts('pwd', 'fr_FR');
        $this->assertSame('Mon sujet', $text->tsubject);
        $this->assertSame($default->tbody, $text->tbody);
        $this->assertSame($texts::STATE_CUSTOM, $text->state);

        $this->assertTrue($texts->setTexts(ref: 'pwd', lang: 'fr_FR', subject: 'Mon sujet', body: "Un\r\ndeux"));
        $this->assertSame("Un\ndeux", $texts->getTexts('pwd', 'fr_FR')->tbody);
        $this->assertCount(1, $this->getStored());
        $this->assertSame($texts::STATE_CUSTOM, $this->getListedState('pwd', 'fr_FR'));
        //others do not change
        $this->assertSame($texts::STATE_DEFAULT, $this->getListedState('pwd', 'en_US'));
        $this->assertSame($texts::STATE_DEFAULT, $this->getListedState('sub', 'fr_FR'));

        $this->assertTrue($texts->reset('pwd', 'fr_FR'));
        $this->assertSame([], $this->getStored());
        $this->assertSame($default->tbody, $texts->getTexts('pwd', 'fr_FR')->tbody);

        //typing the default text again also goes back to it
        $texts->setTexts(ref: 'pwd', lang: 'fr_FR', subject: 'Mon sujet', body: 'Mon texte');
        $texts->setTexts(ref: 'pwd', lang: 'fr_FR', subject: $default->tsubject, body: $default->tbody);
        $this->assertSame([], $this->getStored());

        $texts->setTexts(ref: 'pwd', lang: 'fr_FR', subject: 'Mon sujet', body: 'Mon texte');
        $texts->setTexts(ref: 'sub', lang: 'en_US', subject: 'My subject', body: 'My text');
        $this->assertTrue($texts->resetAll());
        $this->assertSame([], $this->getStored());
    }

    /**
     * Test changes of the default text are reported once it has been customized
     */
    public function testOutdated(): void
    {
        $texts = $this->getTexts();
        $texts->setTexts(ref: 'pwd', lang: 'en_US', subject: 'My subject', body: 'My text');
        $this->assertSame($texts::STATE_CUSTOM, $this->getListedState('pwd', 'en_US'));

        $update = $this->zdb->update($texts::TABLE);
        $update->set(['tdefault_sum' => 'sum of a former text']);
        $this->zdb->execute($update);
        $this->assertSame($texts::STATE_OUTDATED, $this->getListedState('pwd', 'en_US'));
        $this->assertSame($texts::STATE_OUTDATED, $texts->getTexts('pwd', 'en_US')->state);
        $this->assertSame('My text', $texts->getTexts('pwd', 'en_US')->tbody);

        //it is tied already: nothing changes
        $texts->tieToDefaults();
        $this->assertSame($texts::STATE_OUTDATED, $this->getListedState('pwd', 'en_US'));

        //saving it again keeps it, knowing the new default text
        $texts->setTexts(ref: 'pwd', lang: 'en_US', subject: 'My subject', body: 'My text');
        $this->assertSame($texts::STATE_CUSTOM, $this->getListedState('pwd', 'en_US'));
        $this->assertCount(1, $this->getStored());
    }

    /**
     * Test texts stored before 2.0.0 are tied to current default ones
     */
    public function testTieToDefaults(): void
    {
        $texts = $this->getTexts();
        $texts->setTexts(ref: 'pwd', lang: 'en_US', subject: 'My subject', body: 'My text');
        $expected = $this->getStored()[0]['tdefault_sum'];
        $this->assertNotNull($expected);

        $this->zdb->execute($this->zdb->update($texts::TABLE)->set(['tdefault_sum' => null]));
        $this->assertSame($texts::STATE_CUSTOM, $this->getListedState('pwd', 'en_US'));
        //as an unknown text, such as one of a disabled plugin
        $insert = $this->zdb->insert($texts::TABLE);
        $insert->values(['tref' => 'fake_gone', 'tlang' => 'en_US', 'tsubject' => 'Gone', 'tbody' => 'Gone']);
        $this->zdb->execute($insert);

        $texts->tieToDefaults();
        $this->assertEquals(
            ['pwd' => $expected, 'fake_gone' => null],
            array_column($this->getStored(), 'tdefault_sum', 'tref')
        );
        $this->assertNotContains('fake_gone', array_column($texts->getRefs('en_US'), 'tref'));
        $this->assertSame('Gone', $texts->getTexts('fake_gone', 'en_US')->tbody);
    }

    /**
     * Test a text that does not exist
     */
    public function testUnknown(): void
    {
        $texts = $this->getTexts();
        $this->assertFalse($texts->setTexts(ref: 'fake_text', lang: 'en_US', subject: 'Subject', body: 'Body'));
        $this->assertFalse($texts->setTexts(ref: 'pwd', lang: 'xx_XX', subject: 'Subject', body: 'Body'));
        $this->assertSame([], $this->getStored());

        try {
            $texts->getTexts('fake_text', 'en_US');
            $this->fail('An unknown text has been found');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unknown text "fake_text"', $e->getMessage());
        }

        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to store unknown text "fake_text"');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Unable to store unknown text "pwd" (xx_XX)');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Cannot get text `fake_text`');
    }

    /**
     * Test former line break variables still work, but are no longer proposed
     */
    public function testFormerLineBreaks(): void
    {
        $texts = $this->getTexts();
        $insert = $this->zdb->insert($texts::TABLE);
        $insert->values([
            'tref'      => 'pwd',
            'tlang'     => 'en_US',
            'tsubject'  => 'Former',
            'tbody'     => 'Hello,{NEWLINE}first{BR}second'
        ]);
        $this->zdb->execute($insert);
        $this->assertSame("Hello,\n\nfirst\nsecond", $texts->getTexts('pwd', 'en_US')->tbody);

        $texts->setCurrent('pwd');
        $this->assertSame(['link_validity', 'change_pass_uri'], array_keys($texts->getLegend()['mail']['patterns']));
        $texts->setCurrent('newadh');
        $this->assertArrayNotHasKey('mail', $texts->getLegend());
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
        $this->assertTrue($password->generateNewPassword(self::notNull($member->id)));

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
     * Test texts only need the preferences they are given, as during installation
     */
    public function testInstantiateFromGivenPreferences(): void
    {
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

        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts->setTexts(
            ref: 'pwd',
            lang: \Galette\Core\I18n::DEFAULT_LANG,
            subject: 'Test',
            body: 'status: {DOCUMENTS_STATUS} minutes: {DOCUMENT_' . $minutes->getId() . '}'
        );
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

        $texts = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $texts->setTexts(
            ref: 'pwd',
            lang: \Galette\Core\I18n::DEFAULT_LANG,
            subject: 'Test',
            body: '{NICKNAME_ADH}|{LABEL_DYNFIELD_' . $ids['line'] . '_ADH}|{DYNFIELD_' . $ids['line'] . '_ADH}'
                . '|{DYNFIELD_' . $ids['choice'] . '_ADH}'
        );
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

    /**
     * Test texts of plugins are listed, customized and sent like core ones
     */
    public function testPluginTexts(): void
    {
        $plugin = new class extends \Galette\Core\GalettePlugin implements \Galette\Core\Plugins\TextsProviderInterface {
            /**
             * Is the plugin installed?
             */
            public function isInstalled(): bool
            {
                return true;
            }

            /**
             * Get default texts
             *
             * @return list<array{tref: string, tsubject: string, tbody: string, tcomment: string}>
             */
            public function getTexts(): array
            {
                return [
                    [
                        'tref'      => 'fake_lent',
                        'tsubject'  => '[{ASSO_NAME}] {OBJECT_NAME} lent',
                        'tbody'     => 'Hello {NAME_ADH},{NEWLINE}give back {OBJECT_NAME}.',
                        'tcomment'  => 'Object lent'
                    ],
                    [
                        'tref'      => 'fake_with_a_reference_too_long',
                        'tsubject'  => 'Ignored',
                        'tbody'     => 'Ignored',
                        'tcomment'  => 'Ignored'
                    ],
                    [
                        'tref'      => 'sub',
                        'tsubject'  => 'Ignored',
                        'tbody'     => 'Ignored',
                        'tcomment'  => 'Ignored'
                    ]
                ];
            }

            /**
             * Get patterns
             *
             * @return array<string, array{title: string, pattern: string}>
             */
            public function getTextsPatterns(): array
            {
                return [
                    'object_name' => [
                        'title'     => 'Object name',
                        'pattern'   => '/{OBJECT_NAME}/'
                    ]
                ];
            }
        };

        $plugins = $this->createStub(\Galette\Core\Plugins::class);
        $plugins->method('getActiveModules')->willReturn(['fake' => ['name' => 'Fake plugin']]);
        $plugins->method('getPlugin')->willReturn($plugin);

        $texts = $this->container->make(
            \Galette\Entity\Texts::class,
            ['preferences' => $this->preferences, 'plugins' => $plugins]
        );
        $without = $this->container->make(\Galette\Entity\Texts::class, ['preferences' => $this->preferences]);
        $core_count = count($without->getRefs(\Galette\Core\I18n::DEFAULT_LANG));

        //plugin text is listed, invalid ones are left out; core text is kept
        $refs = array_column($texts->getRefs(\Galette\Core\I18n::DEFAULT_LANG), 'tref');
        $this->assertCount($core_count + 1, $refs);
        $this->assertContains('fake_lent', $refs);
        $this->assertNotContains('fake_with_a_reference_too_long', $refs);
        $mtxt = $texts->getTexts('sub', \Galette\Core\I18n::DEFAULT_LANG);
        $this->assertNotSame('Ignored', $mtxt->tsubject);

        //a plugin text is customized as any other one
        $this->assertTrue($texts->setTexts('fake_lent', 'en_US', 'Lent', 'Give it back'));
        $this->assertSame('Give it back', $texts->getTexts('fake_lent', 'en_US')->tbody);
        $this->assertTrue($texts->reset('fake_lent', 'en_US'));
        $this->assertSame([], $this->getStored());

        //texts of a disabled plugin are not listed anymore
        $this->assertNotContains(
            'fake_lent',
            array_column($without->getRefs(\Galette\Core\I18n::DEFAULT_LANG), 'tref')
        );

        //plugin patterns are shown in legend and replaced
        $texts->setCurrent('fake_lent');
        $legend = $texts->getLegend();
        $this->assertSame('Fake plugin', $legend['plugin']['title']);
        $this->assertArrayHasKey('object_name', $legend['plugin']['patterns']);

        $texts
            ->setMember($this->getMemberOne())
            ->setNoContribution();

        //core texts are sent without any value for plugin patterns
        $texts->getTexts('pwd', \Galette\Core\I18n::DEFAULT_LANG);
        $this->assertStringContainsString('[Galette]', $texts->getSubject());
        $this->assertStringContainsString((string)$this->getMemberOne()->login, $texts->getBody());

        $texts->getTexts('fake_lent', \Galette\Core\I18n::DEFAULT_LANG);
        $texts->setReplacements(['object_name' => 'Drill & bits']);
        $this->assertSame('[Galette] Drill & bits lent', $texts->getSubject());
        $this->assertSame(
            "Hello " . $this->getMemberOne()->sname . ",\n\ngive back Drill & bits.",
            $texts->getBody()
        );

        $this->expectLogEntry(\Analog\Analog::WARNING, 'Text "fake_with_a_reference_too_long" of plugin "fake" is ignored');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Text "sub" of plugin "fake" is ignored');
    }
}
