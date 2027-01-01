<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Features;

use Galette\Core\Db;
use Galette\Core\I18n;
use Galette\Core\Login;
use Galette\Core\Logo;
use Galette\Core\PictureSize;
use Galette\Core\Preferences;
use Galette\Core\PrintLogo;
use Galette\DynamicFields\Choice;
use Galette\DynamicFields\Separator;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Interfaces\DynamicsInterface;
use Galette\Entity\Document;
use Galette\Entity\Texts;
use Galette\IO\Pdf;
use Galette\Repository\Documents;
use Galette\Repository\DynamicFieldsSet;
use Galette\DynamicFields\DynamicField;
use Galette\Util\Currency;
use Analog\Analog;
use NumberFormatter;
use PHPMailer\PHPMailer\PHPMailer;
use LogicException;
use RuntimeException;
use Slim\Routing\RouteParser;
use DI\Attribute\Inject;

use function Safe\preg_match;
use function Safe\preg_replace;
use function Safe\preg_replace_callback;

/**
 * Replacements feature
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

trait Replacements
{
    /** @var array<string> */
    private array $patterns = [];
    /** @var array<string,?string> */
    private array $replaces = [];
    /** @var array<string,array<string,array{title: string, pattern: string}>> */
    private array $dynamic_patterns = [];
    private ?PHPMailer $mail = null;

    #[Inject]
    protected Db $zdb;

    #[Inject]
    protected Login $login;

    #[Inject]
    protected Preferences $preferences;

    //Cannot be injected: Preferences hosts this trait, GaletteMail holds a
    //Preferences, and MailingsController keeps a Mailing in session. Injecting
    //the route parser would drag the whole Slim application into that session
    //write and fail with "Serialization of
    //'Psr\Http\Server\RequestHandlerInterface@anonymous' is not allowed".
    //Hosts set it themselves through setRouteparser().
    protected RouteParser $routeparser;

    #[Inject]
    protected I18n $i18n;

    private bool $legacy = false;

    /**
     * Get dynamic patterns
     *
     * @param string $form_name Dynamic form name
     *
     * @return array<string,array{title: string, pattern: string}>
     */
    public function getDynamicPatterns(string $form_name): array
    {
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $dynamic_fields = $fields->getList($form_name);

        $dynamic_patterns = [];
        foreach ($dynamic_fields as $dynamic_field) {
            //no pattern for separators
            if ($dynamic_field instanceof Separator) {
                continue;
            }
            $key = strtoupper('DYNFIELD_' . $dynamic_field->getId() . '_' . $form_name);
            $capabilities = [
                'LABEL',
                ''
            ];
            if (!($this instanceof Texts) && ($this->legacy === true || $dynamic_field instanceof Choice)) {
                $capabilities[] = 'INPUT';
            }
            foreach ($capabilities as $capability) {
                $skey = sprintf('%s_%s', $capability, $key);
                switch ($capability) {
                    case 'LABEL':
                        $title = _T('Label for dynamic field "%s"');
                        break;
                    case 'INPUT':
                        $title = _T('Form entry for dynamic field "%s"');
                        break;
                    case '':
                    case 'VALUE':
                    default:
                        $skey = $key;
                        $title = _T('Value for dynamic field "%s"');
                        break;
                }
                $dynamic_patterns[strtolower($skey)] = [
                    'title' => sprintf(
                        $title,
                        $dynamic_field->getName()
                    ),
                    'pattern'   => sprintf('/{%s}/', $skey)
                ];
            }
        }

        $this->dynamic_patterns[$form_name] = $dynamic_patterns;
        return $this->dynamic_patterns[$form_name];
    }

    /**
     * Set patterns
     *
     * Besides its pattern, a definition may restrict where it applies
     * with a list (see Texts).
     *
     * @param array<string,array<string,list<string>|string>> $patterns Patterns to add
     */
    protected function setPatterns(array $patterns): self
    {
        $toset = [];
        foreach ($patterns as $key => $info) {
            $pattern = $info['pattern'] ?? null;
            if (!is_string($pattern)) {
                throw new \LogicException('No pattern defined for ' . $key);
            }
            $toset[$key] = $pattern;
        }

        $this->patterns = array_merge(
            $this->patterns,
            $toset
        );

        return $this;
    }

    /**
     * Set replacements
     *
     * @param array<string,?mixed> $replaces Replacements to add
     */
    public function setReplacements(array $replaces): void
    {
        $this->replaces = array_merge(
            $this->replaces,
            $replaces
        );
    }

    /**
     * Get main patterns
     *
     * @return array<string,array<string,string>>
     */
    protected function getMainPatterns(): array
    {
        $dynamic_patterns = $this->getDynamicPatterns('prefs');

        return [
            'asso_name'             => [
                'title' => _T('Your organisation name'),
                'pattern'   => '/{ASSO_NAME}/'
            ],
            'asso_slogan'           => [
                'title'     => _T('Your organisation slogan'),
                'pattern'   => '/{ASSO_SLOGAN}/'
            ],
            'asso_address'          => [
                'title'     => _T('Your organisation address'),
                'pattern'   => '/{ASSO_ADDRESS}/',
            ],
            'asso_address_multi'    => [
                'title'     => sprintf('%s (%s)', _T('Your organisation address'), _T('with break lines')),
                'pattern'   => '/{ASSO_ADDRESS_MULTI}/',
            ],
            'asso_phone_number' => [
                'title'     => _T('Your organisation phone number'),
                'pattern'   => '/{ASSO_PHONE}/'
            ],
            'asso_email' => [
                'title'     => _T('Your organisation email address'),
                'pattern'   => '/{ASSO_EMAIL}/'
            ],
            'asso_website'          => [
                'title'     => _T('Your organisation website'),
                'pattern'   => '/{ASSO_WEBSITE}/',
            ],
            'asso_logo'             => [
                'title'     => _T('Your organisation logo'),
                'pattern'          => '/{ASSO_LOGO}/',
            ],
            'asso_print_logo'             => [
                'title'     => _T('Your organisation logo (print specific)'),
                'pattern'          => '/{ASSO_PRINT_LOGO}/',
            ],
            'date_now'              => [
                //TRANS: see https://www.php.net/manual/datetime.format.php
                'title'     => _T('Current date (Y-m-d)'),
                'pattern'   => '/{DATE_NOW}/'
            ],
            'login_uri'             => [
                'title'     => _T("Galette's login URI"),
                'pattern'   => '/{LOGIN_URI}/'
            ],
            'asso_footer' => [
                'title'     => trim(trim(_T("Footer text:"), ':')),
                'pattern'   => '/{ASSO_FOOTER}/'
            ]
        ] + $dynamic_patterns;
    }

    /**
     * Get patterns for a member
     *
     * @return array<string,array<string,string>>
     */
    protected function getMemberPatterns(): array
    {
        $dynamic_patterns = $this->getDynamicPatterns('adh');
        $m_patterns = [
            'adh_title'         => [
                'title'     => _T('Title'),
                'pattern'   => '/{TITLE_ADH}/',
            ],
            'adh_id'            =>  [
                'title'     => _T("Member's ID"),
                'pattern'   => '/{ID_ADH}/',
            ],
            'adh_num'            =>  [
                'title'     => _T("Member number"),
                'pattern'   => '/{NUM_ADH}/',
            ],
            'adh_name'          =>  [
                'title'     => _T("Name"),
                'pattern'    => '/{NAME_ADH}/',
            ],
            'adh_last_name'     =>  [
                'title'     => _T('Last name'),
                'pattern'   => '/{LAST_NAME_ADH}/',
            ],
            'adh_first_name'    =>  [
                'title'     => _T('First name'),
                'pattern'   => '/{FIRST_NAME_ADH}/',
            ],
            'adh_nickname'      =>  [
                'title'     => _T('Nickname'),
                'pattern'   => '/{NICKNAME_ADH}/',
            ],
            'adh_gender'        =>  [
                'title'     => _T('Gender'),
                'pattern'   => '/{GENDER_ADH}/',
            ],
            'adh_birth_date'    =>  [
                'title'     => _T('Birth date'),
                'pattern'   => '/{ADH_BIRTH_DATE}/',
            ],
            'adh_birth_place'   =>  [
                'title'     => _T('Birth place'),
                'pattern'   => '/{ADH_BIRTH_PLACE}/',
            ],
            'adh_creation_date' =>  [
                'title'     => _T('Creation date'),
                'pattern'   => '/{ADH_CREATION_DATE}/',
            ],
            'adh_profession'    =>  [
                'title'     => _T('Profession'),
                'pattern'   => '/{PROFESSION_ADH}/',
            ],
            'adh_company'       => [
                'title'     => _T("Company name"),
                'pattern'   => '/{COMPANY_ADH}/',
            ],
            'adh_address'       =>  [
                'title'     => _T("Address"),
                'pattern'   => '/{ADDRESS_ADH}/',
            ],
            'adh_address_multi'    => [
                'title'     => sprintf('%s (%s)', _T('Address'), _T('with break lines')),
                'pattern'   => '/{ADDRESS_ADH_MULTI}/',
            ],
            'adh_zip'           =>  [
                'title'     => _T("Zipcode"),
                'pattern'   => '/{ZIP_ADH}/',
            ],
            'adh_town'          =>  [
                'title'     => _T("Town"),
                'pattern'   => '/{TOWN_ADH}/',
            ],
            'adh_country'       =>  [
                'title'     => _T('Country'),
                'pattern'   => '/{COUNTRY_ADH}/',
            ],
            'adh_phone'         =>  [
                'title'     => _T('Phone'),
                'pattern'   => '/{PHONE_ADH}/',
            ],
            'adh_mobile'        =>  [
                'title'     => _T('GSM'),
                'pattern'   => '/{MOBILE_ADH}/',
            ],
            'adh_email'         =>  [
                'title'     => _T('Email'),
                'pattern'   => '/{EMAIL_ADH}/',
            ],
            'adh_login'         =>  [
                'title'     => _T('Username'),
                'pattern'   => '/{LOGIN_ADH}/',
            ],
            'adh_main_group'    =>  [
                'title'     => _T("Member's main group"),
                'pattern'   => '/{GROUP_ADH}/',
            ],
            'adh_groups'        =>  [
                'title'     => _T("Member's groups (as list)"),
                'pattern'   => '/{GROUPS_ADH}/'
            ],
            'adh_dues'          => [
                'title'     => _T('Member state of dues'),
                'pattern'   => '/{ADH_DUES}/'
            ],
            'days_remaining'    => [
                'title'     => _T('Membership remaining days'),
                'pattern'   => '/{DAYS_REMAINING}/',
            ],
            'days_expired'      => [
                'title'     => _T('Membership expired since'),
                'pattern'   => '/{DAYS_EXPIRED}/',
            ]
        ];

        if ($this->legacy === true) {
            $m_patterns += [
                '_adh_company' => [
                    'title'     => _T("Company name"),
                    'pattern'   => '/{COMPANY_NAME_ADH}/',
                ],
                '_adh_last_name'     =>  [
                    'title'     => _T('Last name'),
                    'pattern'   => '/{LASTNAME_ADH}/',
                ],
                '_adh_first_name'    =>  [
                    'title'     => _T('First name'),
                    'pattern'   => '/{FIRSTNAME_ADH}/',
                ],
                '_adh_login'         =>  [
                    'title'     => _T('Username'),
                    'pattern'   => '/{LOGIN}/',
                ],
                '_adh_email'         =>  [
                    'title'     => _T('Email'),
                    'pattern'   => '/{MAIL_ADH}/',
                ],
            ];
        }

        return $m_patterns + $dynamic_patterns;
    }

    /**
     * Get patterns for a contribution
     *
     * @return array<string,array<string,string>>
     */
    protected function getContributionPatterns(): array
    {
        $dynamic_patterns = $this->getDynamicPatterns('contrib');

        $c_patterns = [
            'contrib_label'     => [
                'title'     => _T('Contribution label'),
                'pattern'   => '/{CONTRIB_LABEL}/',
            ],
            'contrib_amount'    => [
                'title'     => _T('Amount'),
                'pattern'   => '/{CONTRIB_AMOUNT}/',
            ],
            'contrib_amount_letters' => [
                'title'     => _T('Amount (in letters)'),
                'pattern'   => '/{CONTRIB_AMOUNT_LETTERS}/',
            ],
            'contrib_amount_currency' => [
                'title'     => _T('Amount (with currency)'),
                'pattern'   => '/{CONTRIB_AMOUNT_CURRENCY}/',
            ],
            'contrib_date'      => [
                'title'     => _T('Full date'),
                'pattern'   => '/{CONTRIB_DATE}/',
            ],
            'contrib_year'      => [
                'title'     => _T('Contribution year'),
                'pattern'   => '/{CONTRIB_YEAR}/',
            ],
            'contrib_comment'   => [
                'title'     => _T('Comment'),
                'pattern'   => '/{CONTRIB_COMMENT}/',
            ],
            'contrib_bdate'     => [
                'title'     => _T('Begin date'),
                'pattern'   => '/{CONTRIB_BEGIN_DATE}/',
            ],
            'contrib_edate'     => [
                'title'     => _T('End date'),
                'pattern'   => '/{CONTRIB_END_DATE}/',
            ],
            'contrib_id'        => [
                'title'     => _T('Contribution id'),
                'pattern'   => '/{CONTRIB_ID}/',
            ],
            'contrib_payment'   => [
                'title'     => _T('Payment type'),
                'pattern'   => '/{CONTRIB_PAYMENT_TYPE}/'
            ],
            'contrib_info'      => [
                'title'     => _T('Contribution information'),
                'pattern'   => '/{CONTRIB_INFO}/'
            ]
        ];

        if ($this->legacy === true) {
            foreach ($c_patterns as $key => $pattern) {
                $nkey = '_' . $key;
                $pattern['pattern'] = str_replace(
                    'CONTRIB_',
                    'CONTRIBUTION_',
                    $pattern['pattern']
                );
                $c_patterns[$nkey] = $pattern;
            }

            $c_patterns['__contrib_label'] = [
                'title'     => $c_patterns['contrib_label']['title'],
                'pattern'   => '/{CONTRIB_TYPE}/'
            ];
        }

        //handle DEADLINE alias
        $c_patterns['deadline'] = [
            'title'     => $c_patterns['contrib_edate']['title'],
            'pattern'   => '/{DEADLINE}/'
        ];

        return $c_patterns + $dynamic_patterns;
    }

    /**
     * Get documents repository
     *
     * No list filters: only replaceable documents are read.
     */
    private function getDocumentsRepository(): Documents
    {
        return new Documents($this->zdb, $this->login);
    }

    /**
     * Get patterns for documents
     *
     * @return array<string,array<string,string>>
     */
    protected function getDocumentsPatterns(): array
    {
        $documents = $this->getDocumentsRepository();

        $d_patterns = [
            'documents_uri' => [
                'title'     => _T('Public documents page URI'),
                'pattern'   => '/{DOCUMENTS_URI}/'
            ]
        ];

        foreach ($documents->getSystemTypes() as $type => $type_name) {
            $d_patterns['documents_' . $type] = [
                //TRANS: %1$s is the documents type name
                'title'     => sprintf(_T('Links to "%1$s" documents'), $type_name),
                'pattern'   => sprintf('/{DOCUMENTS_%s}/', strtoupper($type))
            ];
        }

        foreach ($documents->getReplaceableList() as $id => $document) {
            $d_patterns['document_' . $id] = [
                //TRANS: %1$s is the document file name, %2$s its visibility
                'title'     => sprintf(
                    _T('Link to document "%1$s" (%2$s)'),
                    $document->getDocumentFilename(),
                    $document->getPermissionName()
                ),
                'pattern'   => sprintf('/{DOCUMENT_%d}/', $id)
            ];
        }

        return $d_patterns;
    }

    /**
     * Set mail instance
     *
     * @param PHPMailer $mail PHPMailer instance
     */
    public function setMail(PHPMailer $mail): self
    {
        $this->mail = $mail;
        return $this;
    }

    /**
     * Convert address line breaks to HTML ones
     *
     * Unlike nl2br(), original line breaks are dropped; kept ones would be
     * rendered as an extra leading space by the PDF engine.
     *
     * @param string $address Postal address
     */
    private static function addressToHtml(string $address): string
    {
        return preg_replace('/\R/', '<br/>', $address);
    }

    /**
     * Escape a plain text value
     *
     * Replacement values are HTML: PDF render them, mails convert them to
     * text. A plain value read as HTML would lose an entity or what looks
     * like a tag.
     *
     * @param mixed $value Value
     */
    private static function escape(mixed $value): mixed
    {
        return is_string($value) ? htmlspecialchars($value) : $value;
    }

    /**
     * Set main replacements
     */
    public function setMain(): self
    {
        $address = self::escape($this->preferences->getPostalAddress());
        $address_multi = self::addressToHtml($address);

        $website = '';
        if ($this->preferences->pref_website !== '') {
            $website_url = self::escape($this->preferences->pref_website);
            $website = '<a href="' . $website_url . '">' . $website_url . '</a>';
        }

        $logo = new Logo();
        if ($this->mail !== null) {
            $logo_content = $this->preferences->getURL() . $this->routeparser->urlFor('logo');
        } else {
            $logo_content = Pdf::getDataUri($logo->getPath(PictureSize::Thumb2x));
        }
        $logo_elt = sprintf(
            '<img src="%1$s" width="%2$s" height="%3$s" alt="" />',
            $logo_content,
            $logo->getOptimalWidth(),
            $logo->getOptimalHeight()
        );

        $print_logo = new PrintLogo($logo);
        if ($this->mail !== null) {
            $print_logo_content = $this->preferences->getURL() . $this->routeparser->urlFor('printLogo');
        } else {
            $print_logo_content = Pdf::getDataUri($print_logo->getPath(PictureSize::Thumb2x));
        }
        $print_logo_elt = sprintf(
            '<img src="%1$s" width="%2$s" height="%3$s" alt="" />',
            $print_logo_content,
            $print_logo->getOptimalWidth(),
            $print_logo->getOptimalHeight()
        );

        $this->setReplacements(
            [
                'asso_name'          => self::escape($this->preferences->pref_nom),
                'asso_slogan'        => self::escape($this->preferences->pref_slogan),
                'asso_address'       => $address,
                'asso_address_multi' => $address_multi,
                'asso_phone_number'  => self::escape($this->preferences->getPhoneNumber()),
                'asso_email'         => self::escape($this->preferences->pref_org_email),
                'asso_website'       => $website,
                'asso_logo'          => $logo_elt,
                'asso_print_logo'    => $print_logo_elt,
                //TRANS: see https://www.php.net/manual/datetime.format.php
                'date_now'           => self::escape(date(_T('Y-m-d'))),
                'login_uri'          => self::escape($this->preferences->getURL() . $this->routeparser->urlFor('login')),
                //already HTML
                'asso_footer'        => $this->preferences->pref_footer
            ]
        );

        /** the list of all dynamic fields */
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $dynamic_fields = $fields->getList('prefs');
        $this->setDynamicFields(
            form_name: 'prefs',
            dynamic_fields: $dynamic_fields,
            object: $this->preferences
        );

        return $this;
    }

    /**
     * Set contribution and proceed related replacements
     */
    public function setNoContribution(): self
    {
        $c_replacements = [
            'contrib_label'     => null,
            'contrib_amount'    => null,
            'contrib_amount_letters' => null,
            'contrib_amount_currency' => null,
            'contrib_date'      => null,
            'contrib_year'      => null,
            'contrib_comment'   => null,
            'contrib_bdate'     => null,
            'contrib_edate'     => null,
            'contrib_id'        => null,
            'contrib_payment'   => null,
            'contrib_info'      => null
        ];

        foreach ($c_replacements as $key => $replacement) {
            $nkey = '_' . $key;
            $c_replacements[$nkey] = $replacement;
        }
        $c_replacements['__contrib_label'] = $c_replacements['contrib_label'];

        //handle DEADLINE alias
        $c_replacements['deadline'] = null;

        $this->setReplacements($c_replacements);

        /** the list of all dynamic fields */
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $dynamic_fields = $fields->getList('contrib');
        $this->setDynamicFields(
            form_name: 'contrib',
            dynamic_fields: $dynamic_fields,
            object: null
        );

        return $this;
    }

    /**
     * Set contribution and proceed related replacements
     *
     * @param Contribution $contrib Contribution
     */
    public function setContribution(Contribution $contrib): self
    {
        $formatter = new NumberFormatter($this->i18n->getID(), NumberFormatter::SPELLOUT);
        $currency = new Currency($this->preferences, $this->i18n);
        //replacements are about a stored contribution
        $type = $contrib->type ?? throw new LogicException('Contribution has no type');
        $amount = $contrib->amount ?? throw new LogicException('Contribution has no amount');
        $date = $contrib->raw_date ?? throw new LogicException('Contribution has no date');

        $c_replacements = [
            'contrib_label'     => $type->libelle,
            'contrib_amount'    => $amount,
            'contrib_amount_letters' => $formatter->format($amount),
            'contrib_amount_currency' => $currency->format($amount, $this->i18n->getID()),
            'contrib_date'      => $contrib->date,
            'contrib_year'      => $date->format('Y'),
            'contrib_comment'   => $contrib->info,
            'contrib_bdate'     => $contrib->begin_date,
            'contrib_edate'     => $contrib->end_date,
            'contrib_id'        => $contrib->id,
            'contrib_payment'   => $contrib->getPaymentType(),
            'contrib_info'      => $contrib->info
        ];

        foreach ($c_replacements as $key => $replacement) {
            $nkey = '_' . $key;
            $c_replacements[$nkey] = $replacement;
        }
        $c_replacements['__contrib_label'] = $c_replacements['contrib_label'];

        //handle DEADLINE alias
        $c_replacements['deadline'] = $c_replacements['contrib_edate'];

        $this->setReplacements(array_map(self::escape(...), $c_replacements));

        /** the list of all dynamic fields */
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $dynamic_fields = $fields->getList('contrib');
        $this->setDynamicFields(
            form_name: 'contrib',
            dynamic_fields: $dynamic_fields,
            object: $contrib
        );

        return $this;
    }

    /**
     * Set member and proceed related replacements
     *
     * @param Adherent $member Member
     */
    public function setMember(Adherent $member): self
    {
        $address = $member->getAddress();
        $address_multi = self::addressToHtml(self::escape($address));

        if ($member->isMan()) {
            $gender = _T("Man");
        } elseif ($member->isWoman()) {
            $gender = _T("Woman");
        } else {
            $gender = _T("Unspecified");
        }

        $member_groups = $member->getGroups();
        $main_group = _T("None");
        $group_list = self::escape(_T("None"));
        if (count($member_groups) > 0) {
            $main_group = current($member_groups)->getName();
            $group_list = '<ul>';
            foreach ($member_groups as $group) {
                $group_list .= '<li>' . self::escape($group->getName()) . '</li>';
            }
            $group_list .= '</ul>';
        }

        $this->setReplacements(
            array_map(self::escape(...), [
                'adh_title'         => $member->stitle,
                'adh_id'            => $member->id,
                'adh_num'           => $member->number,
                'adh_name'          => $member->sfullname,
                'adh_last_name'     => $member->name,
                'adh_first_name'    => $member->surname,
                'adh_nickname'      => $member->nickname,
                'adh_gender'        => $gender,
                'adh_birth_date'    => $member->birthdate,
                'adh_birth_place'   => $member->birth_place,
                'adh_creation_date' => $member->creation_date,
                'adh_profession'    => $member->job,
                'adh_company'       => $member->company_name,
                'adh_address'       => $address,
                'adh_zip'           => $member->getZipcode(),
                'adh_town'          => $member->getTown(),
                'adh_country'       => $member->getCountry(),
                'adh_phone'         => $member->phone,
                'adh_mobile'        => $member->gsm,
                //always take current member email, to be sure.
                'adh_email'         => $member->email,
                'adh_login'         => $member->login,
                'adh_main_group'    => $main_group,
                'adh_dues'          => $member->getDues(),
                'days_remaining'    => $member->days_remaining,
                'days_expired'      => (int)$member->days_remaining + 1,
                //Handle COMPANY_NAME_ADH... https://bugs.galette.eu/issues/1530
                '_adh_company'      => $member->company_name,
                //Handle old names for variables ... https://bugs.galette.eu/issues/1393
                '_adh_last_name'    => $member->name,
                '_adh_first_name'   => $member->surname,
                '_adh_login'        => $member->login,
                '_adh_email'        => $member->email
            ]) + [
                'adh_address_multi' => $address_multi,
                'adh_groups'        => $group_list
            ]
        );

        /** the list of all dynamic fields */
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $dynamic_fields = $fields->getList('adh');
        $this->setDynamicFields(
            form_name: 'adh',
            dynamic_fields: $dynamic_fields,
            object: $member
        );

        return $this;
    }

    /**
     * Set the dynamic fields of an object, and proceed related replacements
     *
     * For objects of plugins forms: their patterns are named after the form,
     * as `{DYNFIELD_<field id>_<FORM>}` and `{LABEL_DYNFIELD_<field id>_<FORM>}`;
     * getDynamicPatterns() lists them, for a legend.
     *
     * @param DynamicsInterface $object Object of a plugin form
     */
    public function setDynamicObject(DynamicsInterface $object): self
    {
        $form_name = $object->getFormName();

        $this->setPatterns($this->getDynamicPatterns($form_name));
        //the fields the object holds values for: one added since is left empty,
        //as are those the object hides
        $dynamic_fields = array_filter(
            $object->getDynamicFields()->getFields(),
            fn(DynamicField $field): bool => !$object->isDynamicFieldHidden($field)
        );
        return $this->setDynamicFields(
            form_name: $form_name,
            dynamic_fields: $dynamic_fields,
            object: $object
        );
    }

    /**
     * Set documents related replacements
     */
    public function setDocuments(): self
    {
        $documents = $this->getDocumentsRepository();

        $d_replacements = [
            'documents_uri' => $this->preferences->getURL() . $this->routeparser->urlFor('documentsPublicList')
        ];

        $links = [];
        $typed_links = array_fill_keys(array_keys($documents->getSystemTypes(translated: false)), []);
        foreach ($documents->getReplaceableList() as $id => $document) {
            $links[$id] = $this->getDocumentLink($document);
            if (isset($typed_links[$document->getType()])) {
                $typed_links[$document->getType()][] = $links[$id];
            }
        }

        //documents may have changed since patterns were set: values must match patterns, not current list
        foreach (array_keys($this->patterns) as $key) {
            if (preg_match('/^document_(\d+)$/', $key, $match)) {
                $d_replacements[$key] = $links[(int)$match[1]] ?? '';
            }
        }

        foreach ($typed_links as $type => $links) {
            $d_replacements['documents_' . $type] = (
                count($links) > 0
                ? '<ul><li>' . implode('</li><li>', $links) . '</li></ul>'
                : ''
            );
        }

        $this->setReplacements($d_replacements);

        return $this;
    }

    /**
     * Get download link for a document
     *
     * @param Document $document Document
     */
    private function getDocumentLink(Document $document): string
    {
        $url = $this->preferences->getURL() . $this->routeparser->urlFor(
            'getDocumentFile',
            ['id' => (string)$document->getId()]
        );
        //escaped for mails too: they are converted from HTML, which would decode "&amp;" in a file name
        $filename = htmlspecialchars($document->getDocumentFilename());

        if ($this instanceof Texts) {
            return sprintf('%1$s (%2$s)', $filename, $url);
        }

        return sprintf('<a href="%1$s">%2$s</a>', $url, $filename);
    }

    /**
     * Set dynamic fields and proceed related replacements
     *
     * @param string                  $form_name      Form name
     * @param array<string|int,mixed> $dynamic_fields Dynamic fields
     * @param ?DynamicsInterface      $object         Related object
     */
    private function setDynamicFields(
        string $form_name,
        array $dynamic_fields,
        ?DynamicsInterface $object
    ): self {
        $uform_name = strtoupper($form_name);

        $dynamic_patterns = $this->getDynamicPatterns($form_name);
        foreach ($dynamic_patterns as $dynamic_pattern) {
            $pattern = trim((string)$dynamic_pattern['pattern'], '/');
            $key   = strtolower(rtrim(ltrim($pattern, '{'), '}'));
            $value = '';

            //a field missing from the given ones is replaced with nothing
            if (
                preg_match("/^{LABEL_DYNFIELD_([0-9]+)_$uform_name}$/", $pattern, $match)
                && isset($dynamic_fields[(int)$match[1]])
            ) {
                /** dynamic field label */
                $field_id = (int)$match[1];
                $value    = self::escape($dynamic_fields[$field_id]->getName());
            }
            if (
                preg_match("/^{(INPUT_|VALUE_)?DYNFIELD_([0-9]+)_$uform_name}$/", $pattern, $match)
                && isset($dynamic_fields[(int)$match[2]])
            ) {
                /** dynamic field value */
                $value .= $this->getDynamicFieldReplacement(
                    $form_name,
                    $dynamic_fields[(int)$match[2]],
                    $object,
                    trim($match[1], '_')
                );
            }

            $this->setReplacements([$key => $value]);
            Analog::log("adding dynamic replacement $key => $value", Analog::DEBUG);
        }

        return $this;
    }

    /**
     * Get replacement for a dynamic field value
     *
     * @param string             $form_name Form name
     * @param mixed              $field     Dynamic field, as listed
     * @param ?DynamicsInterface $object    Object values belong to
     * @param string             $capacity  Requested capacity: INPUT, VALUE or none
     */
    private function getDynamicFieldReplacement(
        string $form_name,
        mixed $field,
        ?DynamicsInterface $object,
        string $capacity
    ): string {
        $field_id = (int)$field->getId();
        $field_values = $this->getDynamicFieldOccurrences($field_id, $object);

        $value = '';
        switch ($field->getType()) {
            case DynamicField::CHOICE:
                $value .= $this->getChoiceReplacement($field, $field_values, $capacity);
                break;
            case DynamicField::BOOLEAN:
                foreach ($field_values as $field_value) {
                    $value .= ($field_value['field_val'] ? _T("Yes") : _T("No"));
                }
                break;
            case DynamicField::FILE:
                $value .= $this->getFileReplacement($form_name, $field_id, $field_values, $object);
                break;
            case DynamicField::TEXT:
            case DynamicField::LINE:
            case DynamicField::DATE:
                $value .= implode('<br/>', array_column($field_values, 'display'));
                break;
        }
        return $value;
    }

    /**
     * Get dynamic field occurrences of an object
     *
     * @param int                $field_id Dynamic field id
     * @param ?DynamicsInterface $object   Object values belong to
     *
     * @return array<int, array{val_index: int, field_val: mixed, display: mixed}>
     */
    private function getDynamicFieldOccurrences(int $field_id, ?DynamicsInterface $object): array
    {
        //an ordered list, so that two occurrences sharing a value both show up
        $field_values = [];
        if ($object !== null) {
            $all_values = $object->getDynamicFields()->getValues($field_id);
            foreach ($all_values as $field_value) {
                $field_values[] = [
                    'val_index' => (int)$field_value['val_index'],
                    'field_val' => $field_value['field_val'],
                    //a choice occurrence shows its label, not its index
                    'display'   => $field_value['text_val'] ?? $field_value['field_val']
                ];
            }
        }
        return $field_values;
    }

    /**
     * Get replacement for a choice dynamic field
     *
     * @param mixed                                                               $field        Dynamic field, as listed
     * @param array<int, array{val_index: int, field_val: mixed, display: mixed}> $field_values Occurrences
     * @param string                                                              $capacity     Requested capacity
     */
    private function getChoiceReplacement(mixed $field, array $field_values, string $capacity): string
    {
        $field_id = $field->getId();
        $field_name = self::escape($field->getName());
        $choice_values = $field->getValues();
        $value = '';
        if ($capacity === 'INPUT') {
            $selected = array_column($field_values, 'field_val');
            foreach ($choice_values as $choice_idx => $choice_value) {
                $value .= '<input type="radio" class="box" name="' . $field_name . '" value="' . $field_id . '"';
                if (in_array($choice_idx, $selected)) {
                    $value .= ' checked="checked"';
                }
                $value .= ' disabled="disabled">' . self::escape($choice_value) . '&nbsp;';
            }
        } else {
            //a choice label is plain text, unlike stored values
            $value .= implode('', array_map(self::escape(...), array_column($field_values, 'display')));
        }
        return $value;
    }

    /**
     * Get replacement for a file dynamic field: links to stored files
     *
     * @param string                                                              $form_name    Form name
     * @param int                                                                 $field_id     Dynamic field id
     * @param array<int, array{val_index: int, field_val: mixed, display: mixed}> $field_values Occurrences
     * @param ?DynamicsInterface                                                  $object       Object files belong to
     */
    private function getFileReplacement(
        string $form_name,
        int $field_id,
        array $field_values,
        ?DynamicsInterface $object
    ): string {
        $value = '';
        foreach ($field_values as $field_value) {
            if (empty($field_value['field_val'])) {
                continue;
            }
            $spattern = (
                ($this instanceof Texts)
                ? '%3$s (%1$s%2$s)'
                : '<a href="%1$s%2$s">%3$s</a>'
            );
            $value .= sprintf(
                $spattern,
                $this->preferences->getURL(),
                $this->routeparser->urlFor(
                    'getDynamicFile',
                    [
                        'form_name' => $form_name,
                        'id' => (string)$object?->getID(),
                        'fid' => (string)$field_id,
                        //the file on disk is named after the value index
                        'pos' => (string)$field_value['val_index'],
                        'name' => (string)$field_value['field_val']
                    ]
                ),
                $field_value['field_val']
            );
        }
        return $value;
    }

    /**
     * Build legend array
     *
     * @return array<string, array<string, array<string, array<string, string>>|string>>
     */
    public function getLegend(): array
    {
        $legend = [];

        $legend['main'] = [
            'title'     => _T('Main information'),
            'patterns'  => $this->getMainPatterns()
        ];

        $legend['member'] = [
            'title'     => _T('Member information'),
            'patterns'  => $this->getMemberPatterns()
        ];

        $legend['documents'] = [
            'title'     => _T('Documents'),
            'patterns'  => $this->getDocumentsPatterns()
        ];

        return $legend;
    }

    /**
     * Get configured replacements
     *
     * @return array<string,?string>
     */
    public function getReplacements(): array
    {
        return $this->replaces;
    }

    /**
     * Set Db dependency
     *
     * @param Db $db Db instance
     */
    public function setDb(Db $db): self
    {
        $this->zdb = $db;
        return $this;
    }

    /**
     * Set Login dependency
     *
     * @param Login $login Login instance
     */
    public function setLogin(Login $login): self
    {
        $this->login = $login;
        return $this;
    }

    /**
     * Set Preferences dependency
     *
     * @param Preferences $preferences Preferences instance
     */
    public function setPreferences(Preferences $preferences): self
    {
        $this->preferences = $preferences;
        return $this;
    }

    /**
     * Set RouteParser dependency
     *
     * @param RouteParser $routeparser RouteParser instance
     */
    public function setRouteparser(RouteParser $routeparser): self
    {
        $this->routeparser = $routeparser;
        return $this;
    }

    /**
     * Set I18n dependency
     *
     * @param I18n $i18n I18n instance
     */
    public function setI18n(I18n $i18n): self
    {
        $this->i18n = $i18n;
        return $this;
    }

    /**
     * Proceed replacement on given entry
     *
     * @param string $source Source string
     */
    protected function proceedReplacements(string $source): string
    {
        //handle translations
        $callback = (static fn($matches) => _T($matches[1]));
        $replaced = preg_replace_callback(
            '/_T\("([^\"]+)"\)/',
            $callback,
            $source
        );

        //order matters
        ksort($this->patterns, SORT_NATURAL);
        ksort($this->replaces, SORT_NATURAL);

        if (array_keys($this->patterns) !== array_keys($this->replaces)) {
            throw new RuntimeException('Patterns and replacements does not match!');
        }

        //handle replacements; values are literal text, "$1" or "\\1" in a name must not be read as backreferences
        $replaced = preg_replace(
            $this->patterns,
            array_map(
                static fn($replace) => addcslashes((string)$replace, '\\$'),
                $this->replaces
            ),
            (string)$replaced
        );

        //handle translations with replacements
        $repl_callback = (static fn($matches) => str_replace(
            $matches[1],
            $matches[2],
            $matches[3]
        ));
        $replaced = preg_replace_callback(
            '/str_replace\(\'([^,]+)\', ?\'([^,]+)\', ?\'(.*)\'\)/',
            $repl_callback,
            (string)$replaced
        );

        return trim((string)$replaced);
    }

    /**
     * Get patterns
     *
     * @return array<string>
     */
    public function getPatterns(): array
    {
        return $this->patterns;
    }

    /**
     * Set legacy mode
     */
    protected function setLegacy(): self
    {
        $this->legacy = true;
        return $this;
    }
}
