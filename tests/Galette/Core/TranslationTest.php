<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\test\units;

use Galette\Core\L10n;
use Galette\Core\Translation;
use Galette\Core\Translator;
use Galette\Tests\GaletteTestCase;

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
     * Strings follow the language I18n switches to
     */
    public function testFollowsLanguage(): void
    {
        $this->assertSame('Members', _T('Members'));

        $this->i18n->changeLanguage('fr_FR');
        $this->assertSame('Adhérents', _T('Members'));
        $this->assertSame('Vérifications', _Tx('installation step', 'Checks'));
        $this->assertSame('Fonctionnalités activées', _Tn('Feature turned on', 'Features turned on', 2));
        $this->assertSame('Fonctionnalité activée', _Tn('Feature turned on', 'Features turned on', 1));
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
        $this->assertSame('Features turned on', _Tn('Feature turned on', 'Features turned on', 2));
        $this->assertSame('Checks', _Tx('installation step', 'Checks'));
        $this->assertSame('', _T(''));
    }
}
