<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Filters;

use Analog\Analog;
use Galette\Core\Pagination;
use Galette\Entity\Group;
use Galette\Repository\Members;
use Slim\Views\Twig;

/**
 * Members list filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string $filter_str
 * @property ?int    $field_filter
 * @property ?int    $membership_filter
 * @property ?int    $filter_account
 * @property ?int    $email_filter
 * @property ?int    $group_filter
 * @property int[]   $selected
 * @property int[]   $unreachable
 * @property string  $query
 */

class MembersList extends Pagination
{
    //filters
    private ?string $filter_str = null;
    private ?int $field_filter = null;
    private ?int $membership_filter = null;
    private ?int $filter_account = null;
    private ?int $email_filter = null;
    private ?int $group_filter = null;

    /** @var array<int> */
    private array $selected = [];
    /** @var array<int> */
    private array $unreachable = [];

    protected string $query = '';

    /**
     * Criteria that have been dropped while setting values; never saved
     *
     * @var array<string>
     */
    private array $discarded = [];

    /** @var array<string> */
    protected array $memberslist_fields = [
        'filter_str',
        'field_filter',
        'membership_filter',
        'filter_account',
        'email_filter',
        'group_filter',
        'selected',
        'unreachable',
        'query'
    ];

    /**
     * Default constructor
     */
    public function __construct()
    {
        $this->reinit();
    }

    /**
     * Returns the field we want to default set order to
     */
    protected function getDefaultOrder(): int|string
    {
        return 'list_adh_name';
    }

    /**
     * Reinit default parameters
     */
    public function reinit(): void
    {
        global $preferences;

        parent::reinit();
        $this->filter_str = null;
        $this->field_filter = null;
        $this->membership_filter = null;
        $this->filter_account = $preferences->pref_filter_account;
        $this->email_filter = Members::FILTER_DC_EMAIL;
        $this->group_filter = null;
        $this->selected = [];
    }

    /**
     * Global getter method
     *
     * @param string $name name of the property we want to retrieve
     *
     * @return mixed the called property
     */
    public function __get(string $name): mixed
    {
        if (in_array($name, $this->pagination_fields)) {
            return parent::__get($name);
        } elseif (in_array($name, $this->memberslist_fields)) {
            return $this->$name;
        }

        throw new \RuntimeException(
            sprintf(
                'Unable to get property "%s::%s"!',
                static::class,
                $name
            )
        );
    }

    /**
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __isset(string $name): bool
    {
        return in_array($name, $this->pagination_fields) || in_array($name, $this->memberslist_fields);
    }

    /**
     * Global setter method
     *
     * @param string $name  name of the property we want to assign a value to
     * @param mixed  $value a relevant value for the property
     */
    public function __set(string $name, mixed $value): void
    {
        if (in_array($name, $this->pagination_fields)) {
            parent::__set($name, $value);
        } else {
            Analog::log(
                '[MembersList] Setting property `' . $name . '`',
                Analog::DEBUG
            );

            switch ($name) {
                case 'selected':
                    if (is_array($value)) {
                        //a posted selection must never reach a query as anything
                        //but a list of positive integers
                        $this->selected = array_values(array_unique(array_filter(
                            array_map(intval(...), array_filter($value, is_scalar(...))),
                            static fn(int $id): bool => $id > 0
                        )));
                    } elseif ($value !== null) {
                        Analog::log(
                            '[MembersList] Value for property `selected`'
                            . ' should be an array (' . gettype($value) . ' given)',
                            Analog::WARNING
                        );
                    }
                    break;
                case 'unreachable':
                    if (is_array($value)) {
                        $this->$name = $value;
                    } elseif ($value !== null) {
                        Analog::log(
                            '[MembersList] Value for property `' . $name
                            . '` should be an array (' . gettype($value) . ' given)',
                            Analog::WARNING
                        );
                    }
                    break;
                case 'filter_str':
                    $this->$name = $value;
                    break;
                case 'field_filter':
                case 'membership_filter':
                case 'filter_account':
                    if (is_numeric($value)) {
                        $this->$name = (int)$value;
                    } elseif ($value !== null) {
                        Analog::log(
                            '[MembersList] Value for property `' . $name
                            . '` should be an integer (' . gettype($value) . ' given)',
                            Analog::WARNING
                        );
                    }
                    break;
                case 'email_filter':
                    switch ($value) {
                        case Members::FILTER_DC_EMAIL:
                        case Members::FILTER_W_EMAIL:
                        case Members::FILTER_WO_EMAIL:
                            $this->email_filter = (int)$value;
                            break;
                        default:
                            Analog::log(
                                '[MembersList] Value for email filter should be either '
                                . Members::FILTER_DC_EMAIL . ', '
                                . Members::FILTER_W_EMAIL . ' or '
                                . Members::FILTER_WO_EMAIL . ' (' . $value . ' given)',
                                Analog::WARNING
                            );
                            break;
                    }
                    break;
                case 'group_filter':
                    if (is_numeric($value) && (int)$value === Members::GROUP_NONE) {
                        $this->group_filter = Members::GROUP_NONE;
                    } elseif (is_numeric($value) && $value > 0) {
                        $value = (int)$value;
                        //check group existence
                        $g = new Group();
                        $res = $g->load($value);
                        if ($res === true) {
                            $this->group_filter = $value;
                        } else {
                            Analog::log(
                                'Group #' . $value . ' does not exists!',
                                Analog::WARNING
                            );
                            //TRANS: %1$s is the group identifier
                            $this->discard(sprintf(_T('group #%1$s no longer exists'), $value));
                        }
                    } elseif ($value === null) {
                        $this->group_filter = null;
                    } else {
                        Analog::log(
                            '[MembersList] Value for group filter should be an '
                            . 'integer (' . gettype($value) . ' given)',
                            Analog::WARNING
                        );
                    }
                    break;
                case 'query':
                    $this->$name = $value;
                    break;
                default:
                    Analog::log(
                        '[MembersList] Unable to set property `' . $name . '`',
                        Analog::WARNING
                    );
                    break;
            }
        }
    }

