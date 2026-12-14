<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use DateInterval;
use DI\Attribute\Inject;
use Safe\DateTime;
use Exception;
use Galette\Core\Db;
use Galette\Core\I18n;
use Galette\Core\Login;
use Galette\Features\Replacements;
use Slim\Routing\RouteParser;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Password;
use Galette\Core\Preferences;
use Galette\Util\Html;

/**
 * Texts class for galette
 *
 * @author John Perr <johnperr@abul.org>
 * @author Johan Cwiklinski <joahn@x-tnd.be>
 */
class Texts
{
    use Replacements {
        getLegend as protected trait_getLegend;
        setReplacements as protected trait_setReplacements;
    }

    /** @var ArrayObject<string, int|string> */
    private ArrayObject $all_texts;
    public const string TABLE = "texts";
    public const string PK = 'tid';
    public const string DEFAULT_REF = 'sub';

    /** @var array<int, mixed> */
    private array $defaults;
    private ?string $current = null;

    /**
     * Main constructor
     *
     * Build it from the container; the installer, which has none, gives its
     * services and no route parser: links needing one are left out.
     *
     * @param Db               $zdb         Database instance
     * @param Preferences      $preferences Galette's preferences
     * @param Login            $login       Login instance
     * @param I18n             $i18n        I18n instance
     * @param RouteParser|null $routeparser RouteParser instance
     */
    public function __construct(
        Db $zdb,
        Preferences $preferences,
        Login $login,
        I18n $i18n,
        #[Inject(RouteParser::class)]
        ?RouteParser $routeparser = null
    ) {
        $this->preferences = $preferences;
        if ($routeparser !== null) {
            $this->routeparser = $routeparser;
        }
        $this
            ->setDb($zdb)
            ->setLogin($login)
            ->setI18n($i18n);

        $this
            ->setLegacy()
            ->setPatterns(
                $this->getMainPatterns()
                + $this->getMailPatterns()
                + $this->getMemberPatterns()
                + $this->getContributionPatterns()
                + $this->getDocumentsPatterns()
            );

        if (!defined('GALETTE_INSTALLER') || GALETTE_INSTALLER !== true) {
            $this
                ->setMain()
                ->setDocuments()
                ->setMail();
        }
    }

    /**
     * Get patterns for mails
     *
     * @return array<string, array<string, list<string>|string>>
     */
    protected function getMailPatterns(): array
    {
        $m_patterns = [
            'breakline'     => [
                'title'     => _T('Insert a carriage return'),
                'pattern'   => '/{BR}/',
            ],
            'newline'    => [
                'title'     => _T('Insert a new blank line'),
                'pattern'   => '/{NEWLINE}/',
            ],
            'link_validity'     => [
                'title'     => _T('Link validity'),
                'pattern'   => '/{LINK_VALIDITY}/',
                'onlyfor'   => ['sub', 'pwd']
            ],
            'link_membercard'   => [
                'title'     => _T('Direct link for member card download'),
                'pattern'   => '/{LINK_MEMBERCARD}/',
                'onlyfor'   => ['contrib', 'donation']
            ],
            'link_contribpdf'   => [
                'title'     => _T('Direct link for invoice/receipt download'),
                'pattern'   => '/{LINK_CONTRIBPDF}/',
                'onlyfor'   => ['contrib', 'donation']
            ],
            'change_pass_uri'       => [
                'title'     => _T("Galette's change password URI"),
                'pattern'   => '/{CHG_PWD_URI}/',
                'onlyfor'   => ['sub', 'pwd']
            ],
        ];

        //clean based on current ref and onlyfor
        if (!empty($this->current)) {
            foreach ($m_patterns as $key => $m_pattern) {
                if (
                    isset($m_pattern['onlyfor'])
                    && !in_array($this->current, $m_pattern['onlyfor'])
                ) {
                    unset($m_patterns[$key]);
                }
            }
        }

        return $m_patterns;
    }

    /**
     * Set emails replacements
     */
    public function setMail(): self
    {
        $this->setReplacements([
            'link_validity'     => null,
            'breakline'         => "\r\n",
            'newline'           => "\r\n\r\n",
            'link_membercard'   => null,
            'link_contribpdf'   => null,
            'change_pass_uri'   => null
        ]);
        return $this;
    }

    /**
     * Set change password URL
     *
     * @param Password $password Password instance
     */
    public function setChangePasswordURI(Password $password): self
    {
        if (!isset($this->routeparser)) {
            return $this;
        }
        $this->setReplacements([
            'change_pass_uri'   => htmlspecialchars(
                $this->preferences->getURL()
                . $this->routeparser->urlFor(
                    'password-recovery',
                    ['hash' => $password->getToken()]
                )
            )
        ]);
        return $this;
    }

