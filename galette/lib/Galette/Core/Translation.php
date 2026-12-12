<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use LogicException;

/**
 * Translation services behind the _T() family of functions
 *
 * Strings are translated from thousands of places, templates included, that
 * cannot all be handed a translator: the application registers its services
 * here once booted, and the functions read them from there.
 *
 * Dynamic translations, stored in database, are not available before
 * Galette is installed and up to date.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Translation
{
    public const string NOT_TRANSLATED = ' (not translated)';

    private static ?Translator $translator = null;
    private static ?L10n $l10n = null;

    /**
     * Register translation services
     *
     * @param Translator $translator Translator, for strings shipped with Galette and plugins
     * @param ?L10n      $l10n       Dynamic translations, when the database can be read
     */
    public static function register(Translator $translator, ?L10n $l10n = null): void
    {
        self::$translator = $translator;
        self::$l10n = $l10n;
    }

    /**
     * Stop looking for dynamic translations, as while installing
     */
    public static function withoutDynamicTranslations(): void
    {
        self::$l10n = null;
    }

    /**
     * Forget registered services
     */
    public static function reset(): void
    {
        self::$translator = null;
        self::$l10n = null;
    }

    /**
     * Change the language strings are translated to
     *
     * @param string $locale Locale, as I18n::getLongID() returns it
     */
    public static function setLocale(string $locale): void
    {
        self::$translator?->setLocale($locale);
    }

    /**
     * Dynamic translations
     *
     * @throws LogicException when they are not available
     */
    public static function dynamic(): L10n
    {
        if (!self::$l10n instanceof L10n) {
            throw new LogicException('Dynamic translations are not available.');
        }
        return self::$l10n;
    }

    /**
     * Translate a string
     *
     * @param string $string The string to translate
     * @param string $domain Translation domain
     * @param bool   $nt     Indicate not translated strings
     */
    public static function translate(string $string, string $domain = 'galette', bool $nt = true): string
    {
        if (
            $string === '' || $string === '0' //cannot translate an empty string
            || str_contains($domain, 'route') //routes are no longer translated
        ) {
            return $string;
        }

        if (self::$translator?->translationExists($string, $domain)) {
            return self::$translator->translate($string, $domain);
        }

        $trans = self::getDynamicTranslation($string);
        if ($trans === '') {
            $trans = self::notTranslated($string, $nt);
        }
        return $trans;
    }

    /**
     * Translate a string, singular or plural depending on a count
     *
     * @param string $singular Singular form of the string to translate
     * @param string $plural   Plural form of the string to translate
     * @param int    $count    Number for count
     * @param string $domain   Translation domain
     * @param bool   $nt       Indicate not translated strings
     */
    public static function translatePlural(
        string $singular,
        string $plural,
        int $count,
        string $domain = 'galette',
        bool $nt = true
    ): string {
        $string = $count > 1 ? $plural : $singular;
        if (empty($singular) || empty($plural)) {
            Analog::log(
                'Cannot translate empty strings..',
                Analog::INFO
            );
            return $string;
        }

        if (
            self::$translator?->translationExists($singular, $domain)
            && self::$translator->translationExists($plural, $domain)
        ) {
            return self::$translator->translatePlural(
                singular: $singular,
                plural: $plural,
                number: $count,
                textDomain: $domain
            );
        }

        $trans = self::getDynamicTranslation($string);
        if ($trans === '') {
            $trans = self::notTranslated($string, $nt);
        }
        return $trans;
    }

    /**
     * Translate a string in a context
     *
     * @param string $context Context
     * @param string $string  The string to translate
     * @param string $domain  Translation domain
     * @param bool   $nt      Indicate not translated strings
     */
    public static function translateInContext(
        string $context,
        string $string,
        string $domain = 'galette',
        bool $nt = true
    ): string {
        $cstring = self::contextualize($string, $context);

        if (self::$translator?->translationExists($cstring, $domain)) {
            return self::$translator->translate($cstring, $domain);
        }

        $trans = self::getDynamicTranslation($cstring);
        if ($trans === '') {
            $trans = self::notTranslated($string, $nt);
        }
        return $trans;
    }

    /**
     * Translate a string in a context, singular or plural depending on a count
     *
     * @param string $context  Context
     * @param string $singular Singular form of the string to translate
     * @param string $plural   Plural form of the string to translate
     * @param int    $count    Number for count
     * @param string $domain   Translation domain
     * @param bool   $nt       Indicate not translated strings
     */
    public static function translatePluralInContext(
        string $context,
        string $singular,
        string $plural,
        int $count,
        string $domain = 'galette',
        bool $nt = true
    ): string {
        $csingular = self::contextualize($singular, $context);
        $cplural = self::contextualize($plural, $context);
        //translatePlural() already looks for a dynamic translation
        $ret = self::translatePlural(
            singular: $csingular,
            plural: $cplural,
            count: $count,
            domain: $domain,
            nt: false
        );

        $translated = true;
        if ($ret == $csingular) {
            // No translation
            $ret = $singular;
            $translated = false;
        }

        if ($ret == $cplural) {
            // No translation
            $ret = $plural;
            $translated = false;
        }

        if (!$translated && $nt) {
            $ret = self::notTranslated($ret, nt: true);
        }

        return $ret;
    }

    /**
     * Get contextualized string (simulates pgettext)
     *
     * @param string $string  The string to translate
     * @param string $context The context
     */
    public static function contextualize(string $string, string $context): string
    {
        return "{$context}\004{$string}";
    }

    /**
     * Look for a translation stored in database
     *
     * @param string $string String to translate
     *
     * @return string Translation, or an empty string
     */
    private static function getDynamicTranslation(string $string): string
    {
        if (!self::$l10n instanceof L10n || !self::$translator instanceof Translator) {
            return '';
        }

        return self::$l10n->getDynamicTranslation($string, self::$translator->getLocale());
    }

    /**
     * Untranslated string, flagged as such in debug mode
     *
     * @param string $string String
     * @param bool   $nt     Indicate not translated strings
     */
    private static function notTranslated(string $string, bool $nt): string
    {
        if ($nt && Galette::isDebugEnabled()) {
            $string .= self::NOT_TRANSLATED;
        }
        return $string;
    }
}
