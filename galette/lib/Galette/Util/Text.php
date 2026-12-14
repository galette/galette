<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Util;

use function Safe\preg_replace;

/**
 * Text utilities
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Text
{
    /** Length of the name key column */
    public const int NAME_KEY_LENGTH = 255;

    /**
     * Slugify a string
     *
     * @param string $string String to slugify
     * @param string $prefix Prefix to use
     */
    public static function slugify(string $string, string $prefix = ''): string
    {
        $slug_string = $prefix . $string;
        $slug_string = transliterator_transliterate("Any-Latin; Latin-ASCII; [^a-zA-Z0-9\.\ -_] Remove;", $slug_string);
        $slug_string = str_replace(' ', '-', mb_strtolower((string)$slug_string, 'UTF-8'));
        $slug_string = preg_replace('~[^0-9a-z_\.]+~i', '-', $slug_string);
        $slug_string = trim((string)$slug_string, '-');
        if ($slug_string == '') {
            throw new \RuntimeException(
                'Cannot create a slug from the given string ' . $string
            );
        }
        return $slug_string;
    }

    /**
     * Key two people with the same name share, whatever its accents, case,
     * hyphens, apostrophes or spaces: "Jean-Noël" and "jean noel" give the same one.
     * Names in other scripts are transliterated to latin first.
     *
     * The key is broad on purpose: it only raises a warning, so a false alarm
     * costs a click, while a missed duplicate goes unnoticed. "Jean, Noël" thus
     * gets the same key as "Jean-Noël".
     *
     * @param string $name    Last name
     * @param string $surname First name
     *
     * @return string Empty when both are empty once normalized
     */
    public static function nameKey(string $name, string $surname): string
    {
        $normalize = static function (string $part): string {
            $part = (string)transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $part);
            return preg_replace('/[^a-z]/', '', $part);
        };

        $name = $normalize($name);
        $surname = $normalize($surname);
        if ($name === '' && $surname === '') {
            return '';
        }
        //separator keeps "Martin E" apart from "Marti Ne"
        return mb_substr($name . '|' . $surname, 0, self::NAME_KEY_LENGTH);
    }

    /**
     * Get a random string
     *
     * @see https://stackoverflow.com/questions/4356289/php-random-string-generator/31107425#31107425
     * @param int $length of the random string
     */
    public static function getRandomString(int $length): string
    {
        $keyspace = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $str = '';
        $max = mb_strlen($keyspace, '8bit') - 1;
        for ($i = 0; $i < $length; ++$i) {
            $str .= $keyspace[random_int(0, $max)];
        }
        return $str;
    }

    /**
     * Truncate a string on words
     *
     * @param string $text      Text to truncate
     * @param int    $max_words Maximum number of words to keep
     * @param string $suffix    Suffix to append if truncated
     * @param bool   $keep_html Keep HTML tags or not
     */
    public static function truncateOnWords(
        string $text,
        int $max_words = 10,
        string $suffix = '…',
        bool $keep_html = false
    ): string {
        if ($keep_html === false) {
            // Remove HTML tags if not keeping HTML
            $text = strip_tags($text);
        }
        $words = explode(' ', $text);
        if (count($words) > $max_words) {
            return implode(' ', array_slice($words, 0, $max_words)) . $suffix;
        }
        return $text;
    }
}
