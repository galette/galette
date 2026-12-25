<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Util;

use Galette\Enums\PasswordStrength;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

use function Safe\chmod;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\fileperms;
use function Safe\unlink;

/**
 * Password tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Password extends GaletteTestCase
{
    /**
     * Passwords data provider
     *
     * @return array<int, array{0: int, 1: string}>
     */
    public static function passProvider(): array
    {
        return [
            //guessed at once, whatever their length
            [0, 'aaaaaaaa'],
            [0, '12345678'],
            [0, 'qwertyuiop'],
            //what is known of the instance adds nothing to a year
            [0, 'galette2026'],
            [1, 'Galette-2026'],
            [1, 'azertyui'],
            [1, 'Motdepasse1'],
            [1, 'tennis1998'],
            [1, 'p@ssw0rd!'],
            [1, 'zxcvbnm,./'],
            [1, 'ettelag99'],
            //all kinds of characters do not make a strong password
            [2, 'Aa1!aaaa'],
            [2, 'abcdeFGH1!'],
            [2, 'Foobar!55!'],
            [2, 'biscuit sec'],
            [3, 'kawa-lait'],
            //neither uppercase letters, numbers nor special characters are needed
            [4, 'trois petits biscuits'],
            [4, 'Foobar$55_4&F'],
            [4, 'L33RoyJ3Jenkins!'],
        ];
    }

    /**
     * Test password validation
     *
     * @param int    $level Password level
     * @param string $pass  Password
     */
    #[DataProvider('passProvider')]
    public function testValidatePassword(int $level, string $pass): void
    {
        //only strength matters here
        $this->preferences->pref_password_length = 8;
        $this->preferences->pref_password_blacklist = false;

        if ($level < PasswordStrength::VeryStrong->value) {
            $this->preferences->pref_password_strength = $level + 1;
            $password = new \Galette\Util\Password($this->preferences);
            $this->assertFalse($password->isValid($pass));
            $this->assertSame($level, $password->getStrenght());
            $this->assertSame('Password is too easy to guess', $password->getErrors()[0]);
            $this->assertSame(
                'Add another word or two, uncommon words are better.',
                $password->getErrors()[count($password->getErrors()) - 1]
            );
        }

        $this->preferences->pref_password_strength = $level;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertTrue($password->isValid($pass), implode(', ', $password->getErrors()));
        $this->assertSame([], $password->getErrors());
        $this->assertSame($level, $password->getStrenght());
    }

    /**
     * Password strength levels have a label
     */
    public function testPasswordStrengthLabel(): void
    {
        $this->assertSame('None', PasswordStrength::None->getLabel());
        $this->assertSame('Strong', PasswordStrength::Strong->getLabel());
        $this->assertSame('Very strong', PasswordStrength::VeryStrong->getLabel());

        //no password scores "None"
        $this->assertSame('Very weak', PasswordStrength::None->getScoreLabel());
        $this->assertSame('Weak', PasswordStrength::Weak->getScoreLabel());
        $this->assertSame('Very strong', PasswordStrength::VeryStrong->getScoreLabel());
    }

    /**
     * Passwords, and what makes them easy to guess
     *
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    public static function feedbackProvider(): array
    {
        return [
            'common password and year' => [
                'tennis1998',
                ['It looks like a commonly used password.', 'Dates and years are easy to guess.']
            ],
            'date' => ['19800501', ['Dates and years are easy to guess.']],
            'keyboard' => ['zxcvbnm,./', ['Keyboard patterns are easy to guess.']],
            'repeat' => ['aaaaaaaa', ['Repeats, like "aaa" or "abcabc", are easy to guess.']],
            'sequence' => ['abcdeFGH1!', ['Sequences, like "abc" or "6543", are easy to guess.']],
            'substitutions' => [
                'p@ssw0rd!',
                [
                    'It looks like a commonly used password.',
                    'Predictable substitutions, like "@" for "a", do not help much.'
                ]
            ],
            'reversed' => [
                'elppa1234',
                ['It looks like a commonly used password.', 'Reversed words are not much harder to guess.']
            ],
            'name' => ['robert1980', ['Common names are easy to guess.', 'Dates and years are easy to guess.']],
            'word' => ['weaker12', ['Common words are easy to guess.']],
            'galette' => ['galette2026', ['Names of the association and of Galette are easy to guess.']],
            'galette, disguised' => ['G4l3tt3!!', ['Names of the association and of Galette are easy to guess.']],
            'association' => ['Les Amis du Biscuit', ['Names of the association and of Galette are easy to guess.']],
            'personal' => ['dupont2024', ['Your personal information is easy to guess.']],
            'personal, reversed' => ['tnopud75', ['Your personal information is easy to guess.']],
            'personal, part of the email' => ['Durand!2024', ['Your personal information is easy to guess.']],
        ];
    }

    /**
     * Test advice given on a weak password
     *
     * @param string             $pass     Password
     * @param array<int, string> $expected Expected advice
     */
    #[DataProvider('feedbackProvider')]
    public function testGetFeedback(string $pass, array $expected): void
    {
        $this->preferences->pref_nom = 'Les Amis du Biscuit';
        $this->preferences->pref_password_blacklist = false;
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;

        //no advice before a password has been checked
        $this->assertSame([], (new \Galette\Util\Password($this->preferences))->getFeedback());

        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation(['Dupont', 'jean.durand@example.org']);
        $this->assertFalse($password->isValid($pass));

        $feedback = $password->getFeedback();
        foreach ($expected as $advice) {
            $this->assertContains($advice, $feedback);
        }
        $this->assertSame('Add another word or two, uncommon words are better.', array_pop($feedback));
        //advice explains the refusal
        $this->assertSame(
            array_merge(['Password is too easy to guess'], $password->getFeedback()),
            $password->getErrors()
        );

        //advice is not cumulated across checks, and a strong password gets none
        $this->assertTrue($password->isValid('trois petits biscuits'));
        $this->assertSame([], $password->getFeedback());
    }

    /**
     * Advice is given below the "strong" score, even when nothing is required
     */
    public function testGetFeedbackWithoutRequirement(): void
    {
        $this->preferences->pref_password_blacklist = false;
        $this->preferences->pref_password_strength = PasswordStrength::None->value;

        $password = new \Galette\Util\Password($this->preferences);
        $this->assertTrue($password->isValid('tennis1998'));
        $this->assertContains('It looks like a commonly used password.', $password->getFeedback());
        $this->assertSame([], $password->getErrors());

        //the highest level asks for more than a strong password
        $this->preferences->pref_password_strength = PasswordStrength::VeryStrong->value;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertFalse($password->isValid('kawa-lait'));
        $this->assertSame(
            ['Add another word or two, uncommon words are better.'],
            $password->getFeedback()
        );
    }

    /**
     * Test what is reported to the strength indicator
     */
    public function testGetReport(): void
    {
        $this->preferences->pref_password_length = 10;
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $this->preferences->pref_password_blacklist = true;

        //strong, without any uppercase letter, number or special character
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertSame(
            [
                'valid' => true,
                'score' => 4,
                'level' => 'Very strong',
                'required' => 3,
                'guess_time' => 'guessed in centuries',
                'summary' => [],
                'errors' => [],
                'feedback' => [],
            ],
            $password->getReport('trois petits biscuits')
        );

        //strong enough, but too short
        $report = $password->getReport('kawa-lait');
        $this->assertFalse($report['valid']);
        $this->assertSame(3, $report['score']);
        $this->assertSame('Strong', $report['level']);
        $this->assertSame(
            ['1 more character is needed.', 'Passwords have at least 10 characters.'],
            $report['summary']
        );
        $this->assertSame(['Too short (10 characters minimum, 9 found)'], $report['errors']);
        $this->assertSame([], $report['feedback']);

        //long enough, but too easy to guess
        $report = $password->getReport('abcdeFGH1!');
        $this->assertFalse($report['valid']);
        $this->assertSame(2, $report['score']);
        $this->assertSame('Medium', $report['level']);
        $feedback = [
            'Sequences, like "abc" or "6543", are easy to guess.',
            'Add another word or two, uncommon words are better.'
        ];
        $this->assertSame($feedback, $report['feedback']);
        $this->assertSame($feedback, $report['summary']);
        $this->assertSame(array_merge(['Password is too easy to guess'], $feedback), $report['errors']);

        //advice is still reported for a blacklisted password, which scores nothing
        $report = $password->getReport('Password123');
        $this->assertFalse($report['valid']);
        $this->assertSame(0, $report['score']);
        $this->assertSame('Very weak', $report['level']);
        $this->assertSame('guessed in less than a second', $report['guess_time']);
        $this->assertSame(
            ['This password is not allowed, it is one of the first to be tried.', 'Choose another one.'],
            $report['summary']
        );
        $this->assertSame(['Password is blacklisted!'], $report['errors']);
        $this->assertContains('It looks like a commonly used password.', $report['feedback']);

        //a stored level that cannot be read requires the default one
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $stored = new \ReflectionProperty($this->preferences, 'prefs');
        $stored->setValue(
            $this->preferences,
            ['pref_password_strength' => '99', 'pref_password_length' => '0'] + $stored->getValue($this->preferences)
        );
        $password = new \Galette\Util\Password($this->preferences);
        $report = $password->getReport('Motdepasse1');
        $this->assertSame(PasswordStrength::Strong->value, $report['required']);
        $this->assertFalse($report['valid']);
        //nothing about length when there is no minimum
        $this->assertStringNotContainsString('characters', implode(' ', $report['summary']));
    }

    /**
     * Only the main reason is told, along with what to do
     */
    public function testReportSummary(): void
    {
        $this->preferences->pref_password_length = 8;
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $this->preferences->pref_password_blacklist = true;
        $advice = 'Add another word or two, uncommon words are better.';

        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation(['Dupont', 'Lyon']);

        //several patterns, only one is told
        $report = $password->getReport('tennis1998');
        $this->assertGreaterThan(2, count($report['feedback']));
        $this->assertSame([$report['feedback'][0], $advice], $report['summary']);

        //no known pattern
        $this->assertSame(['It is still too easy to guess.', $advice], $password->getReport('velobleu')['summary']);

        //too short goes first
        $this->assertSame(
            ['3 more characters are needed.', 'Passwords have at least 8 characters.'],
            $password->getReport('lilas')['summary']
        );

        //made of personal information
        $this->assertSame(
            ['Do not use any of your personal information as password!'],
            $password->getReport('Dupont-Lyon')['summary']
        );

        //accepted, but could be better
        $this->preferences->pref_password_strength = PasswordStrength::Weak->value;
        $report = (new \Galette\Util\Password($this->preferences))->getReport('velobleu');
        $this->assertTrue($report['valid']);
        $this->assertSame([$advice], $report['summary']);
    }

    /**
     * Guess times, and the number of guesses they come from
     *
     * @return array<string, array{0: float, 1: string}>
     */
    public static function guessTimeProvider(): array
    {
        return [
            'nothing' => [0, 'guessed in less than a second'],
            'second' => [10, 'guessed in 1 second'],
            'seconds' => [300, 'guessed in 30 seconds'],
            'minutes' => [15000, 'guessed in 25 minutes'],
            'hour' => [36000, 'guessed in 1 hour'],
            'days' => [1728000, 'guessed in 2 days'],
            'months' => [1e8, 'guessed in 4 months'],
            'years' => [7.8e9, 'guessed in 25 years'],
            'centuries' => [1e12, 'guessed in centuries'],
        ];
    }

    /**
     * Test time needed to guess a password
     *
     * @param float  $guesses  Guesses needed
     * @param string $expected Expected text
     */
    #[DataProvider('guessTimeProvider')]
    public function testGetGuessTime(float $guesses, string $expected): void
    {
        $password = new \Galette\Util\Password($this->preferences);
        (new \ReflectionProperty($password, 'guesses'))->setValue($password, $guesses);
        $this->assertSame($expected, $password->getGuessTime());
    }

    /**
     * What is known about the member does not make a password longer to guess
     */
    public function testGuessTimeWithPersonalInformation(): void
    {
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertStringContainsString('year', $password->getReport('Durand-en-2026')['guess_time']);

        $password->addPersonalInformation(['Durand']);
        $this->assertStringNotContainsString('year', $password->getReport('Durand-en-2026')['guess_time']);
    }

    /**
     * Short names are found by chance in passwords, they do not make them weaker
     */
    public function testShortPersonalInformation(): void
    {
        $this->preferences->pref_password_length = 8;
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;

        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation(['Li']);
        $this->assertTrue($password->isValid('xkvelimoq'), implode(', ', $password->getErrors()));
        //exact match is still refused
        $password->isValid('li');
        $this->assertSame(
            ['Do not use any of your personal information as password!'],
            $password->getOtherErrors()
        );

        $name = $this->preferences->pref_nom;
        try {
            $this->preferences->pref_nom = 'AS';
            $password = new \Galette\Util\Password($this->preferences);
            $this->assertTrue($password->isValid('xkvasemoq'), implode(', ', $password->getErrors()));
        } finally {
            $this->preferences->pref_nom = $name;
        }
    }

    /**
     * Digits of other scripts are the same as ASCII ones
     */
    public function testOtherDigits(): void
    {
        $password = new \Galette\Util\Password($this->preferences);
        $expected = $password->calculateStrength('1980abcd');
        foreach (['19٨٠abcd', '19８０abcd', '١٩٨٠abcd'] as $pass) {
            $this->assertSame($expected, $password->calculateStrength($pass));
        }

        //years are also found in what is known
        $password->addPersonalInformation(['biscuit١٩٨٠']);
        $this->assertFalse($password->isValid('biscuit1980'));
        $this->assertNotEmpty($password->getOtherErrors());
    }

    /**
     * Anyone can check a password: broken or huge values must neither fail nor last
     */
    public function testUnexpectedValues(): void
    {
        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation(["Dur\xE9and"]);
        $this->assertFalse($password->getReport("Dur\xE9and")['valid']);

        $words = [];
        for ($i = 0; $i < 50000; ++$i) {
            $words[] = 'word' . $i;
        }
        $this->assertSame(
            255,
            mb_strlen($password->addPersonalInformation([implode(' ', $words)])[1])
        );
        $start = microtime(as_float: true);
        $this->assertFalse($password->isValid(str_repeat('word1 biscuit ', 150000)));
        $this->assertLessThan(5, microtime(as_float: true) - $start);
    }

    /**
     * Test passwords longer than what is hashed
     */
    public function testTooLong(): void
    {
        $this->preferences->pref_password_blacklist = false;
        $password = new \Galette\Util\Password($this->preferences);

        $pass = substr(str_repeat('trois petits biscuits et une galette ', 2), 0, 72);
        $this->assertTrue($password->isValid($pass), implode(', ', $password->getErrors()));

        $error = 'Too long (72 characters maximum, accented ones count for several)';
        $this->assertFalse($password->isValid($pass . '!'));
        $this->assertSame([$error], $password->getErrors());
        $this->assertSame([$error], $password->getOtherErrors());

        //bytes are counted, as they are when hashing
        $pass = 'é' . substr($pass, 0, 70);
        $this->assertTrue($password->isValid($pass), implode(', ', $password->getErrors()));
        $this->assertFalse($password->isValid($pass . 'é'));
        $this->assertSame([$error], $password->getErrors());
    }

    /**
     * A long list of common passwords must neither refuse strong passwords nor last
     */
    public function testLongLocalBlacklist(): void
    {
        $file = GALETTE_DATA_PATH . '/blacklist.txt';
        $previous = file_exists($file) ? file_get_contents($file) : null;

        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $this->preferences->pref_password_blacklist = true;
        $password = new \Galette\Util\Password($this->preferences);

        try {
            $words = [];
            for ($i = 0; $i < 100000; ++$i) {
                $words[] = 'word' . $i;
            }
            array_splice(array: $words, offset: 5000, length: 0, replacement: ['trois', 'petits', 'biscuits']);
            file_put_contents($file, implode(PHP_EOL, $words));

            $start = microtime(as_float: true);
            $this->assertTrue($password->isValid('trois petits biscuits'), implode(', ', $password->getErrors()));
            $this->assertFalse($password->isValid('biscuits'));
            $this->assertFalse($password->isValid('biscuits-42'));
            $this->assertLessThan(5, microtime(as_float: true) - $start);
        } finally {
            if ($previous !== null) {
                file_put_contents($file, $previous);
            } else {
                unlink($file);
            }
        }
    }

    /**
     * Many characters that may stand for letters must not make the check last
     */
    public function testManySubstitutions(): void
    {
        $password = new \Galette\Util\Password($this->preferences);
        $characters = '4@8({[<3691!|70$5+%2';

        $limit = new \ReflectionMethod($password, 'limitSubstitutions');
        $this->assertSame('448((((39911175557%2', $limit->invoke(null, '4@8({[<3691!|75$5+%2'));
        //common ones are kept as they are
        $this->assertSame('p@$$w0rd!', $limit->invoke(null, 'p@$$w0rd!'));

        $start = microtime(as_float: true);
        $password->isValid('galette' . substr(str_repeat($characters, 4), 0, 65));
        $password->isValid(str_repeat($characters . 'galette', 2));
        $this->assertLessThan(1, microtime(as_float: true) - $start);

        //personal information is still found among them
        $password->addPersonalInformation(['1986-06-16']);
        $this->assertFalse($password->isValid('1986-06-16!@$'));
        $this->assertNotEmpty($password->getOtherErrors());
    }

    /**
     * Test what the administrator added to the blacklist
     */
    public function testLocalBlacklist(): void
    {
        $file = GALETTE_DATA_PATH . '/blacklist.txt';
        $previous = file_exists($file) ? file_get_contents($file) : null;

        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $this->preferences->pref_password_blacklist = true;
        $password = new \Galette\Util\Password($this->preferences);

        try {
            //a copy made by a previous release, completed by the administrator
            file_put_contents($file, implode(PHP_EOL, ['123456', 'Saucisson', '']));

            $this->assertTrue($password->isBlacklisted('saucisson'));
            //provided list is still used, even for what the copy does not have
            $this->assertTrue($password->isBlacklisted('motdepasse'));
            $this->assertFalse($password->isBlacklisted(''));

            //added words are easy to guess in longer passwords
            $this->assertFalse($password->isValid('saucisson-42'));
            $forbidden = 'Passwords that are not allowed are easy to guess, even in a longer one.';
            $this->assertContains($forbidden, $password->getFeedback());
            foreach (['nossicuas-42', '$auc1ss0n-42'] as $pass) {
                $this->assertFalse($password->isValid($pass), $pass);
                $this->assertContains($forbidden, $password->getFeedback(), $pass);
            }

            $this->preferences->pref_password_blacklist = false;
            $password = new \Galette\Util\Password($this->preferences);
            $this->assertTrue($password->isValid('saucisson-42'), implode(', ', $password->getErrors()));
        } finally {
            if ($previous !== null) {
                file_put_contents($file, $previous);
            } else {
                unlink($file);
            }
        }
    }

    /**
     * Blacklist password provider
     *
     * @return array<int, array{0: string, 1: bool}>
     */
    public static function blacklistProvider(): array
    {
        return [
            ['galette', true],
            ['toto', false],
            ['mypassisgreat', false],
            ['starwars', true],
            ['123456', true],
            ['588795', false],
            ['Password123', true],
            ['motdepasse', true],
            ['galette123', true]
        ];
    }

    /**
     * Test password blacklist
     *
     * @param string $pass     Password to test
     * @param bool   $expected Expected return
     */
    #[DataProvider('blacklistProvider')]
    public function testBlacklist(string $pass, bool $expected): void
    {
        $this->preferences->pref_password_blacklist = true;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertSame($expected, $password->isBlacklisted($pass), $pass);

        $this->preferences->pref_password_blacklist = false;
        $password = new \Galette\Util\Password($this->preferences);
        $this->assertFalse($password->isBlacklisted($pass));
    }

    /**
     * Test provided blacklist is used when it cannot be copied to data directory
     */
    public function testBlacklistWithReadOnlyDataDirectory(): void
    {
        if (posix_geteuid() === 0) {
            $this->markTestSkipped('Directories are always writable for root.');
        }

        $file = GALETTE_DATA_PATH . '/blacklist.txt';
        $previous = file_exists($file) ? file_get_contents($file) : null;
        if ($previous !== null) {
            unlink($file);
        }

        $this->preferences->pref_password_blacklist = true;
        $password = new \Galette\Util\Password($this->preferences);

        $mode = fileperms(GALETTE_DATA_PATH) & 0o777;
        chmod(GALETTE_DATA_PATH, 0o555);
        try {
            $this->assertTrue($password->isBlacklisted('starwars'));
            $this->assertFalse($password->isBlacklisted('mypassisgreat'));
            $this->assertFileDoesNotExist($file);
        } finally {
            chmod(GALETTE_DATA_PATH, $mode);
            if ($previous !== null) {
                file_put_contents($file, $previous);
            }
        }
    }

    /**
     * Test a strength value the enum cannot read
     *
     * Only an explicit "none" turns the personal information check off; a
     * stored value out of range must not disable it.
     */
    public function testPersonalInformationWithUnknownStrength(): void
    {
        $this->preferences->pref_password_strength = 99;

        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation(['mylogin']);

        $this->assertFalse($password->isValid('mylogin'));
        $this->assertContains(
            'Do not use any of your personal information as password!',
            $password->getErrors()
        );
    }

    /**
     * Test with personal information
     */
    public function testPersonalInformation(): void
    {
        $infos = [
            'mylogin8',
            'mynameis',
            'mysurname',
            'mynickname'
        ];

        $this->preferences->pref_password_length = 8;
        $this->preferences->pref_password_blacklist = false;
        $this->preferences->pref_password_strength = PasswordStrength::None->value;
        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation($infos);
        foreach ($infos as $info) {
            $this->assertTrue($password->isValid($info), implode(', ', $password->getErrors()));
            $this->assertSame([], $password->getErrors());
        }

        $this->preferences->pref_password_strength = PasswordStrength::Weak->value;
        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation($infos);
        foreach ($infos as $info) {
            $this->assertFalse($password->isValid($info));
            $this->assertContains(
                'Do not use any of your personal information as password!',
                $password->getErrors()
            );
            $this->assertSame(
                ['Do not use any of your personal information as password!'],
                $password->getOtherErrors()
            );
        }

        $this->assertFalse($password->isValid('MyLoGiN8'));
        //a few more characters, or several information put together, are not another password
        $this->assertFalse($password->isValid('iMyLoGiN8'));
        $this->assertFalse($password->isValid('mynameis-MySurname!'));
        $this->assertSame(
            ['Do not use any of your personal information as password!'],
            $password->getOtherErrors()
        );
        $this->assertTrue($password->isValid('MyLoGiN8-fjord'), implode(', ', $password->getErrors()));
        //found in a longer password, it still makes it easy to guess
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $password = new \Galette\Util\Password($this->preferences);
        $password->addPersonalInformation($infos);
        $this->assertFalse($password->isValid('MyLoGiN8-2024'));
        $this->assertContains('Your personal information is easy to guess.', $password->getFeedback());
        $this->preferences->pref_password_strength = PasswordStrength::Weak->value;

        //create member
        $adh = $this->container->make(\Galette\Entity\Adherent::class);

        $adh_data = [
            'nom_adh'       => 'Pignon',
            'prenom_adh'    => 'Jean-Cloud Juste',
            'ddn_adh'       => '1980-05-01',
            'ville_adh'     => 'Paris',
            'pseudo_adh'    => 'petit-cheval-de-manège',
            'login_adh'     => 'log_In',
            'email_adh'     => 'mail@galette.eu',
            //required for check to work
            'date_crea_adh' => date('Y-m-d'),
            'sexe_adh'      => \Galette\Entity\Adherent::NC
        ];
        $check = $adh->check($adh_data, [], []);
        if (is_array($check)) {
            var_dump($check);
        }
        $this->assertTrue($check);

        $password = new \Galette\Util\Password($this->preferences);
        $password->setAdherent($adh);

        unset($adh_data['date_crea_adh']);
        unset($adh_data['sexe_adh']);
        //add compounds
        $adh_data['c00'] = 'jean-cloud justepignon';
        $adh_data['c000'] = 'pignonjean-cloud juste';
        $adh_data['c01'] = 'jcjpignon';
        $adh_data['c02'] = 'pignonjcj';
        $adh_data['c03'] = 'pignonj';
        $adh_data['c04'] = 'jpignon';

        $adh_data['c10'] = 'log_inpignon';
        $adh_data['c100'] = 'pignonlog_in';
        $adh_data['c11'] = 'pignonli';
        $adh_data['c12'] = 'lipignon';
        $adh_data['c13'] = 'lpignon';
        $adh_data['c14'] = 'pignonl';

        $adh_data['c20'] = 'petit-cheval-de-manègepignon';
        $adh_data['c200'] = 'pignonpetit-cheval-de-manège';
        $adh_data['c21'] = 'pignonpcdm';
        $adh_data['c22'] = 'pcdmpignon';
        $adh_data['c23'] = 'ppignon';
        $adh_data['c24'] = 'pignonp';

        foreach ($adh_data as $key => $data) {
            $this->assertFalse($password->isValid($data), $key);
        }

        $this->assertFalse($password->isValid('19800501'));
        $this->assertFalse($password->isValid('01051980'));

        //at the default level, names of the member cannot be dressed up
        $this->preferences->pref_password_strength = PasswordStrength::Strong->value;
        $password = new \Galette\Util\Password($this->preferences);
        $password->setAdherent($adh);
        foreach (['Pignon2024!', 'nongip_1980', 'Pignon-2024', 'Paris-Pignon-1980'] as $pass) {
            $this->assertFalse($password->isValid($pass), $pass);
            $this->assertContains('Your personal information is easy to guess.', $password->getFeedback(), $pass);
        }
        foreach (['Pignon-Paris', 'jean-cloud75', 'Paris.Pignon!'] as $pass) {
            $this->assertFalse($password->isValid($pass), $pass);
            $this->assertSame(
                ['Do not use any of your personal information as password!'],
                $password->getOtherErrors(),
                $pass
            );
        }
        $this->assertTrue($password->isValid('Pignon aime les biscuits'), implode(', ', $password->getErrors()));
    }
}
