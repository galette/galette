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
use Galette\Core\Db;
use Galette\Core\EmailCheck;
use Galette\Core\ParentInvitations;
use Galette\Core\I18n;
use Galette\Core\Login;
use Galette\Features\Replacements;
use Slim\Routing\RouteParser;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Password;
use Galette\Core\Plugins;
use Galette\Core\Plugins\TextsProviderInterface;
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

    /** @var ArrayObject<string, string> */
    private ArrayObject $all_texts;
    public const string TABLE = "texts";
    public const string PK = 'tid';
    public const string DEFAULT_REF = 'sub';

    /** The default text is used, in its current translation */
    public const string STATE_DEFAULT = 'default';
    /** The text has been customized */
    public const string STATE_CUSTOM = 'custom';
    /** The text has been customized, and the default one has changed since then */
    public const string STATE_OUTDATED = 'outdated';

    /** Core texts that are sent to administrators; others are sent to the member */
    private const array ADMIN_REFS = ['newadh', 'newcont', 'newselfadh', 'newdonation', 'admaccountedited'];

    /** @var array<string, array<string, array{tref: string, tsubject: string, tbody: string, tlang: string, tcomment: string}>> */
    private array $defaults = [];
    private ?string $current = null;
    private ?Plugins $plugins;
    /** @var ?array<string, array{name: string, provider: TextsProviderInterface}> */
    private ?array $providers = null;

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
     * @param Plugins|null     $plugins     Plugins, whose texts are added to core ones
     */
    public function __construct(
        Db $zdb,
        Preferences $preferences,
        Login $login,
        I18n $i18n,
        #[Inject(RouteParser::class)]
        ?RouteParser $routeparser = null,
        #[Inject(Plugins::class)]
        ?Plugins $plugins = null
    ) {
        $this->preferences = $preferences;
        $this->plugins = $plugins;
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
                + $this->getPluginsPatterns()
            );

        if (!defined('GALETTE_INSTALLER') || GALETTE_INSTALLER !== true) {
            $this
                ->setMain()
                ->setDocuments()
                ->setMail();
            //plugins only give values for their own texts, once built
            $this->setReplacements(array_fill_keys(array_keys($this->getPluginsPatterns()), value: null));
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
            'email_code'    => [
                'title'     => _T('Code to confirm the email address'),
                'pattern'   => '/{EMAIL_CODE}/',
                'onlyfor'   => ['emailcheck', 'emailsubscribe']
            ],
            'code_validity' => [
                'title'     => _T('Code validity'),
                'pattern'   => '/{CODE_VALIDITY}/',
                'onlyfor'   => ['emailcheck', 'emailsubscribe']
            ],
            'inviter_name'  => [
                'title'     => _T('Name of the parent who invites'),
                'pattern'   => '/{INVITER_NAME}/',
                'onlyfor'   => ['parentinvite']
            ],
            'child_name'    => [
                'title'     => _T('Name of the child'),
                'pattern'   => '/{CHILD_NAME}/',
                'onlyfor'   => ['parentinvite']
            ],
            'invitation_validity' => [
                'title'     => _T('Invitation validity'),
                'pattern'   => '/{INVITATION_VALIDITY}/',
                'onlyfor'   => ['parentinvite']
            ],
        ];

        //clean based on current ref and onlyfor
        if (!empty($this->current)) {
            foreach ($m_patterns as $key => $m_pattern) {
                if (!in_array($this->current, $m_pattern['onlyfor'], strict: true)) {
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
            'link_membercard'   => null,
            'link_contribpdf'   => null,
            'change_pass_uri'   => null,
            'email_code'        => null,
            'code_validity'     => null,
            'inviter_name'      => null,
            'child_name'        => null,
            'invitation_validity' => null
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
     * Set code to confirm an email address, and its validity
     *
     * @param string $code Code
     */
    public function setEmailCode(string $code): self
    {
        $validity = (new DateTime())->modify('+' . EmailCheck::VALIDITY . ' seconds');
        $this->setReplacements([
            'email_code'    => $code,
            'code_validity' => htmlspecialchars($validity->format(_T("Y-m-d H:i:s")))
        ]);
        return $this;
    }

    /**
     * Set who invites a member to become a parent, and of whom
     *
     * @param string $inviter Name of the parent who invites
     * @param string $child   Name of the child
     */
    public function setParentInvitation(string $inviter, string $child): self
    {
        $validity = new DateTime(ParentInvitations::getExpirationDate());
        $this->setReplacements([
            'inviter_name'        => $inviter,
            'child_name'          => $child,
            'invitation_validity' => htmlspecialchars($validity->format(_T("Y-m-d")))
        ]);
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
     * Get specific text: the customized one if any, the default one otherwise
     *
     * @param string $ref  Reference of text to get
     * @param string $lang Language texts to get
     *
     * @return ArrayObject<string, string> of all text fields for one language.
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
            $default = $this->getDefault($ref, $lang);
            $custom = $this->getCustomized($lang, $ref)[$ref] ?? null;
            $text = $custom ?? $default ?? throw new \RuntimeException(sprintf('Unknown text "%1$s"', $ref));

            $this->all_texts = new ArrayObject(
                [
                    'tref'      => $ref,
                    'tsubject'  => $text['tsubject'],
                    'tbody'     => self::normalize($text['tbody']),
                    'tlang'     => $lang,
                    //text of a plugin that is no longer active: there is no label
                    'tcomment'  => $default['tcomment'] ?? $ref,
                    'state'     => $this->getState($custom, $default)
                ],
                ArrayObject::ARRAY_AS_PROPS
            );
            return $this->all_texts;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot get text `' . $ref . '` for lang `' . $lang . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get customized texts of a language, as stored
     *
     * @param string  $lang Language
     * @param ?string $ref  Reference, null for all texts
     *
     * @return array<string, array{tsubject: string, tbody: string, tdefault_sum: ?string}> Indexed by reference
     */
    private function getCustomized(string $lang, ?string $ref = null): array
    {
        $select = $this->zdb->select(self::TABLE);
        $select->columns(['tref', 'tsubject', 'tbody', 'tdefault_sum'])->where(['tlang' => $lang]);
        if ($ref !== null) {
            $select->where(['tref' => $ref]);
        }

        $texts = [];
        foreach ($this->zdb->execute($select) as $row) {
            $texts[(string)$row->tref] = [
                'tsubject'      => (string)$row->tsubject,
                'tbody'         => (string)$row->tbody,
                'tdefault_sum'  => $row->tdefault_sum
            ];
        }
        return $texts;
    }

    /**
     * Get the default text
     *
     * @param string $ref  Reference
     * @param string $lang Language
     *
     * @return ?array{tref: string, tsubject: string, tbody: string, tlang: string, tcomment: string} null if there is none
     */
    public function getDefault(string $ref, string $lang): ?array
    {
        return $this->loadDefaults($lang)[$ref] ?? null;
    }

    /**
     * Get default texts of a language, translated once: reminders are sent to many members
     *
     * @param string $lang Language
     *
     * @return array<string, array{tref: string, tsubject: string, tbody: string, tlang: string, tcomment: string}> Indexed by reference
     */
    private function loadDefaults(string $lang): array
    {
        return $this->defaults[$lang] ??= array_column($this->getDefaultTexts($lang), column_key: null, index_key: 'tref');
    }

    /**
     * Get state of a text
     *
     * @param ?array{tsubject: string, tbody: string, tdefault_sum: ?string} $custom  Customized text
     * @param ?array{tsubject: string, tbody: string, ...}                   $default Default text
     *
     * @return self::STATE_*
     */
    private function getState(?array $custom, ?array $default): string
    {
        if ($custom === null) {
            return self::STATE_DEFAULT;
        }
        if (
            $default === null
            || $custom['tdefault_sum'] === null
            || $custom['tdefault_sum'] === self::defaultSum($default)
        ) {
            return self::STATE_CUSTOM;
        }
        return self::STATE_OUTDATED;
    }

    /**
     * Normalize line breaks
     *
     * Former variables are still used in existing texts, and in those of plugins.
     *
     * @param string $text Text
     */
    public static function normalize(string $text): string
    {
        return strtr($text, ["\r\n" => "\n", "\r" => "\n", '{BR}' => "\n", '{NEWLINE}' => "\n\n"]);
    }

    /**
     * Hash a subject or a body, to know whether two of them are the same
     *
     * Ways to write line breaks and trailing spaces do not matter, nor does the
     * mark debug mode adds to strings that are not translated.
     *
     * @param string $text Text
     */
    public static function sum(string $text): string
    {
        $text = str_replace(' (not translated)', '', self::normalize($text));
        return hash('xxh128', trim(implode("\n", array_map(rtrim(...), explode("\n", $text)))));
    }

    /**
     * Hash a default text, to know whether it has changed since it has been customized
     *
     * @param array{tsubject: string, tbody: string, ...} $text Text
     */
    private static function defaultSum(array $text): string
    {
        return hash('xxh128', self::sum($text['tsubject']) . self::sum($text['tbody']));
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
     * Set text
     *
     * Only customized texts are stored: one that is the same as the default one
     * follows it, along with its future translations.
     *
     * @param string $ref     Texte ref to locate
     * @param string $lang    Texte language to locate
     * @param string $subject Subject to set
     * @param string $body    Body text to set
     *
     * @return bool false if there is no such text
     */
    public function setTexts(string $ref, string $lang, string $subject, string $body): bool
    {
        try {
            $default = $this->isLangAvailable($lang) ? $this->getDefault($ref, $lang) : null;
            if ($default === null) {
                Analog::log(
                    'Unable to store unknown text "' . $ref . '" (' . $lang . ')',
                    Analog::WARNING
                );
                return false;
            }

            $values = [
                //mails are sent as text: entities would travel as such
                'tsubject'      => Html::strip($subject),
                'tbody'         => self::normalize(Html::strip($body)),
                'tdefault_sum'  => self::defaultSum($default)
            ];

            if (
                self::sum($values['tsubject']) === self::sum($default['tsubject'])
                && self::sum($values['tbody']) === self::sum($default['tbody'])
            ) {
                return $this->reset($ref, $lang);
            }

            $where = ['tref' => $ref, 'tlang' => $lang];
            if (isset($this->getCustomized($lang, $ref)[$ref])) {
                $update = $this->zdb->update(self::TABLE);
                $update->set($values)->where($where);
                $this->zdb->execute($update);
            } else {
                $insert = $this->zdb->insert(self::TABLE);
                $insert->values($where + $values);
                $this->zdb->execute($insert);
            }

            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error has occurred while saving email text.');
            throw $e;
        }
    }

    /**
     * Go back to the default text
     *
     * @param string $ref  Reference
     * @param string $lang Language
     */
    public function reset(string $ref, string $lang): bool
    {
        try {
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where(['tref' => $ref, 'tlang' => $lang]);
            $this->zdb->execute($delete);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error has occurred going back to the default email text.');
            throw $e;
        }
    }

    /**
     * Go back to default texts, for all references and languages
     */
    public function resetAll(): bool
    {
        try {
            $this->zdb->execute($this->zdb->delete(self::TABLE));
            Analog::log('All emails texts are back to default ones.', Analog::INFO);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error has occurred going back to default emails texts.');
            throw $e;
        }
    }

    /**
     * Tie customized texts that are not yet to the current default ones
     *
     * Those stored before Galette 2.0.0 do not tell which default text they come from:
     * changes are reported from the version they have been updated to.
     */
    public function tieToDefaults(): void
    {
        $select = $this->zdb->select(self::TABLE);
        $select->columns(['tref', 'tlang']);
        $select->where->isNull('tdefault_sum');
        //read at once: rows are changed while going through them
        foreach ($this->zdb->execute($select)->toArray() as $row) {
            $default = $this->isLangAvailable($row['tlang']) ? $this->getDefault($row['tref'], $row['tlang']) : null;
            if ($default === null) {
                continue;
            }
            $update = $this->zdb->update(self::TABLE);
            $update
                ->set(['tdefault_sum' => self::defaultSum($default)])
                ->where(['tref' => $row['tref'], 'tlang' => $row['tlang']]);
            $this->zdb->execute($update);
        }
    }

    /**
     * Ref List
     *
     * Customized texts of plugins that have been disabled or removed stay in the
     * database, but are of no use: they are not listed
     *
     * Labels are in the language of the user, whichever texts are requested.
     *
     * @param string $lang Requested language
     *
     * @return list<array{tref: string, tcomment: string, state: self::STATE_*, to_admin: bool, plugin: ?string}> list of references used for texts
     */
    public function getRefs(string $lang = I18n::DEFAULT_LANG): array
    {
        try {
            $customized = $this->getCustomized($lang);
            $labels = $this->loadDefaults($this->i18n->getID());
            $refs = [];
            foreach ($this->loadDefaults($lang) as $ref => $default) {
                $refs[] = [
                    'tref'      => $ref,
                    'tcomment'  => $labels[$ref]['tcomment'] ?? $default['tcomment'],
                    'state'     => $this->getState($customized[$ref] ?? null, $default),
                    'to_admin'  => in_array($ref, self::ADMIN_REFS, strict: true),
                    'plugin'    => $this->getPluginName($ref)
                ];
            }
            return $refs;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot get refs for lang `' . $lang . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get name of the plugin a text comes from
     *
     * @param string $ref Reference
     *
     * @return ?string null for core texts
     */
    private function getPluginName(string $ref): ?string
    {
        foreach ($this->getTextsProviders() as $plugin) {
            if (in_array($ref, array_column($plugin['provider']->getTexts(), 'tref'), strict: true)) {
                return $plugin['name'];
            }
        }
        return null;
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
     * Get default texts for specified language
     *
     * @param string $lang Requested lang. Defaults to en_US
     *
     * @return list<array{tref: string, tsubject: string, tbody: string, tlang: string, tcomment: string}>
     */
    public function getDefaultTexts(string $lang = 'en_US'): array
    {
        $current_lang = $this->i18n->getID();

        $this->i18n->changeLanguage($lang);

        //do the magic!
        $texts = [];
        foreach (\Galette\Defaults\Texts::get() as $text_field) {
            $texts[] = ['tlang' => $lang] + $text_field;
        }

        $refs = array_column($texts, 'tref');
        foreach ($this->getTextsProviders() as $id => $plugin) {
            foreach ($plugin['provider']->getTexts() as $text_field) {
                $ref = $text_field['tref'];
                if (mb_strlen($ref) > 20 || in_array($ref, $refs, strict: true)) {
                    Analog::log(
                        sprintf(
                            'Text "%1$s" of plugin "%2$s" is ignored: its reference is longer than 20 characters, or already used.',
                            $ref,
                            $id
                        ),
                        Analog::WARNING
                    );
                    continue;
                }
                $refs[] = $ref;
                $texts[] = [
                    'tref'      => $ref,
                    'tsubject'  => $text_field['tsubject'],
                    'tbody'     => $text_field['tbody'],
                    'tlang'     => $lang,
                    'tcomment'  => $text_field['tcomment']
                ];
            }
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

        foreach ($this->getTextsProviders() as $plugin) {
            $refs = array_column($plugin['provider']->getTexts(), 'tref');
            if ($this->current !== null && in_array($this->current, $refs, strict: true)) {
                $legend['plugin'] = [
                    'title'     => $plugin['name'],
                    'patterns'  => $plugin['provider']->getTextsPatterns()
                ];
            }
        }

        $patterns = $this->getMailPatterns();
        if ($patterns !== []) {
            $legend['mail'] = [
                'title'     => _T('Mail specific'),
                'patterns'  => $patterns
            ];
        }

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
     * Get active plugins providing texts
     *
     * @return array<string, array{name: string, provider: TextsProviderInterface}> Indexed by module id
     */
    private function getTextsProviders(): array
    {
        if ($this->providers === null) {
            $this->providers = [];
            if ($this->plugins !== null) {
                foreach ($this->plugins->getActiveModules() as $id => $module) {
                    $plugin = $this->plugins->getPlugin($id);
                    if ($plugin instanceof TextsProviderInterface && $plugin->isInstalled()) {
                        $this->providers[$id] = [
                            'name'      => (string)$module['name'],
                            'provider'  => $plugin
                        ];
                    }
                }
            }
        }
        return $this->providers;
    }

    /**
     * Get patterns of active plugins texts
     *
     * @return array<string, array{title: string, pattern: string}>
     */
    private function getPluginsPatterns(): array
    {
        $patterns = [];
        foreach ($this->getTextsProviders() as $plugin) {
            $patterns += $plugin['provider']->getTextsPatterns();
        }
        return $patterns;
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