    /**
     * Report a criteria that has been dropped
     *
     * Silently dropping a criteria widens the search, which may not be noticed
     * before a mailing is sent.
     *
     * @param string $criteria Human readable description
     */
    protected function discard(string $criteria): void
    {
        $this->discarded[] = $criteria;
    }

    /**
     * Get criteria that have been dropped
     *
     * @return array<string>
     */
    public function getDiscarded(): array
    {
        return $this->discarded;
    }

    /**
     * Set commons filters for templates
     *
     * @param Twig $view Template reference
     */
    public function setViewCommonsFilters(Twig $view): void
    {
        $filter_options = [
            Members::FILTER_NAME            => _T("Name"),
            Members::FILTER_NUMBER          => _T("Member number"),
            Members::FILTER_COMPANY_NAME    => _T("Company name"),
            Members::FILTER_ADDRESS         => _T("Address"),
            Members::FILTER_MAIL            => _T("Email,URL,IM"),
            Members::FILTER_JOB             => _T("Job"),
            Members::FILTER_INFOS           => _T("Infos"),
            Members::FILTER_ID              => _T("Member ID")
        ];

        //only offer filters current user can use
        $members = new Members($this);
        $filter_options = array_filter(
            $filter_options,
            fn(int $filter): bool => array_filter(Members::FILTER_FIELDS[$filter], $members->canFilterOn(...)) !== [],
            ARRAY_FILTER_USE_KEY
        );
        $fields = [
            'bool_display_info',
            'date_crea_adh',
            'date_modif_adh',
            'ddn_adh',
            'email_adh'
        ];
        $view->getEnvironment()->addGlobal(
            'filterable_fields',
            array_values(array_filter($fields, $members->canFilterOn(...)))
        );

        $view->getEnvironment()->addGlobal(
            'field_filter_options',
            $filter_options
        );

        $view->getEnvironment()->addGlobal(
            'membership_filter_options',
            [
                Members::MEMBERSHIP_ALL     => _T("All members"),
                Members::MEMBERSHIP_UP2DATE => _T("Up to date members"),
                Members::MEMBERSHIP_NEARLY  => _T("Close expiries"),
                Members::MEMBERSHIP_LATE    => _T("Latecomers"),
                Members::MEMBERSHIP_NEVER   => _T("Never contributed"),
                Members::MEMBERSHIP_STAFF   => _T("Staff members"),
                Members::MEMBERSHIP_ADMIN   => _T("Administrators"),
                Members::MEMBERSHIP_NONE    => _T("Non members")
            ]
        );

        $view->getEnvironment()->addGlobal(
            'filter_accounts_options',
            [
                Members::ALL_ACCOUNTS       => _T("All accounts"),
                Members::ACTIVE_ACCOUNT     => _T("Active accounts"),
                Members::INACTIVE_ACCOUNT   => _T("Inactive accounts")
            ]
        );
    }
}
