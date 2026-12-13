<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Laminas\I18n\Translator\Loader\FileLoaderInterface;
use Laminas\I18n\Translator\Loader\Gettext;
use Laminas\I18n\Translator\Loader\PhpArray;
use Laminas\I18n\Translator\TextDomain;
use Throwable;

use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\filesize;
use function Safe\mkdir;
use function Safe\preg_match;
use function Safe\rename;

/**
 * Gettext loader keeping decoded MO files as PHP arrays in cache directory
 *
 * Decoding a MO file in PHP costs a few milliseconds, paid by every request
 * that translates anything. A PHP array is held by OPcache, and loading it
 * costs next to nothing.
 *
 * A cache file is named after the path, the modification time and the size of
 * its MO file: a MO file built again gets another cache file, and nothing has
 * to be invalidated. When the cache cannot be written, the MO file is decoded
 * as before.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class CachedGettextLoader implements FileLoaderInterface
{
    /** Directory holding cache files, in cache directory */
    public const string DIRECTORY = 'translations';

    private string $cache_dir;

    /**
     * Default constructor
     *
     * @param ?string $cache_dir Directory to write cache files to;
     *                           by default, the one in GALETTE_CACHE_DIR
     */
    public function __construct(?string $cache_dir = null)
    {
        $this->cache_dir = rtrim(
            $cache_dir ?? rtrim(GALETTE_CACHE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::DIRECTORY,
            DIRECTORY_SEPARATOR
        );
    }

    /**
     * Load translations of a MO file
     *
     * @param string $locale   Locale
     * @param string $filename MO file
     *
     * @return TextDomain<array-key, mixed>
     */
    public function load($locale, $filename): TextDomain //phpcs:ignore SlevomatCodingStandard.TypeHints.ParameterTypeHint
    {
        $cache = $this->getCacheFile($filename);
        if ($cache === null) {
            return (new Gettext())->load($locale, $filename);
        }

        if (!is_file($cache)) {
            $messages = (new Gettext())->load($locale, $filename);
            try {
                $this->write($cache, $filename, $messages);
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to cache translations of ' . $filename, Analog::WARNING);
            }
            return $messages;
        }

        try {
            return (new PhpArray())->load($locale, $cache);
        } catch (Throwable $e) {
            //removed in between when cache is cleared, or cannot be read
            Logs::exception($e, 'Unable to read cached translations of ' . $filename, Analog::WARNING);
            return (new Gettext())->load($locale, $filename);
        }
    }

    /**
     * Get the cache file of a MO file
     *
     * @param string $filename MO file
     *
     * @return ?string null when the MO file cannot be read; the Gettext loader reports it
     */
    public function getCacheFile(string $filename): ?string
    {
        try {
            $key = $filename . '|' . filemtime($filename) . '|' . filesize($filename);
        } catch (Throwable) {
            // no log: the Gettext loader reports a MO file that cannot be read
            return null;
        }
        return $this->cache_dir . DIRECTORY_SEPARATOR . hash('xxh128', $key) . '.php';
    }

    /**
     * Write a cache file, as the PHP array loader reads it
     *
     * @param string                       $cache    Cache file
     * @param string                       $filename MO file
     * @param TextDomain<array-key, mixed> $messages Translations of the MO file
     */
    private function write(string $cache, string $filename, TextDomain $messages): void
    {
        $data = $messages->getArrayCopy();
        //the Gettext loader keeps the plural rule, not the header it was built from;
        //a header line follows a new line, or the NUL ending the previous string
        if (preg_match('/(?:^|\x00)Plural-Forms:([^\n\x00]+)/mi', file_get_contents($filename), $matches) === 1) {
            $data[''] = ['plural_forms' => trim($matches[1])];
        }

        if (!is_dir($this->cache_dir)) {
            try {
                mkdir($this->cache_dir, 0o755, recursive: true);
            } catch (Throwable $e) {
                //another request may have created it in between
                if (!is_dir($this->cache_dir)) {
                    throw $e;
                }
            }
        }

        //written aside then renamed: no request ever reads a partial file
        $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
        file_put_contents($tmp, '<?php return ' . var_export($data, return: true) . ';');
        rename($tmp, $cache);
    }
}
