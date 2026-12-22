<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Preferences;

use Analog\Analog;
use Galette\Core\Csp;
use Galette\Core\Galette;
use Galette\Core\GaletteMail;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\Core\Themes;
use Galette\IO\UploadExtensions;
use Galette\Util\Currency;
use Galette\Util\Password;
use Galette\Util\Html;

use function Safe\preg_match;

/**
 * What each preference has to look like on its own
 *
 * The schema says what a preference is; this says whether a submitted value
 * qualifies, and hands back the normalised one. A rule needing more than the
 * single value belongs in Relations instead.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final class Fields
{
    /** @var array<string> */
    private array $errors = [];

    /**
     * Check a value against what its type requires, and normalise it
     *
     * @param string      $fieldname   Preference name
     * @param mixed       $value       Submitted value
     * @param Preferences $preferences Current preferences, the password strength is judged against them
     * @param Login|null  $login       Logged in user, to tell an already taken login
     */
    public function validate(
        string $fieldname,
        mixed $value,
        Preferences $preferences,
        ?Login $login = null
    ): mixed {
        $this->errors = [];

        $entry = PreferencesSchema::get($fieldname);
        if ($entry === null) {
            //unknown preference, it may come from a plugin: leave it untouched
            return $value;
        }

        //sanitizing comes first, so the checks judge the value that will be
        //stored rather than the one that was typed
        $value = $this->sanitizeMarkup($fieldname, $entry, $value);

        if ($fieldname === 'pref_new_contrib_script') {
            return $this->validateContribScript($value, $preferences);
        }

        return match ($entry['type']) {
            PreferencesSchema::TYPE_EMAIL,
            PreferencesSchema::TYPE_EMAILS => $this->validateEmails($fieldname, $value),
            PreferencesSchema::TYPE_INT => $this->validateNumber($fieldname, $entry, $value),
            PreferencesSchema::TYPE_COLOR => $this->validateColor($fieldname, $value),
            PreferencesSchema::TYPE_LOGIN => $this->validateAdminLogin($entry, $value, $login),
            PreferencesSchema::TYPE_PASSWORD => $this->validateAdminPass($value, $preferences),
            PreferencesSchema::TYPE_DATE_MD => $this->validateBegMembership($value),
            PreferencesSchema::TYPE_YEAR => $this->validateCardYear($value),
            PreferencesSchema::TYPE_URL => $this->validateWebUrl($value),
            PreferencesSchema::TYPE_CSP_SOURCES => $this->validateCspSources($fieldname, $value),
            PreferencesSchema::TYPE_CSP_ORIGINS => $this->validateCspOrigins($fieldname, $value),
            PreferencesSchema::TYPE_EXTENSIONS => $this->validateExtensions($fieldname, $value),
            PreferencesSchema::TYPE_CURRENCY => $this->validateCurrency($value),
            PreferencesSchema::TYPE_THEME => $this->validateTheme($value, $preferences->$fieldname),
            default => $value,
        };
    }

    /**
     * Make a submitted value safe wherever it is rendered
     *
     * A preference an administrator can type reaches a PDF, an e-mail or a
     * page, so no submitted markup is stored as it came. Which policy applies
     * follows the declared type: `TYPE_HTML` is the only one whose value is
     * meant to be rendered as markup, so it is purified and kept; every other
     * value is text and comes back as text, never as entities — Twig escapes
     * it on output, and escaping it here too would show `&amp;` to the reader.
     *
     * A secret is the exception: taking a `<` out of an SMTP password would
     * silently break the authentication it is there for.
     *
     * @param string               $fieldname Preference name
     * @param array<string, mixed> $entry     Schema entry
     * @param mixed                $value     Submitted value
     */
    private function sanitizeMarkup(string $fieldname, array $entry, mixed $value): mixed
    {
        if (
            $entry['type'] === PreferencesSchema::TYPE_PASSWORD
            || PreferencesSchema::isSensitive($fieldname)
            || !is_string($value)
        ) {
            return $value;
        }

        return $entry['type'] === PreferencesSchema::TYPE_HTML
            ? Html::clean($value)
            : Html::strip($value);
    }

    /**
     * What the last call to validate() found wrong
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Check email validity
     *
     * A TYPE_EMAILS field accepts a comma-separated list of valid addresses,
     * such as "mail@domain.com,other@mail.com".
     *
     * @param string $fieldname Field name
     * @param mixed  $value     Value to check
     */
    private function validateEmails(string $fieldname, mixed $value): mixed
    {
        $addresses = [];
        if (trim((string)$value) != '') {
            $addresses = PreferencesSchema::getType($fieldname) === PreferencesSchema::TYPE_EMAILS
                ? explode(',', (string)$value)
                : [$value];
        }

        foreach ($addresses as $address) {
            if (!GaletteMail::isValidEmail($address)) {
                $msg = PreferencesSchema::getErrorMessage(
                    PreferencesSchema::ERR_EMAIL,
                    (string)$address,
                    $fieldname
                );
                Analog::log($msg, Analog::WARNING);
                $this->errors[] = $msg;
            }
        }

        return $value;
    }

    /**
     * Check a number against the bounds declared in the schema
     *
     * Integers without any bound are not validated, only cast on read.
     *
     * @param string               $fieldname Field name
     * @param array<string, mixed> $entry     Schema entry
     * @param mixed                $value     Value to check
     */
    private function validateNumber(string $fieldname, array $entry, mixed $value): mixed
    {
        if (!isset($entry['min']) && !isset($entry['max'])) {
            return $value;
        }

        if (
            !is_numeric($value)
            || (isset($entry['min']) && $value < $entry['min'])
            || (isset($entry['max']) && $value > $entry['max'])
        ) {
            $this->errors[] = PreferencesSchema::getErrorMessage((string)$entry['error'], $fieldname);
        }

        return $value;
    }

    /**
     * Normalize a color
     *
     * An unparsable color is not an error: strip background colors fall back
     * to black, and the text color to white.
     *
     * @param string $fieldname Field name
     * @param mixed  $value     Value to normalize
     */
    private function validateColor(string $fieldname, mixed $value): string
    {
        $matches = [];
        if (!preg_match("/^(#)?([0-9A-F]{6})$/i", (string)$value, $matches)) {
            return $fieldname == 'pref_card_tcol' ? '#FFFFFF' : '#000000';
        }

        return '#' . $matches[2];
    }

    /**
     * Check superadmin login
     *
     * @param array<string, mixed> $entry Schema entry
     * @param mixed                $value Value to check
     * @param Login|null           $login Logged in user
     */
    private function validateAdminLogin(array $entry, mixed $value, ?Login $login): mixed
    {
        if (Galette::isDemo()) {
            Analog::log(
                'Trying to set superadmin login while in DEMO.',
                Analog::WARNING
            );
        } elseif (strlen((string)$value) < (int)$entry['minlength']) {
            $this->errors[] = PreferencesSchema::getErrorMessage((string)$entry['error']);
        } elseif ($login?->loginExists($value)) {
            //check if login is already taken
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_LOGIN_EXISTS);
        }

        return $value;
    }

    /**
     * Check superadmin password strength
     *
     * @param mixed       $value       Value to check
     * @param Preferences $preferences Current preferences
     */
    private function validateAdminPass(mixed $value, Preferences $preferences): mixed
    {
        if (Galette::isDemo()) {
            Analog::log(
                'Trying to set superadmin pass while in DEMO.',
                Analog::WARNING
            );
            return $value;
        }

        $pwcheck = new Password($preferences);
        $pwcheck->addPersonalInformation([$preferences->pref_admin_login]);
        if (!$pwcheck->isValid($value)) {
            $this->errors = array_merge(
                $this->errors,
                $pwcheck->getErrors()
            );
        }

        return $value;
    }

    /**
     * Check beginning of membership, expressed as a day/month pair
     *
     * @param mixed $value Value to check
     */
    private function validateBegMembership(mixed $value): mixed
    {
        $beg_membership = explode("/", (string)$value);
        if (count($beg_membership) != 2) {
            $this->errors[] = PreferencesSchema::getErrorMessage(
                PreferencesSchema::ERR_BEG_MEMBERSHIP_FORMAT
            );
        } else {
            $now = getdate();
            if (!checkdate((int)$beg_membership[1], (int)$beg_membership[0], $now['year'])) {
                $this->errors[] = PreferencesSchema::getErrorMessage(
                    PreferencesSchema::ERR_BEG_MEMBERSHIP_DATE
                );
            }
        }

        return $value;
    }

    /**
     * Check year for members cards
     *
     * @param mixed $value Value to check
     */
    private function validateCardYear(mixed $value): mixed
    {
        if (
            $value !== 'DEADLINE'
            && !preg_match('/^(?:\d{4}|\d{2})(\D?)(?:\d{4}|\d{2})$/', (string)$value)
        ) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_CARD_YEAR);
        }

        return $value;
    }

    /**
     * Refuse a new post contribution script
     *
     * The script is deprecated, webhooks replace it: one already set can still
     * be changed or removed, but none can be set where there was none. Every
     * way of writing a preference goes through here, the advanced
     * configuration included, not only the settings form that hides the field.
     *
     * @param mixed       $value       Value to check
     * @param Preferences $preferences Current preferences, holding the stored script
     */
    private function validateContribScript(mixed $value, Preferences $preferences): mixed
    {
        if ((string)$value !== '' && (string)$preferences->pref_new_contrib_script === '') {
            Analog::log('Refused to set a new post contribution script.', Analog::WARNING);
            $this->errors[] = _T("The post contribution script is deprecated and will be removed in Galette 1.5: use webhooks instead.");
        }

        return $value;
    }

    /**
     * Check website URL
     *
     * @param mixed $value Value to check
     */
    private function validateWebUrl(mixed $value): mixed
    {
        if (!isValidWebUrl($value)) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_WEBSITE);
        }

        return $value;
    }

    /**
     * Check a list of Content Security Policy sources
     *
     * The value ends up in an HTTP header: anything but the expected
     * keywords and origins could add directives to the policy.
     *
     * @param string $fieldname Field name
     * @param mixed  $value     Value to check
     */
    private function validateCspSources(string $fieldname, mixed $value): mixed
    {
        $sources = is_string($value) ? Csp::parseFrameAncestors($value) : null;
        if ($sources === null) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_CSP_SOURCES, $fieldname);
            return $value;
        }

        return implode(' ', $sources);
    }

    /**
     * Check a list of external origins for the Content Security Policy
     *
     * The value ends up in an HTTP header: anything but origins could add
     * directives to the policy.
     *
     * @param string $fieldname Field name
     * @param mixed  $value     Value to check
     */
    private function validateCspOrigins(string $fieldname, mixed $value): mixed
    {
        $sources = is_string($value) ? Csp::parseExternalSources($value) : null;
        if ($sources === null) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_CSP_ORIGINS, $fieldname);
            return $value;
        }

        return implode(' ', $sources);
    }

    /**
     * Check a currency, which may not be set
     *
     * @param mixed $value Value to check
     */
    private function validateCurrency(mixed $value): mixed
    {
        if ((string)$value !== '' && !Currency::exists((string)$value)) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_CURRENCY, (string)$value);
        }

        return $value;
    }

    /**
     * Check a theme, which has to be available
     *
     * The stored one is left as is even if it is not: other settings could no
     * longer be saved once its files are removed. The default one can always be
     * set back: the base theme is used until it is available.
     *
     * @param mixed $value  Value to check
     * @param mixed $stored Current value
     */
    private function validateTheme(mixed $value, mixed $stored): mixed
    {
        $theme = (string)$value;
        if ($theme !== (string)$stored && $theme !== Themes::DEFAULT && !Themes::exists($theme)) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_THEME, $theme);
        }

        return $value;
    }

    /**
     * Check a list of file extensions
     *
     * An extension a web server could run is refused here rather than
     * silently ignored at upload time.
     *
     * @param string $fieldname Field name
     * @param mixed  $value     Value to check
     */
    private function validateExtensions(string $fieldname, mixed $value): mixed
    {
        $extensions = is_string($value) ? UploadExtensions::parse($value) : null;
        if ($extensions === null) {
            $this->errors[] = PreferencesSchema::getErrorMessage(PreferencesSchema::ERR_EXTENSIONS, $fieldname);
            return $value;
        }

        $unsafe = UploadExtensions::getUnsafe($extensions);
        if ($unsafe !== []) {
            $this->errors[] = PreferencesSchema::getErrorMessage(
                PreferencesSchema::ERR_UNSAFE_EXTENSIONS,
                $fieldname,
                implode(', ', $unsafe)
            );
            return $value;
        }

        return implode(' ', $extensions);
    }
}
