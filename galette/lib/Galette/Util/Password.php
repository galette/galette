<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Util;

use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\Enums\PasswordStrength;
use Galette\Entity\Adherent;
use ZxcvbnPhp\Matchers\BaseMatch;
use ZxcvbnPhp\Matchers\DateMatch;
use ZxcvbnPhp\Matchers\DictionaryMatch;
use ZxcvbnPhp\Matchers\RepeatMatch;
use ZxcvbnPhp\Matchers\SequenceMatch;
use ZxcvbnPhp\Matchers\SpatialMatch;
use ZxcvbnPhp\Matchers\YearMatch;
use ZxcvbnPhp\Zxcvbn;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\preg_replace_callback;
use function Safe\preg_split;

/**
 * Password checks
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Password
{
    /** Shortest length that can be required */
    public const int MIN_LENGTH = 8;
    /** bcrypt silently ignores what follows */
    public const int MAX_BYTES = 72;
    /** Characters a password must have besides personal information */
    private const int MIN_OWN_LENGTH = 4;
    /** Shorter words are found by chance in too many passwords */
    private const int MIN_WORD_LENGTH = 4;
    /** Characters of a piece of personal information that are checked, the route is public */
    private const int MAX_INFO_LENGTH = 255;
    /**
     * Passwords tried each second on a login page that does not slow attempts down.
     * They would be far more on a stolen database.
     */
    private const int GUESSES_PER_SECOND = 10;
    /** Characters zxcvbn takes for a letter; the first one of each letter replaces the others when there are too many */
    private const array SUBSTITUTIONS = [
        'a' => ['4', '@'],
        'b' => ['8'],
        'c' => ['(', '{', '[', '<'],
        'e' => ['3'],
        'g' => ['9', '6'],
        'i' => ['1', '!', '|'],
        'l' => ['1', '7', '|'],
        'o' => ['0'],
        's' => ['5', '$'],
        't' => ['7', '+'],
        'x' => ['%'],
        'z' => ['2'],
    ];
    /** Above, zxcvbn takes too long: it looks for words again for each way to replace characters */
    private const int MAX_SUBSTITUTIONS = 8;
    /** Patterns advice is given on, at most */
    private const int MAX_FEEDBACK = 3;

    /**
     * Errors
     *
     * @var array<int, string>
     */
    protected array $errors = [];
    /**
     * Patterns found in the last checked password, most guessable way to split it
     *
     * @var array<int, BaseMatch>
     */
    protected array $sequence = [];
    /**
     * Errors that are neither about length nor strength
     *
     * @var array<int, string>
     */
    protected array $other_errors = [];
    protected ?int $strength = null;
    /** Guesses needed to find the last checked password */
    private float $guesses = 0;
    /**
     * Personal information to check against
     *
     * @var array<int, string>
     */
    protected array $personal_infos = [];
    /**
     * Words of the last check that came from personal information
     *
     * @var array<int, string>
     */
    private array $personal_words = [];
    /**
     * What the administrator added to the provided blacklist
     *
     * @var ?array<int, string>
     */
    private ?array $local_blacklist = null;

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

        if (strlen($password) > self::MAX_BYTES) {
            $error = sprintf(
                //TRANS: %1$s is the maximum number of characters
                _T('Too long (%1$s characters maximum, accented ones count for several)'),
                (string)self::MAX_BYTES
            );
            $this->errors[] = $error;
            $this->other_errors[] = $error;
        }

        if ($this->isBlacklisted($password)) {
            $this->errors[] = _T('Password is blacklisted!');
            $this->other_errors[] = _T('Password is blacklisted!');
            //no need here to check length/strength; patterns are still
            //looked for so advice can be displayed
            $this->calculateStrength($password);
            $this->strength = 0;
            $this->guesses = 0;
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
        if ($this->strength < $this->getRequiredStrength()->value) {
            $this->errors[] = _T('Password is too easy to guess');
            $this->errors = array_merge($this->errors, $this->getFeedback());
        }

        //check also against personal information. Only an explicit None turns
        //it off: a stored value the enum cannot read must not disable a check
        $strength = PasswordStrength::tryFrom((int)$this->preferences->pref_password_strength);
        if ($strength !== PasswordStrength::None && $this->isPersonal($password)) {
            $this->errors[] = _T('Do not use any of your personal information as password!');
            $this->other_errors[] = _T('Do not use any of your personal information as password!');
        }

        return count($this->errors) === 0;
    }

    /**
     * Is password made of personal information?
     *
     * Several pieces of information put together are no harder to guess than one:
     * name and town with a dash in between, for example.
     *
     * @param string $password Password to check
     */
    private function isPersonal(string $password): bool
    {
        if (in_array(mb_strtolower($password), $this->personal_infos, strict: true)) {
            return true;
        }

        $password = mb_strtolower(self::prepare($password));
        $left = self::removeWords($password, self::splitWords($this->personal_infos));

        return $left !== $password && mb_strlen($left) < self::MIN_OWN_LENGTH;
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
     * Required strength; a stored value that cannot be read requires the default one
     */
    private function getRequiredStrength(): PasswordStrength
    {
        return PasswordStrength::tryFrom((int)$this->preferences->pref_password_strength)
            ?? PasswordStrength::from((int)PreferencesSchema::getCore()['pref_password_strength']['default']);
    }

    /**
     * Calculate password strength: how hard it is to guess, from 0 to 4
     *
     * Common passwords, words, names, dates, keyboard patterns, sequences and repeats
     * are looked for, as well as what is known about the member and the association.
     *
     * @param string $password Password to check
     */
    public function calculateStrength(string $password): int
    {
        if ($password === '') {
            $this->sequence = [];
            $this->guesses = 0;
            return 0;
        }

        $password = self::prepare($password);
        $words = $this->getGuessableWords();

        $zxcvbn = new Zxcvbn();
        $result = $zxcvbn->passwordStrength(
            self::limitSubstitutions($password),
            $words + $this->getBlacklistedWords($password, $words)
        );
        $this->sequence = $result['sequence'];
        $score = (int)$result['score'];
        $this->guesses = (float)$result['guesses'];

        //what is known adds nothing: the score is the one of the rest of the password.
        //A known word, a dash and a year would otherwise be a strong password
        $left = self::removeWords($password, $words);
        if ($left !== mb_strtolower($password)) {
            $rest = $left === '' ? ['score' => 0, 'guesses' => 0] : $zxcvbn->passwordStrength(self::limitSubstitutions($left));
            $score = min($score, (int)$rest['score']);
            $this->guesses = min($this->guesses, (float)$rest['guesses']);
        }

        return $score;
    }

    /**
     * Prepare a password to be analyzed
     *
     * @param string $password Password
     */
    private static function prepare(string $password): string
    {
        //the hash ignores what follows, and long strings are expensive to analyze
        return self::useAsciiDigits(mb_scrub(mb_strcut($password, 0, self::MAX_BYTES)));
    }

    /**
     * Replace digits of other scripts: zxcvbn finds years made of them, but cannot count with them
     *
     * @param string $text Text
     */
    private static function useAsciiDigits(string $text): string
    {
        return preg_replace_callback(
            '/[^\P{Nd}0-9]/u',
            static fn(array $digit): string => (string)\IntlChar::charDigitValue($digit[0]),
            $text
        );
    }

    /**
     * Use the same character for all those that stand for the same letter, if there are too many of them
     *
     * @param string $password Password
     */
    private static function limitSubstitutions(string $password): string
    {
        $count = 1;
        $replacements = [];
        foreach (self::SUBSTITUTIONS as $characters) {
            $found = array_filter($characters, static fn(string $char): bool => str_contains($password, $char));
            $count *= max(1, count($found));
            $replacements += array_fill_keys(array_slice($characters, 1), $characters[0]);
        }

        //the first character of a letter stays as it is, even when it also stands for another one
        $replacements = array_diff_key($replacements, array_flip(array_column(self::SUBSTITUTIONS, 0)));
        return $count > self::MAX_SUBSTITUTIONS ? strtr($password, $replacements) : $password;
    }

    /**
     * Remove words from a password; short ones are kept
     *
     * @param string             $password Password
     * @param array<int, string> $words    Lowercase words
     *
     * @return string Lowercase password, without the words
     */
    private static function removeWords(string $password, array $words): string
    {
        $words = array_filter($words, static fn(string $word): bool => mb_strlen($word) >= self::MIN_WORD_LENGTH);
        //longest first: a name is not left over once its first letters are removed
        usort($words, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        return str_replace($words, '', mb_strtolower($password));
    }

    /**
     * Words an attacker would try first on this instance, the most likely first
     *
     * @return array<int, string>
     */
    private function getGuessableWords(): array
    {
        $this->personal_words = self::splitWords($this->personal_infos);

        $local = self::splitWords([(string)$this->preferences->pref_nom, 'galette']);

        return array_values(array_unique(array_merge($this->personal_words, $local)));
    }

    /**
     * Get what the administrator added to the blacklist, and that may be found in a password
     *
     * The list may be a very long one of common passwords: they are easy to guess,
     * but several of them can make a strong password.
     *
     * @param string             $password Password
     * @param array<int, string> $words    Words that are already known
     *
     * @return array<int, string> Keys follow those of known words: zxcvbn uses them as ranks
     */
    private function getBlacklistedWords(string $password, array $words): array
    {
        if (!$this->preferences->pref_password_blacklist || $this->getLocalBlacklist() === []) {
            return [];
        }

        //zxcvbn also finds words that are reversed, or with substitutions.
        //1, 7 and | stand for several letters, which are then considered as the same
        $letters = ['l' => 'i', 't' => 'i'];
        foreach (self::SUBSTITUTIONS as $letter => $characters) {
            $letters += array_fill_keys($characters, $letters[$letter] ?? $letter);
        }
        $password = strtr(mb_strtolower($password), $letters);
        $password .= "\n" . implode('', array_reverse(mb_str_split($password)));

        $blacklisted = [];
        $rank = count($words);
        foreach (explode("\n", self::useAsciiDigits(implode("\n", $this->getLocalBlacklist()))) as $word) {
            if (
                strlen($word) > 1
                && str_contains($password, strtr($word, $letters))
                && !in_array($word, $words, strict: true)
            ) {
                $blacklisted[$rank] = $word;
            }
            ++$rank;
        }

        return $blacklisted;
    }

    /**
     * Get values along with the words they are made of
     *
     * @param array<int, string> $values Values
     *
     * @return array<int, string>
     */
    private static function splitWords(array $values): array
    {
        $words = [];
        foreach ($values as $value) {
            $value = self::useAsciiDigits(mb_strtolower(trim($value)));
            if (mb_strlen($value) < 2) {
                continue;
            }
            $words[] = $value;
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $value) as $part) {
                if (mb_strlen((string)$part) >= self::MIN_WORD_LENGTH) {
                    $words[] = (string)$part;
                }
            }
        }
        return array_values(array_unique($words));
    }

    /**
     * Get advice on the last checked password
     *
     * Tells what makes it easy to guess; empty for a strong password.
     *
     * @return array<int, string>
     */
    public function getFeedback(): array
    {
        if ($this->strength === null && $this->sequence === []) {
            return [];
        }
        if (($this->strength ?? 0) >= max($this->getRequiredStrength()->value, PasswordStrength::Strong->value)) {
            return [];
        }

        //longest patterns first: they weaken the password the most
        $sequence = $this->sequence;
        usort(
            $sequence,
            static fn(BaseMatch $a, BaseMatch $b): int => mb_strlen($b->token) <=> mb_strlen($a->token)
        );

        $feedback = [];
        foreach ($sequence as $match) {
            foreach ($this->getMatchFeedback($match) as $key => $message) {
                $feedback[$key] = $message;
            }
        }

        $feedback = array_slice(array_values($feedback), 0, self::MAX_FEEDBACK);
        $feedback[] = _T('Add another word or two, uncommon words are better.');

        return $feedback;
    }

    /**
     * Get advice on a pattern found in a password
     *
     * @param BaseMatch $match Pattern
     *
     * @return array<string, string>
     */
    private function getMatchFeedback(BaseMatch $match): array
    {
        if ($match instanceof DictionaryMatch) {
            $feedback = match ($match->dictionaryName) {
                'user_inputs' => match (true) {
                    in_array($match->matchedWord, $this->personal_words, strict: true)
                        => ['personal' => _T('Your personal information is easy to guess.')],
                    in_array($match->matchedWord, $this->getGuessableWords(), strict: true)
                        => ['local' => _T('Names of the association and of Galette are easy to guess.')],
                    default => ['blacklist' => _T('Passwords that are not allowed are easy to guess, even in a longer one.')]
                },
                'passwords' => ['common' => _T('It looks like a commonly used password.')],
                'surnames', 'male_names', 'female_names' => ['name' => _T('Common names are easy to guess.')],
                default => ['word' => _T('Common words are easy to guess.')],
            };
            if ($match->l33t) {
                $feedback['l33t'] = _T('Predictable substitutions, like "@" for "a", do not help much.');
            }
            if ($match->reversed) {
                $feedback['reversed'] = _T('Reversed words are not much harder to guess.');
            }
            return $feedback;
        }

        return match (true) {
            $match instanceof SpatialMatch => ['spatial' => _T('Keyboard patterns are easy to guess.')],
            $match instanceof RepeatMatch => ['repeat' => _T('Repeats, like "aaa" or "abcabc", are easy to guess.')],
            $match instanceof SequenceMatch => ['sequence' => _T('Sequences, like "abc" or "6543", are easy to guess.')],
            $match instanceof DateMatch, $match instanceof YearMatch => ['date' => _T('Dates and years are easy to guess.')],
            default => [],
        };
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
     * Get the time needed to guess the last checked password, trying them on the login page
     */
    public function getGuessTime(): string
    {
        $seconds = $this->guesses / self::GUESSES_PER_SECOND;
        $minute = 60;
        $hour = 60 * $minute;
        $day = 24 * $hour;
        $month = 30 * $day;
        $year = 365 * $day;

        if ($seconds < 1) {
            return _T('guessed in less than a second');
        }
        if ($seconds >= 100 * $year) {
            return _T('guessed in centuries');
        }

        $count = (int)round($seconds / match (true) {
            $seconds < $minute => 1,
            $seconds < $hour => $minute,
            $seconds < $day => $hour,
            $seconds < $month => $day,
            $seconds < $year => $month,
            default => $year
        });

        return sprintf(
            match (true) {
                //TRANS: %1$d is the number of seconds
                $seconds < $minute => _Tn('guessed in %1$d second', 'guessed in %1$d seconds', $count),
                //TRANS: %1$d is the number of minutes
                $seconds < $hour => _Tn('guessed in %1$d minute', 'guessed in %1$d minutes', $count),
                //TRANS: %1$d is the number of hours
                $seconds < $day => _Tn('guessed in %1$d hour', 'guessed in %1$d hours', $count),
                //TRANS: %1$d is the number of days
                $seconds < $month => _Tn('guessed in %1$d day', 'guessed in %1$d days', $count),
                //TRANS: %1$d is the number of months
                $seconds < $year => _Tn('guessed in %1$d month', 'guessed in %1$d months', $count),
                //TRANS: %1$d is the number of years
                default => _Tn('guessed in %1$d year', 'guessed in %1$d years', $count)
            },
            $count
        );
    }

    /**
     * Get what to tell about the last checked password: the main reason why it
     * is refused, and what to do about it
     *
     * @param string $password Password that has been checked
     *
     * @return array<int, string>
     */
    private function getSummary(string $password): array
    {
        if ($this->isBlacklisted($password)) {
            return [
                _T('This password is not allowed, it is one of the first to be tried.'),
                _T('Choose another one.')
            ];
        }

        if ($this->other_errors !== []) {
            return [$this->other_errors[0]];
        }

        $missing = (int)$this->preferences->pref_password_length - mb_strlen($password);
        if ($missing > 0) {
            return [
                sprintf(
                    //TRANS: %1$d is the number of missing characters
                    _Tn('%1$d more character is needed.', '%1$d more characters are needed.', $missing),
                    $missing
                ),
                sprintf(
                    //TRANS: %1$s is the minimum number of characters
                    _T('Passwords have at least %1$s characters.'),
                    (string)$this->preferences->pref_password_length
                )
            ];
        }

        $feedback = $this->getFeedback();
        if ($feedback === []) {
            return [];
        }

        $advice = (string)array_pop($feedback);
        if ($feedback !== []) {
            return [$feedback[0], $advice];
        }

        //no known pattern: the password is only too short to be strong
        return $this->errors === [] ? [$advice] : [_T('It is still too easy to guess.'), $advice];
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
     *     guess_time: string,
     *     summary: array<int, string>,
     *     errors: array<int, string>,
     *     feedback: array<int, string>
     * }
     */
    public function getReport(string $password): array
    {
        $valid = $this->isValid($password);
        $score = $this->getStrenght();

        return [
            'valid'     => $valid,
            'score'     => $score,
            'level'     => (PasswordStrength::tryFrom($score) ?? PasswordStrength::None)->getScoreLabel(),
            'required'  => $this->getRequiredStrength()->value,
            'guess_time' => $this->getGuessTime(),
            'summary'   => $this->getSummary($password),
            'errors'    => $this->getErrors(),
            'feedback'  => $this->getFeedback()
        ];
    }

    /**
     * Build password blacklist: the provided list, and what the administrator added to it
     *
     * @return array<int, string>
     */
    public function getBlacklistedPasswords(): array
    {
        $blacklist = array_merge(self::getProvidedBlacklist(), $this->getLocalBlacklist());
        $blacklist[] = 'galette'; //that one should always be blacklisted... :)

        return $blacklist;
    }

    /**
     * Get the list provided along with Galette
     *
     * @return array<int, string>
     */
    private static function getProvidedBlacklist(): array
    {
        return self::readList(GALETTE_ROOT . 'includes/pass_blacklist');
    }

    /**
     * Get what the administrator added to the provided list
     *
     * @return array<int, string>
     */
    private function getLocalBlacklist(): array
    {
        return $this->local_blacklist ??= $this->readLocalBlacklist();
    }

    /**
     * Read what the administrator added to the provided list
     *
     * @return array<int, string>
     */
    private function readLocalBlacklist(): array
    {
        $file = GALETTE_DATA_PATH . '/blacklist.txt';

        if (!file_exists($file)) {
            if (is_writable(GALETTE_DATA_PATH)) {
                //copy default provided list, so it can be completed
                file_put_contents($file, file_get_contents(GALETTE_ROOT . 'includes/pass_blacklist'));
            }
            return [];
        }

        //the provided list is completed by releases, while the copy is not
        return array_values(array_diff(self::readList($file), self::getProvidedBlacklist()));
    }

    /**
     * Read a list of passwords, one per line
     *
     * @param string $file File path
     *
     * @return array<int, string>
     */
    private static function readList(string $file): array
    {
        return array_values(array_filter(
            array_map(
                static fn(string $line): string => mb_strtolower(trim($line)),
                preg_split('/\R/', file_get_contents($file))
            ),
            static fn(string $line): bool => $line !== ''
        ));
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
                $this->personal_infos[] = mb_strtolower(self::limitInformation($info));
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
        return $this->setMemberInformation(
            name: $adh->name,
            surname: $adh->surname,
            nickname: $adh->nickname,
            login: $adh->login,
            email: $adh->email,
            town: $adh->town,
            birthdate: $adh->rbirthdate
        );
    }

    /**
     * Calculate personal information to blacklist, from what is known about a member
     *
     * @param ?string $name      Name
     * @param ?string $surname   First name
     * @param ?string $nickname  Nickname
     * @param ?string $login     Username
     * @param ?string $email     Email address
     * @param ?string $town      Town
     * @param ?string $birthdate Birth date, raw or localized
     */
    public function setMemberInformation(
        ?string $name = null,
        ?string $surname = null,
        ?string $nickname = null,
        ?string $login = null,
        ?string $email = null,
        ?string $town = null,
        ?string $birthdate = null
    ): self {
        $infos = [$name, $surname, $birthdate, $nickname, $town, $login, $email];

        //handle date formats
        //TRANS: see https://www.php.net/manual/datetime.format.php
        $localized = __('Y-m-d');
        $bdate = \DateTime::createFromFormat('Y-m-d', (string)$birthdate)
            ?: \DateTime::createFromFormat($localized, (string)$birthdate);
        if ($bdate !== false) {
            foreach (['Y-m-d', $localized, 'Ymd', 'dmY', 'Ydm'] as $format) {
                $infos[] = $bdate->format($format);
            }
        }

        //some possible combinations
        $name = self::limitInformation((string)$name);
        foreach ([$surname, $nickname, $login] as $first) {
            $first = self::limitInformation((string)$first);
            if ($first === '') {
                continue;
            }
            $infos[] = mb_substr($first, 0, 1) . $name;
            $infos[] = $name . mb_substr($first, 0, 1);
            $infos[] = $first . $name;
            $infos[] = $name . $first;

            //compound surnames
            $parts = preg_split('/[- _]/', $first);
            if (count($parts) > 1) {
                $letters = '';
                foreach ($parts as $part) {
                    $letters .= mb_substr((string)$part, 0, 1);
                }
                $infos[] = $letters . $name;
                $infos[] = $name . $letters;
            }
        }

        $this->addPersonalInformation($infos);

        return $this;
    }

    /**
     * Limit a piece of personal information to what is checked
     *
     * @param string $info Personal information
     */
    private static function limitInformation(string $info): string
    {
        return mb_substr(mb_scrub($info), 0, self::MAX_INFO_LENGTH);
    }
}
