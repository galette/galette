<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;

use function Safe\bindtextdomain;
use function Safe\filemtime;
use function Safe\preg_match;
use function Safe\realpath;

/**
 * i18n handling
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class I18n
{
    private string $id;
    private string $longid;
    private string $name;
    private string $abbrev;

    public const string DEFAULT_LANG = 'en_US';

    private string $dir = 'lang/';
    private readonly string $path;

    /** @var array<string,array<string,string>> */
    private array $langs = [];
    /**
     * Languages found, per lang directory: listing languages builds one instance
     * for each of them, none of which should read the directory again.
     *
     * @var array<string,array<string,array<string,string>>>
     */
    private static array $found = [];
    /** @var array<int,string> */
    private array $rtl_langs = [
        'ar',
        'az',
        'fa',
        'he',
        'ur'
    ];

    /**
     * Default constructor.
     * Initialize default language and set environment variables
     *
     * @param string|false $lang true if there were a language change
     *
     * @return void
     */
    public function __construct(string|false $lang = false)
    {
        $this->path = GALETTE_ROOT . $this->dir;
        $this->guessLangs();

        if (!$lang) {
            //try to determine user language
            $this->changeLanguage($this->getBrowserLanguage());
        } else {
            $this->load($lang);
        }
    }

    /**
     * Guess language from browser preferences
     *
     * @return string Best matching available language, default one otherwise
     */
    private function getBrowserLanguage(): string
    {
        if (!isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            return self::DEFAULT_LANG;
        }

        $preferred_locales = array_reduce(
            explode(',', (string)$_SERVER['HTTP_ACCEPT_LANGUAGE']),
            function ($res, $el) {
                [$l, $q] = array_merge(explode(';q=', $el), [1]);
                $res[$l] = (float)$q;
                return $res;
            },
            []
        );
        arsort($preferred_locales);

        foreach (array_keys($preferred_locales) as $preferred_locale) {
            $short_locale = explode('_', (string)$preferred_locale)[0];
            foreach (array_keys($this->langs) as $lang) {
                $short_key = explode('_', $lang)[0];
                if ($short_key == $short_locale) {
                    return $lang;
                }
            }
        }

        return self::DEFAULT_LANG;
    }

    /**
     * Load language parameters
     *
     * @param string $id Identifier for requested language
     */
    public function changeLanguage(string $id): void
    {
        Analog::log('Trying to set locale to ' . $id, Analog::DEBUG);
        $this->load($id);
        $this->updateEnv();
    }

    /**
     * Update environment according to locale.
     * Mainly used at app initialization or at login
     */
    public function updateEnv(): void
    {
        setlocale(LC_ALL, $this->getLongID());

        $textdomain = realpath(GALETTE_ROOT . 'lang');
        //main translation domain
        $domain = 'galette';
        bindtextdomain($domain, $textdomain);
        //set default translation domain and encoding
        textdomain($domain);
        bind_textdomain_codeset($domain, 'UTF-8');

        Translation::setLocale($this->getLongID());

        self::checkCompiledTranslations(GALETTE_ROOT . $this->dir, $domain, $this->getLongID());
    }

    /**
     * Warn, in debug mode, when a MO file is missing or older than its PO source.
     * MO files are not versioned, they are built with dev:compile-locales.
     *
     * @param string $lang_dir Lang directory
     * @param string $domain   Translation domain
     * @param string $locale   Locale (long ID)
     */
    public static function checkCompiledTranslations(string $lang_dir, string $domain, string $locale): void
    {
        $mo = self::findUncompiledTranslations($lang_dir, $domain, $locale);
        if ($mo !== null) {
            Analog::log(
                sprintf(
                    '%s is missing or outdated; run bin/console dev:compile-locales',
                    $mo
                ),
                Analog::WARNING
            );
        }
    }

    /**
     * Find, in debug mode, a MO file that is missing or older than its PO source
     *
     * @param string $lang_dir Lang directory
     * @param string $domain   Translation domain
     * @param string $locale   Locale (long ID)
     *
     * @return ?string Path to the MO file, null if it is up to date, or outside debug mode
     */
    public static function findUncompiledTranslations(string $lang_dir, string $domain, string $locale): ?string
    {
        if (!Galette::isDebugEnabled()) {
            return null;
        }

        $po = sprintf('%s/%s_%s.po', rtrim($lang_dir, '/'), $domain, $locale);
        $mo = sprintf('%s/%s/LC_MESSAGES/%s.mo', rtrim($lang_dir, '/'), $locale, $domain);
        if (!file_exists($po)) {
            return null;
        }
        if (!file_exists($mo) || filemtime($mo) < filemtime($po)) {
            return $mo;
        }
        return null;
    }

    /**
     * Warnings to display, in debug mode, when core translations of current language are not compiled
     *
     * @return array<int,string>
     */
    public function getCompiledTranslationsWarnings(): array
    {
        $mo = self::findUncompiledTranslations(GALETTE_ROOT . $this->dir, 'galette', $this->getLongID());
        if ($mo === null) {
            return [];
        }

        return [
            sprintf(
                //TRANS: %1$s is the path to a translation file, %2$s a console command
                _T('Translation file %1$s is missing or outdated; run %2$s.'),
                htmlspecialchars(str_replace(GALETTE_ROOT, '', $mo)),
                'bin/console dev:compile-locales'
            )
        ];
    }

    /**
     * Load a language
     *
     * @param string $id identifier for the language to load
     */
    private function load(string $id): void
    {
        if (!isset($this->langs[$id])) {
            $msg = 'Lang ' . $id . ' does not exist, switching to default.';
            Analog::log($msg, Analog::WARNING);
            $id = self::DEFAULT_LANG;
        }
        $lang = $this->langs[$id];
        $this->id       = $id;
        $this->longid   = $lang['long'];
        $this->name     = $lang['longname'];
        $this->abbrev   = $lang['shortname'];
    }

    /**
     * List languages
     *
     * @return array<int, I18n> list of all active languages
     */
    public function getList(): array
    {
        $result = [];
        foreach (array_keys($this->langs) as $id) {
            $result[] = new I18n((string)$id);
        }

        return $result;
    }

    /**
     * List languages as simple array
     *
     * @return array<string,string>
     */
    public function getArrayList(): array
    {
        $list = $this->getList();
        $al = [];
        foreach ($list as $l) {
            $al[$l->getID()] = $l->getName();
        }
        return $al;
    }

    /**
     * Gets language full name from its ID
     *
     * @param string $id the language identifier
     *
     * @return string name for specified identifier
     */
    public function getNameFromId(string $id): string
    {
        if (isset($this->langs[$id])) {
            return $this->langs[$id]['longname'];
        } else {
            return sprintf(
                _T('Unknown lang (%1$s)'),
                $id
            );
        }
    }

    /**
     * Get current id
     *
     * @return string current language identifier
     */
    public function getID(): string
    {
        return $this->id;
    }

    /**
     * Get current id in web format (with - instead of _)
     *
     * @return string current language identifier in web format
     */
    public function getWebID(): string
    {
        return str_replace('_', '-', $this->id);
    }

    /**
     * Get long identifier
     *
     * @param bool $noutf if true, remove utf part
     *
     * @return string current language long identifier
     */
    public function getLongID(bool $noutf = false): string
    {
        return $noutf ? str_replace('.utf8', '', $this->longid) : $this->longid;
    }

    /**
     * Get current name
     *
     * @return string current language name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get current abbreviation
     *
     * @return string current language abbreviation
     */
    public function getAbbrev(): string
    {
        return $this->abbrev;
    }

    /**
     * Does string seem to be encoded as UTF-8?
     *
     * @param string $str string to analyze
     */
    public static function seemUtf8(string $str): bool
    {
        return mb_check_encoding($str, 'UTF-8');
    }

    /**
     * Guess available languages from translation sources
     * (galette_<locale>.po) that are present in the lang directory.
     *
     * Compiled MO files are not versioned, a language is listed
     * even if its MO file has not been built yet.
     *
     * Will store found langs in class langs variable and return it.
     *
     * @return array<string,array<string,string>>
     */
    public function guessLangs(): array
    {
        return $this->langs = self::$found[$this->path] ??= $this->scanLangs();
    }

    /**
     * Forget languages found: lang directories are read again
     */
    public static function forgetLangs(): void
    {
        self::$found = [];
    }

    /**
     * Name of a language, displayed in another one; its code when unknown
     *
     * @param string $lang    Language code
     * @param string $display Language to display the name in
     */
    private static function getDisplayLanguage(string $lang, string $display): string
    {
        return \Locale::getDisplayLanguage($lang, $display) ?: $lang;
    }

    /**
     * Read languages from the lang directory
     *
     * @return array<string,array<string,string>>
     */
    private function scanLangs(): array
    {
        $dir = new \DirectoryIterator($this->path);
        $langs = [];
        foreach ($dir as $fileinfo) {
            if ($fileinfo->isFile() && preg_match('/^galette_(.+)\.po$/', $fileinfo->getFilename(), $matches)) {
                $lang = $matches[1];
                $real_lang = str_replace('.utf8', '', $lang);
                $parsed_lang = \Locale::parseLocale($lang);

                $shortname = $parsed_lang['language'] ?? '';
                $region = '';
                if (isset($parsed_lang['region'])) {
                    $region = strtolower($parsed_lang['region']);
                }

                $longname = self::getDisplayLanguage($lang, $real_lang);

                $longname_region = \Locale::getDisplayRegion(
                    $lang,
                    $real_lang
                );

                $excluded_regions = [
                    'us',
                    $shortname
                ];
                if (in_array($shortname, ['nb', 'nn'])) {
                    //norvégien nynorsk (Norvège) (nn-NO)
                    //norvégien bokmål (Norvège) (nb-NO)
                    //But not:
                    //norvégien bokmål (Svalbard et Jan Mayen) (nb-SJ)
                    //norvégien nynorsk (Norvège) (nn-NO)
                    $excluded_regions[] = 'no';
                }

                if (!in_array($region, $excluded_regions) && !empty($longname_region)) {
                    $longname .= ', ' . $longname_region;
                }

                $langs[$real_lang] = [
                    'long'      => $lang,
                    'shortname' => $shortname,
                    'longname'  => mb_convert_case(
                        $longname,
                        MB_CASE_TITLE,
                        'UTF-8'
                    )
                ];
            }
        }
        ksort($langs);
        return $langs;
    }

    /**
     * Is current language RTL?
     */
    public function isRTL(): bool
    {
        return in_array(
            $this->getAbbrev(),
            $this->rtl_langs
        );
    }

    /**
     * Get current online documentation base URL
     *
     * @return string current online documentation base URL (language and branch included)
     */
    public function getDocumentationBaseUrl(): string
    {
        $url = 'https://doc.galette.eu/';
        $lang = $this->abbrev . '/';
        $branch = (str_contains(Galette::gitVersion(), '-git') ? 'develop' : 'master') . '/';
        $not_translated = [
            'ota',
            'si'
        ];
        if (in_array($this->abbrev, $not_translated)) {
            $lang = 'en/';
        } elseif ($this->abbrev == 'nb') {
            $lang = 'no/';
        }
        return $url . $lang . $branch;
    }
}
