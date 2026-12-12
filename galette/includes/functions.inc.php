<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Translation;

const NOT_TRANSLATED = Translation::NOT_TRANSLATED;

/**
 * Check URL validity
 *
 * @param string $url The URL to check
 */
function isValidWebUrl(string $url): bool
{
    return preg_match( // @phpstan-ignore theCodingMachineSafe.function
        '#^https?://[a-z0-9\-]+(\.[a-z0-9\-]+)*\.[a-z][a-z0-9\-]*(:\d+)?([/?\#][^\s"<>]*)?$#iD',
        $url
    ) === 1;
}

/**
 * Translate a string, or return original one
 *
 * @param string $string The string to translate
 * @param string $domain Translation domain. Default to galette
 * @param bool   $nt     Indicate not translated strings; defaults to true
 */
function _T(string $string, string $domain = 'galette', bool $nt = true): string
{
    return Translation::translate($string, $domain, $nt);
}

/**
 * Pluralized translation
 *
 * @param string $singular Singular form of the string to translate
 * @param string $plural   Plural form of the string to translate
 * @param int    $count    Number for count
 * @param string $domain   Translation domain. Default to galette
 * @param bool   $nt       Indicate not translated strings; defaults to true
 */
function _Tn(string $singular, string $plural, int $count, string $domain = 'galette', bool $nt = true): string
{
    return Translation::translatePlural(
        singular: $singular,
        plural: $plural,
        count: $count,
        domain: $domain,
        nt: $nt
    );
}

/**
 * Contextualized translation
 *
 * @param string $context Context
 * @param string $string  The string to translate
 * @param string $domain  Translation domain (defaults to galette)
 * @param bool   $nt      Indicate not translated strings; defaults to true
 */
function _Tx(string $context, string $string, string $domain = 'galette', bool $nt = true): string
{
    return Translation::translateInContext(
        context: $context,
        string: $string,
        domain: $domain,
        nt: $nt
    );
}

/**
 * Pluralized and contextualized translation
 *
 * @param string $context  Context
 * @param string $singular Singular form of the string to translate
 * @param string $plural   Plural form of the string to translate
 * @param int    $count    Number for count
 * @param string $domain   Translation domain. Default to galette
 * @param bool   $nt       Indicate not translated strings; defaults to true
 */
function _Tnx(string $context, string $singular, string $plural, int $count, string $domain = 'galette', bool $nt = true): string
{
    return Translation::translatePluralInContext(
        context: $context,
        singular: $singular,
        plural: $plural,
        count: $count,
        domain: $domain,
        nt: $nt
    );
}

/**
 * Get contextualized string (simulates pgettext)
 *
 * @param string $string  The string to translate
 * @param string $context The context
 */
function contextualizedString(string $string, string $context): string
{
    return Translation::contextualize($string, $context);
}

/**
 * Translate a string, without displaying not translated
 *
 * @param string $string The string to translate
 * @param string $domain Translation domain. Default to false (will take default domain)
 */
function __(string $string, string $domain = 'galette'): string
{
    return _T($string, $domain, nt: false);
}