    /**
     * Set validity link
     */
    public function setLinkValidity(): self
    {
        $link_validity = new DateTime();
        $link_validity->add(new DateInterval('PT24H'));
        $this->setReplacements(['link_validity' => htmlspecialchars($link_validity->format(_T("Y-m-d H:i:s")))]);
        return $this;
    }

    /**
     * Set member card PDF link
     *
     * @param string $link Link
     */
    public function setMemberCardLink(string $link): self
    {
        $this->setReplacements(['link_membercard' => htmlspecialchars($link)]);
        return $this;
    }

    /**
     * Set contribution PDF link
     *
     * @param string $link Link
     */
    public function setContribLink(string $link): self
    {
        $this->setReplacements(['link_contribpdf' => htmlspecialchars($link)]);
        return $this;
    }

    /**
     * Get specific text
     *
     * @param string $ref  Reference of text to get
     * @param string $lang Language texts to get
     *
     * @return ArrayObject<string, int|string> of all text fields for one language.
     */
    public function getTexts(string $ref, string $lang): ArrayObject
    {
        //check if language is set and exists
        if ($this->isLangAvailable($lang) !== true) {
            Analog::log(
                'Language ' . $lang
                . ' does not exists. Falling back to default Galette lang.',
                Analog::ERROR
            );
            $lang = $this->i18n->getID();
        }

        try {
            $select = $this->zdb->select(self::TABLE);
            $select->where(
                [
                    'tref' => $ref,
                    'tlang' => $lang
                ]
            );
            $results = $this->zdb->execute($select);
            $result = $results->current();
            if ($result) {
                $this->all_texts = $result;
            } else {
                //hum... no result... That means text do not exist in the
                //database, let's add it
                $added = $this->addMissingText($ref, $lang);
                if ($added !== null) {
                    return $added;
                }
            }

            $this->all_texts->tbody = str_replace(
                [
                    '{BR}',
                    '{NEWLINE}'
                ],
                [
                    "\r\n",
                    "\r\n\r\n"
                ],
                $this->all_texts->tbody
            );
            return $this->all_texts;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot get text `' . $ref . '` for lang `' . $lang . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Is a language available?
     *
     * @param string $lang Language
     */
    private function isLangAvailable(string $lang): bool
    {
        foreach ($this->i18n->getList() as $l) {
            if ($lang === $l->getID()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Add a missing text from defaults
     *
     * @param string $ref  Reference of text to add
     * @param string $lang Language of text to add
     *
     * @return ?ArrayObject<string, int|string> Added text fields, null if it has not been added
     */
    private function addMissingText(string $ref, string $lang): ?ArrayObject
    {
        $default = null;
        $this->defaults = $this->getAllDefaults(); //load defaults
        foreach ($this->defaults as $d) {
            if ($d['tref'] == $ref && $d['tlang'] == $lang) {
                $default = $d;
                break;
            }
        }

        if ($default === null) {
            Analog::log(
                'Unable to find missing requested text "' . $ref
                . ' (' . $lang . ')',
                Analog::WARNING
            );
            return null;
        }

        $values = [
            'tref'      => $default['tref'],
            'tsubject'  => $default['tsubject'],
            'tbody'     => $default['tbody'],
            'tlang'     => $default['tlang'],
            'tcomment'  => $default['tcomment']
        ];

        try {
            $this->insert([$values]);
            return $this->getTexts($ref, $lang);
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Unable to add missing requested text "' . $ref . ' (' . $lang . ')',
                Analog::WARNING
            );
        }
        return null;
    }

    /**
     * Set text
     *
     * @param string $ref     Texte ref to locate
     * @param string $lang    Texte language to locate
     * @param string $subject Subject to set
     * @param string $body    Body text to set
     */
    public function setTexts(string $ref, string $lang, string $subject, string $body): bool
    {
        try {
            $values = [
                //mails are sent as text: entities would travel as such
                'tsubject' => Html::strip($subject),
                'tbody'    => Html::strip($body),
            ];

            $update = $this->zdb->update(self::TABLE);
            $update->set($values)->where(
                [
                    'tref'  => $ref,
                    'tlang' => $lang
                ]
            );
            $this->zdb->execute($update);

            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error has occurred while saving email text.');
            throw $e;
        }
    }

    /**
     * Ref List
     *
     * @param string $lang Requested language
     *
     * @return array<int,mixed> list of references used for texts
     */
    public function getRefs(string $lang = I18n::DEFAULT_LANG): array
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->columns(
                ['tref', 'tcomment']
            )->where(['tlang' => $lang]);

            $refs = [];
            $results = $this->zdb->execute($select);
            foreach ($results as $result) {
                $refs[] = $result;
            }
            return $refs;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot get refs for lang `' . $lang . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Initialize texts at install time
     *
     * @param bool $check_first Only add missing entries, existing ones are kept
     *
     * @return bool false if no need to initialize, true if data has been initialized, Exception if error
     * @throws Throwable
     */
    public function installInit(bool $check_first = true): bool
    {
        try {
            $this->defaults = $this->getAllDefaults(); //load defaults
            //already initialized (update): only add missing entries, keep existing ones
            if ($check_first === true) {
                $this->checkUpdate();
                return true;
            }

            //first, we drop all values
            $delete = $this->zdb->delete(self::TABLE);
            $this->zdb->execute($delete);

            $this->zdb->handleSequence(
                self::TABLE,
                self::PK,
                count($this->defaults)
            );

            $this->insert($this->defaults);

            Analog::log(
                'Default texts were successfully stored into database.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to initialize default texts.', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Checks for missing texts in the database
     */
    private function checkUpdate(): bool
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $dblist = $this->zdb->execute($select);

            $list = [];
            foreach ($dblist as $dbentry) {
                $list[] = $dbentry;
            }

            $missing = [];
            foreach ($this->defaults as $default) {
                $exists = false;
                foreach ($list as $text) {
                    if (
                        $text->tref == $default['tref']
                        && $text->tlang == $default['tlang']
                    ) {
                        $exists = true;
                        continue;
                    }
                }

                if ($exists === false) {
                    //text does not exist in database, insert it.
                    $missing[] = $default;
                }
            }

            if (count($missing) > 0) {
                $this->insert($missing);

                $this->zdb->handleSequence(
                    self::TABLE,
                    self::PK,
                    count($this->defaults)
                );

                Analog::log(
                    'Missing texts were successfully stored into database.',
                    Analog::INFO
                );
                return true;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred checking missing texts.', Analog::WARNING);
            throw $e;
        }
        return false;
    }

    /**
     * Get the subject, with all replacements done
     */
    public function getSubject(): string
    {
        return $this->proceedReplacements($this->all_texts->tsubject);
    }

    /**
     * Get the body, with all replacements done
     */
    public function getBody(): string
    {
        return $this->proceedReplacements($this->all_texts->tbody);
    }

    /**
     * Insert values in database
     *
     * @param array<int, mixed> $values Values to insert
     */
    private function insert(array $values): void
    {
        $insert = $this->zdb->insert(self::TABLE);
        $insert->values(
            [
                'tref'      => ':tref',
                'tsubject'  => ':tsubject',
                'tbody'     => ':tbody',
                'tlang'     => ':tlang',
                'tcomment'  => ':tcomment'
            ]
        );
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

        foreach ($values as $value) {
            $stmt->execute($value);
        }
    }

    /**
     * Get default mail texts for all languages
     *
     * @return array<int,mixed>
     */
    public function getAllDefaults(): array
    {
        $all = [];
        foreach (array_keys($this->i18n->getArrayList()) as $lang) {
            $all = array_merge($all, $this->getDefaultTexts($lang));
        }

        return $all;
    }

    /**
     * Get default texts for specified language
     *
     * @param string $lang Requested lang. Defaults to en_US
     *
     * @return array<int,mixed>
     */
    public function getDefaultTexts(string $lang = 'en_US'): array
    {
        $current_lang = $this->i18n->getID();

        $this->i18n->changeLanguage($lang);

        //do the magic!
        $texts = [];
        foreach (\Galette\Defaults\Texts::get() as $text_field) {
            unset($text_field['tid']);
            $text_field['tlang'] = $lang;
            $texts[] = $text_field;
        }

        //reset to current lang
        $this->i18n->changeLanguage($current_lang);
        return $texts;
    }

    /**
     * Build legend array
     *
     * @return array<string, mixed>
     */
    public function getLegend(): array
    {
        $legend = $this->trait_getLegend();

        //Mails are send as text, logo won't show anything
        unset($legend['main']['patterns']['asso_logo'], $legend['main']['patterns']['asso_print_logo']);

        $contribs = ['contrib', 'newcont', 'donation', 'newdonation'];
        if ($this->current !== null && in_array($this->current, $contribs)) {
            $patterns = $this->getContributionPatterns();
            $legend['contribution'] = [
                'title' => _T('Contribution information'),
                'patterns' => $patterns
            ];
        }

        $patterns = $this->getMailPatterns();
        $legend['mail'] = [
            'title'     => _T('Mail specific'),
            'patterns'  => $patterns
        ];

        return $legend;
    }

    /**
     * Set replacements
     *
     * @param array<string,?mixed> $replaces Replacements to add
     */
    public function setReplacements(array $replaces): void
    {
        //replacements are HTML, plain values escaped; while system texts are text only
        foreach ($replaces as &$replace) {
            if (is_string($replace)) {
                $replace = \Galette\Util\Html::convertToText($replace);
            }
        }
        $this->trait_setReplacements($replaces);
    }

    /**
     * Set current text reference
     *
     * @param string $ref Reference
     */
    public function setCurrent(string $ref): self
    {
        $this->current = $ref;
        return $this;
    }
}
