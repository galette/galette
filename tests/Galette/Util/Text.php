<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Util;

use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Text tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Text extends GaletteTestCase
{
    /**
     * Texts to "slugify" provider
     *
     * @return array<int, array<string, string>>
     */
    public static function slugifyProvider(): array
    {
        return [
            [
                'string'   => 'My - string èé  Ê À ß',
                'expected' => 'my-string-ee-e-a-ss'
            ], [
                'string'   => 'Έρευνα ικανοποίησης - Αιτήματα',
                'expected' => 'ereuna-ikanopoieses-aitemata'
            ], [
                'string'   => 'a-valid-one',
                'expected' => 'a-valid-one',
            ]
        ];
    }

    /**
     * Test slugify method
     *
     * @param string $string   String to slugify
     * @param string $expected Expected result
     */
    #[DataProvider('slugifyProvider')]
    public function testSlugify(string $string, string $expected): void
    {
        $this->assertSame($expected, \Galette\Util\Text::slugify($string));
    }

    /**
     * Test failing slugify
     */
    public function testFailSlugify(): void
    {
        $this->expectException(\RuntimeException::class);
        \Galette\Util\Text::slugify('----');
    }

    /**
     * Names to key provider
     *
     * @return array<string, array<string, string>>
     */
    public static function nameKeyProvider(): array
    {
        return [
            'accents and hyphen' => ['name' => 'Cwiklinski', 'surname' => 'Jean-Noël', 'expected' => 'cwiklinski|jeannoel'],
            'case and space' => ['name' => 'CWIKLINSKI', 'surname' => 'jean noel', 'expected' => 'cwiklinski|jeannoel'],
            'apostrophe' => ['name' => 'D\'Artagnan', 'surname' => 'Charles', 'expected' => 'dartagnan|charles'],
            'typographic apostrophe' => ['name' => 'O’Brien', 'surname' => 'Seán', 'expected' => 'obrien|sean'],
            'ligatures' => ['name' => 'Straße', 'surname' => 'Ægir', 'expected' => 'strasse|aegir'],
            'greek' => ['name' => 'Παπαδόπουλος', 'surname' => 'Γιώργος', 'expected' => 'papadopoulos|giorgos'],
            'cyrillic' => ['name' => 'Иванов', 'surname' => 'Пётр', 'expected' => 'ivanov|petr'],
            'han' => ['name' => '王', 'surname' => '小明', 'expected' => 'wang|xiaoming'],
            'no first name' => ['name' => 'Company', 'surname' => '', 'expected' => 'company|'],
            'separator matters' => ['name' => 'Marti', 'surname' => 'Ne', 'expected' => 'marti|ne'],
            'empty' => ['name' => '', 'surname' => '', 'expected' => ''],
            'punctuation only' => ['name' => ' -\' ', 'surname' => '.', 'expected' => ''],
        ];
    }

    /**
     * Test nameKey method
     *
     * @param string $name     Last name
     * @param string $surname  First name
     * @param string $expected Expected key
     */
    #[DataProvider('nameKeyProvider')]
    public function testNameKey(string $name, string $surname, string $expected): void
    {
        $this->assertSame($expected, \Galette\Util\Text::nameKey($name, $surname));
    }

    /**
     * Test nameKey fits its column
     */
    public function testNameKeyLength(): void
    {
        $key = \Galette\Util\Text::nameKey(str_repeat('ß', 255), str_repeat('a', 255));
        $this->assertSame(\Galette\Util\Text::NAME_KEY_LENGTH, strlen($key));
    }

    /**
     * Test getRandomString method
     */
    public function testGetRandomString(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-zA-Z]{10}$/', \Galette\Util\Text::getRandomString(10));
        $this->assertMatchesRegularExpression('/^[0-9a-zA-Z]{60}$/', \Galette\Util\Text::getRandomString(60));
    }

    /**
     * Test truncateOnWords method
     */
    public function testTruncateOnWords(): void
    {
        $text = 'This text will be truncated on entire words, using Galette\'s-util methods that manages a bit of text.';
        $truncated = \Galette\Util\Text::truncateOnWords(text: $text);
        $this->assertSame('This text will be truncated on entire words, using Galette\'s-util…', $truncated);

        // Test with a shorter length
        $truncated = \Galette\Util\Text::truncateOnWords(text: $text, max_words: 5);
        $this->assertSame('This text will be truncated…', $truncated);

        //Test with HTML string
        $text = '<p>This text will be truncated on <strong>entire</strong> words, using <em>Galette\'s-util</em> methods that manages a bit of text.</p>';
        $truncated = \Galette\Util\Text::truncateOnWords(text: $text);
        $this->assertSame('This text will be truncated on entire words, using Galette\'s-util…', $truncated);
        $truncated = \Galette\Util\Text::truncateOnWords(text: $text, keep_html: true); //will produce invalid HTML
        $this->assertSame('<p>This text will be truncated on <strong>entire</strong> words, using <em>Galette\'s-util</em>…', $truncated);


        $truncated = \Galette\Util\Text::truncateOnWords(text: $text, max_words: 5);
        $this->assertSame('This text will be truncated…', $truncated);
        $truncated = \Galette\Util\Text::truncateOnWords(text: $text, max_words: 5, keep_html: true); //will produce invalid HTML
        $this->assertSame('<p>This text will be truncated…', $truncated);
    }
}
