<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\test\units;

use Galette\Core\L10n;
use Galette\Core\Translation;
use Galette\Core\Translator;
use Galette\Tests\GaletteTestCase;
use Laminas\I18n\Translator\Loader\Gettext;
use Laminas\I18n\Translator\TextDomain;

/**
 * Translation services tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TranslationTest extends GaletteTestCase
{
    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->i18n->changeLanguage('en_US');
        Translation::register(
            $this->container->get(Translator::class),
            $this->container->get(L10n::class)
        );
        parent::tearDown();
    }

    /**
     * French translations as they are compiled: they may change at any time
     *
     * @return TextDomain<string, string|array<int, string>>
     */
    private function getFrenchCatalog(): TextDomain
    {
        return (new Gettext())->load('fr_FR.utf8', GALETTE_ROOT . 'lang/fr_FR.utf8/LC_MESSAGES/galette.mo');
    }

    /**
     * Strings follow the language I18n switches to
     */
    public function testFollowsLanguage(): void
    {
        $this->assertSame('Members', _T('Members'));

        $this->i18n->changeLanguage('fr_FR');
        $catalog = $this->getFrenchCatalog();
        $this->assertNotSame('Members', $catalog['Members']);
        $this->assertSame($catalog['Members'], _T('Members'));
        $this->assertSame($catalog["installation step\x04Checks"], _Tx('installation step', 'Checks'));
        $days = $catalog['%1$s day'];
        $this->assertIsArray($days);
        $this->assertCount(2, $days);
        [$singular, $plural] = $days;
        $this->assertNotSame($singular, $plural);
        $this->assertSame($plural, _Tn('%1$s day', '%1$s days', 2));
        $this->assertSame($singular, _Tn('%1$s day', '%1$s days', 1));
    }

    /**
     * Strings stored in database are translated as long as dynamic translations are available
     */
    public function testDynamicTranslations(): void
    {
        $l10n = $this->container->get(L10n::class);
        $text = 'A dynamic text ' . uniqid();
        $this->assertTrue($l10n->addDynamicTranslation($text));
        $this->assertTrue($l10n->updateDynamicTranslation($text, 'fr_FR.utf8', 'Un texte dynamique'));

        try {
            $this->i18n->changeLanguage('fr_FR');
            $this->assertSame('Un texte dynamique', _T($text));

            Translation::withoutDynamicTranslations();
            $this->assertSame($text, _T($text));
            $this->expectException(\LogicException::class);
            Translation::dynamic();
        } finally {
            $l10n->deleteDynamicTranslation($text);
        }
    }

    /**
     * Without registered services, strings are kept as they are
     */
    public function testWithoutServices(): void
    {
        Translation::reset();

        $this->assertSame('Members', _T('Members'));
        $this->assertSame('%1$s days', _Tn('%1$s day', '%1$s days', 2));
        $this->assertSame('Checks', _Tx('installation step', 'Checks'));
        $this->assertSame('', _T(''));
    }
}
