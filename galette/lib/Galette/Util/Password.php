<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Util;

use Galette\Core\Preferences;
use Galette\Enums\PasswordStrength;
use Galette\Entity\Adherent;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function Safe\preg_split;

/**
 * Password checks
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Password
{
    /**
     * Errors
     *
     * @var array<int, string>
     */
    protected array $errors = [];
    /**
     * Strength errors
     *
     * @var array<int, string>
     */
    protected array $strength_errors = [];
    /**
     * Strength rules, with their state
     *
     * @var array<string, bool>
     */
    protected array $strength_rules = [];
    /**
     * Errors that are neither about length nor strength
     *
     * @var array<int, string>
     */
    protected array $other_errors = [];
    protected ?int $strength = null;
    /**
     * Personal information to check against
     *
     * @var array<int, string>
     */
    protected array $personal_infos = [];

    /**
     * Hash a password with bcrypt
     *
     * Its cost is PHP's default one, unless GALETTE_BCRYPT_COST says otherwise:
     * the test environment lowers it, as PHP 8.4 raised the default to 12 and
     * the suites hash thousands of passwords.
     *
     * @param string $password Password to hash
     */
    public static function hash(string $password): string
    {
        $options = [];
        if (defined('GALETTE_BCRYPT_COST')) {
            $options['cost'] = (int)GALETTE_BCRYPT_COST;
        }
        return password_hash($password, PASSWORD_BCRYPT, $options);
    }

    /**
     * Default constructor
     *
     * @param Preferences $preferences Preferences instance
     */
    public function __construct(protected Preferences $preferences)
    {
    }

    /**
     * Does password suits requirements?
     *
     * @param string $password Password to test
     */
    public function isValid(string $password): bool
    {
        $this->errors = []; //reset
        $this->other_errors = [];

        if ($this->isBlacklisted($password)) {
            $this->errors[] = _T('Password is blacklisted!');
            $this->other_errors[] = _T('Password is blacklisted!');
            //no need here to check length/strength; rules are still
            //computed so they can be displayed
            $this->calculateStrength($password);
            $this->strength = 0;
            return false;
        }

        if (mb_strlen($password) < $this->preferences->pref_password_length) {
            $this->errors[] = sprintf(
                _T('Too short (%1$s characters minimum, %2$s found)'),
                (string)$this->preferences->pref_password_length,
                (string)mb_strlen($password)
            );
        }

        $this->strength = $this->calculateStrength($password);
        if ($this->strength < $this->preferences->pref_password_strength) {
            $this->errors = array_merge($this->errors, $this->strength_errors);
        }

        //check also against personal information. Only an explicit None turns
        //it off: a stored value the enum cannot read must not disable a check
        $strength = PasswordStrength::tryFrom((int)$this->preferences->pref_password_strength);
        if ($strength !== PasswordStrength::None && in_array(mb_strtolower($password), $this->personal_infos)) {
            $this->errors[] = _T('Do not use any of your personal information as password!');
            $this->other_errors[] = _T('Do not use any of your personal information as password!');
        }

        return count($this->errors) === 0;
    }

    /**
     * Is password blacklisted?
     *
     * @param string $password Password to check
     */
    public function isBlacklisted(string $password): bool
    {
        if (!$this->preferences->pref_password_blacklist) {
            return false;
        }

        return in_array(
            mb_strtolower($password),
            $this->getBlacklistedPasswords()
        );
    }

    /**
     * Calculate password strength
     *
     * @param string $password Password to check
     */
    public function calculateStrength(string $password): int
    {
        $this->strength_errors = []; //reset
        $this->strength_rules = [
            'letters' => false,
            'cases' => false,
            'numbers' => false,
            'specials' => false,
        ];

        if (preg_match('/\p{L}/u', $password)) {
            $this->strength_rules['letters'] = true;

            if (!preg_match('/\p{Ll}/u', $password)) {
                $this->strength_errors[] = _T('Does not contains lowercase letters');
            } elseif (preg_match('/\p{Lu}/u', $password)) {
                $this->strength_rules['cases'] = true;
            } else {
                $this->strength_errors[] = _T('Does not contains uppercase letters');
            }
        } else {
            $this->strength_errors[] = _T('Does not contains letters');
        }

        if (preg_match('/\p{N}/u', $password)) {
            $this->strength_rules['numbers'] = true;
        } else {
            $this->strength_errors[] = _T('Does not contains numbers');
        }

        if (preg_match('/[^\p{L}\p{N}]/u', $password)) {
            $this->strength_rules['specials'] = true;
        } else {
            $this->strength_errors[] = _T('Does not contains special characters');
        }

        return count(array_filter($this->strength_rules));
    }

    /**
     * Get current strength
     */
    public function getStrenght(): int
    {
        return $this->strength ?? throw new \LogicException('Password has not been checked');
    }

    /**
     * Get errors
     *
     * @return array<int, string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get strength errors
     *
     * @return array<int, string>
     */
    public function getStrenghtErrors(): array
    {
        return $this->strength_errors;
    }

    /**
     * Get errors that are neither about length nor strength
     * (blacklist, personal information)
     *
     * @return array<int, string>
     */
    public function getOtherErrors(): array
    {
        return $this->other_errors;
    }

    /**
     * Get rules a password is checked against, with their state
     *
     * Must be called after isValid().
     *
     * @param string $password Password to check
     *
     * @return array{length: ?array{label: string, met: bool}, strength: array<int, array{label: string, met: bool}>}
     */
    public function getRules(string $password): array
    {
        $labels = [
            'letters' => _T('Letters'),
            'cases' => _T('Lowercase and uppercase letters'),
            'numbers' => _T('Numbers'),
            'specials' => _T('Special characters'),
        ];

        $strength = [];
        foreach ($this->strength_rules as $rule => $met) {
            $strength[] = [
                'label' => $labels[$rule],
                'met' => $met,
            ];
        }

        $length = null;
        if ($this->preferences->pref_password_length > 0) {
            $length = [
                'label' => sprintf(
                    //TRANS: %1$s is the minimum number of characters
                    _T('At least %1$s characters'),
                    (string)$this->preferences->pref_password_length
                ),
                'met' => mb_strlen($password) >= $this->preferences->pref_password_length,
            ];
        }

        return [
            'length' => $length,
            'strength' => $strength,
        ];
    }

    /**
     * Check a password, and get all that the strength gauge displays
     *
     * @param string $password Password to check
     *
     * @return array{
     *     valid: bool,
     *     score: int,
     *     level: string,
     *     required: int,
     *     rules: array{length: ?array{label: string, met: bool}, strength: array<int, array{label: string, met: bool}>},
     *     errors: array<int, string>,
     *     others: array<int, string>,
     *     warnings: ?array<int, string>
     * }
     */
    public function getReport(string $password): array
    {
        $valid = $this->isValid($password);
        $score = $this->getStrenght();
        $required = PasswordStrength::tryFrom((int)$this->preferences->pref_password_strength)
            ?? PasswordStrength::None;

        return [
            'valid'     => $valid,
            'score'     => $score,
            'level'     => PasswordStrength::from($score)->getLabel(),
            'required'  => $required->value,
            'rules'     => $this->getRules($password),
            'errors'    => $this->getErrors(),
            'others'    => $this->getOtherErrors(),
            'warnings'  => ($valid ? $this->getStrenghtErrors() : null)
        ];
    }

    /**
     * Build password blacklist
     *
     * @return array<int, string>
     */
    public function getBlacklistedPasswords(): array
    {
        $file = GALETTE_DATA_PATH . '/blacklist.txt';

        if (!file_exists($file)) {
            $default = GALETTE_ROOT . 'includes/pass_blacklist';
            if (is_writable(GALETTE_DATA_PATH)) {
                //copy default provided list, so it can be changed
                file_put_contents($file, file_get_contents($default));
            } else {
                $file = $default;
            }
        }

        $blacklist = explode(PHP_EOL, file_get_contents($file));
        $blacklist[] = 'galette'; //that one should always be blacklisted... :)

        return $blacklist;
    }

    /**
     * Add personal information to check against
     *
     * @param array<int, ?string> $infos Personal information
     *
     * @return array<int, string>
     */
    public function addPersonalInformation(array $infos): array
    {
        foreach ($infos as $info) {
            if ($info !== null) {
                $this->personal_infos[] = mb_strtolower($info);
            }
        }
        return $this->personal_infos;
    }

    /**
     * Set member and calculate personal information to blacklist
     *
     * @param Adherent $adh Adherent instance
     */
    public function setAdherent(Adherent $adh): self
    {
        $infos = [
            $adh->name,
            $adh->surname,
            $adh->birthdate ?? '', //locale formatted
            $adh->rbirthdate, //raw
            $adh->nickname,
            $adh->town,
            $adh->login,
            $adh->email
        ];

        //handle date formats
        if ($adh->rbirthdate !== null) {
            $bdate = \DateTime::createFromFormat('Y-m-d', $adh->rbirthdate);
            if ($bdate !== false) {
                $infos[] = $bdate->format('Y-m-d'); //standard format
                //TRANS: see https://www.php.net/manual/datetime.format.php
                $infos[] = $bdate->format(__('Y-m-d')); //localized format
                $infos[] = $bdate->format('Ymd');
                $infos[] = $bdate->format('dmY');
                $infos[] = $bdate->format('Ydm');
            }
        }

        //some possible combinations
        foreach ([$adh->surname, $adh->nickname, $adh->login] as $surname) {
            if ($surname === null) {
                continue;
            }
            $infos[] = mb_substr($surname, 0, 1) . $adh->name;
            $infos[] = $adh->name . mb_substr($surname, 0, 1);
            $infos[] = $surname . $adh->name;
            $infos[] = $adh->name . $surname;

            //compound surnames
            $parts = preg_split('/[- _]/', $surname);
            if (count($parts) > 1) {
                $letters = '';
                foreach ($parts as $part) {
                    $letters .= mb_substr((string)$part, 0, 1);
                }
                $infos[] = $letters . $adh->name;
                $infos[] = $adh->name . $letters;
            }
        }

        $this->addPersonalInformation($infos);

        return $this;
    }
}
