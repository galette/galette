<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Filters;

use Galette\Core\Logs;
use Galette\Helpers\DatesHelper;
use Throwable;
use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Entity\Status;
use Galette\Entity\ContributionsTypes;
use Galette\Repository\Members;
use Galette\DynamicFields\DynamicField;
use Galette\Repository\PaymentTypes;
use Galette\Repository\Groups;
use Galette\Util\RelativeDate;

use function Safe\preg_replace;

/**
 * Members list filters and paginator
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string             $creation_date_begin
 * @property ?string             $creation_date_end
 * @property ?string             $modif_date_begin
 * @property ?string             $modif_date_end
 * @property ?string             $due_date_begin
 * @property ?string             $due_date_end
 * @property ?string             $birth_date_begin
 * @property ?string             $birth_date_end
 * @property int                 $show_public_infos
 * @property int[]|int           $status
 * @property ?string             $contrib_creation_date_begin
 * @property ?string             $contrib_creation_date_end
 * @property ?string             $contrib_begin_date_begin
 * @property ?string             $contrib_begin_date_end
 * @property ?string             $contrib_end_date_begin
 * @property ?string             $contrib_end_date_end
 * @property ?string             $membership_period_begin
 * @property ?string             $membership_period_end
 * @property ?string             $first_membership_date_begin
 * @property ?string             $first_membership_date_end
 * @property int[]               $contributions_types
 * @property int[]               $payments_types
 * @property ?float              $contrib_min_amount
 * @property ?float              $contrib_max_amount
 * @property array<int, mixed>   $contrib_dynamic
 * @property array<mixed, mixed> $free_search
 * @property int                 $groups_search_log_op
 *
 * @property-read  string[]                               $search_fields
 * @property-read  array<int|string, array<string,mixed>> $groups_search
 * @property-write mixed                                  $groups_search Criteria as posted, normalized when set
 */

class AdvancedMembersList extends MembersList
{
    use DatesHelper;

    public const int OP_AND = 0;
    public const int OP_OR = 1;

    public const int OP_EQUALS = 0;
    public const int OP_CONTAINS = 1;
    public const int OP_NOT_EQUALS = 2;
    public const int OP_NOT_CONTAINS = 3;
    public const int OP_STARTS_WITH = 4;
    public const int OP_ENDS_WITH = 5;
    public const int OP_BEFORE = 6;
    public const int OP_AFTER = 7;
    public const int OP_IS_EMPTY = 8;
    public const int OP_IS_NOT_EMPTY = 9;

    /** Dates that can be bounded, each has a _begin and a _end property */
    private const array DATES = [
        'birth_date',
        'creation_date',
        'modif_date',
        'due_date',
        'contrib_creation_date',
        'contrib_begin_date',
        'contrib_end_date',
        'membership_period',
        'first_membership_date',
    ];

    private ?string $creation_date_begin = null;
    private ?string $creation_date_end = null;
    private ?string $modif_date_begin = null;
    private ?string $modif_date_end = null;
    private ?string $due_date_begin = null;
    private ?string $due_date_end = null;
    private ?string $birth_date_begin = null;
    private ?string $birth_date_end = null;
    private int $show_public_infos = Members::FILTER_DC_PUBINFOS;
    /** @var array<int> */
    private array $status = [];
    private ?string $contrib_creation_date_begin = null;
    private ?string $contrib_creation_date_end = null;
    private ?string $contrib_begin_date_begin = null;
    private ?string $contrib_begin_date_end = null;
    private ?string $contrib_end_date_begin = null;
    private ?string $contrib_end_date_end = null;
    private ?string $membership_period_begin = null;
    private ?string $membership_period_end = null;
    private ?string $first_membership_date_begin = null;
    private ?string $first_membership_date_end = null;
    /** @var array<int> */
    private array $contributions_types = [];
    /** @var array<int> */
    private array $payments_types = [];
    private ?float $contrib_min_amount = null;
    private ?float $contrib_max_amount = null;

    /** @var array<string> */
    protected array $advancedmemberslist_fields = [
        'creation_date_begin',
        'creation_date_end',
        'modif_date_begin',
        'modif_date_end',
        'due_date_begin',
        'due_date_end',
        'birth_date_begin',
        'birth_date_end',
        'show_public_infos',
        'status',
        'contrib_creation_date_begin',
        'contrib_creation_date_end',
        'contrib_begin_date_begin',
        'contrib_begin_date_end',
        'contrib_end_date_begin',
        'contrib_end_date_end',
        'membership_period_begin',
        'membership_period_end',
        'first_membership_date_begin',
        'first_membership_date_end',
        'contributions_types',
        'payments_types',
        'contrib_min_amount',
        'contrib_max_amount',
        'contrib_dynamic',
        'free_search',
        'groups_search',
        'groups_search_log_op'
    ];

    /** @var array<string> */
    protected array $virtuals_advancedmemberslist_fields = [
        'search_fields'
    ];

    /**
     * an empty free search criteria to begin
     *
     * @var array<string,mixed>
     */
    private array $free_search = [
        'empty' => [
            'field'     => '',
            'search'    => '',
            'log_op'    => self::OP_AND,
            'qry_op'    => self::OP_EQUALS
        ]
    ];

    /**
     * an empty group search criteria to begin
     *
     * @var array<string,mixed>
     */
    private array $groups_search = [
        'empty' => [
            'group'    => '',
        ]
    ];

    //defaults to 'OR' for group search
    private int $groups_search_log_op = self::OP_OR;

    /**
     * an empty contributions dynamic field criteria to begin
     *
     * @var array<string,mixed>
     */
    private array $contrib_dynamic = [];

    /**
     * Default constructor
     *
     * @param Preferences  $preferences Preferences instance, default values are read from
     * @param ?MembersList $simple      A simple filter search to keep
     */
    public function __construct(Preferences $preferences, ?MembersList $simple = null)
    {
        parent::__construct($preferences);
        if ($simple instanceof MembersList) {
            foreach ($this->pagination_fields as $pf) {
                switch ($pf) {
                    case 'ordered':
                        $this->setDirection($simple->getDirection());
                        break;
                    default:
                        $this->$pf = $simple->$pf;
                        break;
                }
            }
            foreach ($this->memberslist_fields as $mlf) {
                $this->$mlf = $simple->$mlf;
            }
        }
    }

    /**
     * Do we want to filter within contributions?
     */
    public function withinContributions(): bool
    {
        return
            $this->contrib_creation_date_begin != null
            || $this->contrib_creation_date_end != null
            || $this->contrib_begin_date_begin != null
            || $this->contrib_begin_date_end != null
            || $this->contrib_end_date_begin != null
            || $this->contrib_end_date_end != null
            || $this->contrib_min_amount != null
            || $this->contrib_max_amount != null
            || count($this->contrib_dynamic) > 0
            || count($this->contributions_types) > 0
            || count($this->payments_types) > 0
        ;
    }

    /**
     * Do we want to filter on membership periods?
     */
    public function withinMemberships(): bool
    {
        return
            $this->membership_period_begin != null
            || $this->membership_period_end != null
            || $this->first_membership_date_begin != null
            || $this->first_membership_date_end != null
        ;
    }

    /**
     * Reinit default parameters
     */
    public function reinit(): void
    {
        parent::reinit();

        $this->creation_date_begin = null;
        $this->creation_date_end = null;
        $this->modif_date_begin = null;
        $this->modif_date_end = null;
        $this->due_date_begin = null;
        $this->due_date_end = null;
        $this->birth_date_begin = null;
        $this->birth_date_end = null;
        $this->show_public_infos = Members::FILTER_DC_PUBINFOS;
        $this->status = [];

        $this->contrib_creation_date_begin = null;
        $this->contrib_creation_date_end = null;
        $this->contrib_begin_date_begin = null;
        $this->contrib_begin_date_end = null;
        $this->contrib_end_date_begin = null;
        $this->contrib_end_date_end = null;
        $this->membership_period_begin = null;
        $this->membership_period_end = null;
        $this->first_membership_date_begin = null;
        $this->first_membership_date_end = null;
        $this->contributions_types = [];
        $this->payments_types = [];
        $this->contrib_min_amount = null;
        $this->contrib_max_amount = null;

        $this->free_search = [
            'empty' => [
                'field'     => '',
                'search'    => '',
                'log_op'    => self::OP_AND,
                'qry_op'    => self::OP_EQUALS
            ]
        ];

        $this->contrib_dynamic = [];

        $this->groups_search = [
            'empty' => [
                'group'     => '',
            ]
        ];

        $this->groups_search_log_op = self::OP_OR;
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
        if (
            in_array($name, $this->pagination_fields)
            || in_array($name, $this->memberslist_fields)
        ) {
            return parent::__get($name);
        } elseif (
            in_array($name, $this->advancedmemberslist_fields)
            || in_array($name, $this->virtuals_advancedmemberslist_fields)
        ) {
            switch ($name) {
                case 'creation_date_begin':
                case 'creation_date_end':
                case 'modif_date_begin':
                case 'modif_date_end':
                case 'due_date_begin':
                case 'due_date_end':
                case 'birth_date_begin':
                case 'birth_date_end':
                case 'contrib_creation_date_begin':
                case 'contrib_creation_date_end':
                case 'contrib_begin_date_begin':
                case 'contrib_begin_date_end':
                case 'contrib_end_date_begin':
                case 'contrib_end_date_end':
                case 'membership_period_begin':
                case 'membership_period_end':
                case 'first_membership_date_begin':
                case 'first_membership_date_end':
                    if (RelativeDate::isRelative($this->$name)) {
                        return $this->$name;
                    }
                    return $this->getDate($name);
                case 'search_fields':
                    $search_fields = array_merge($this->memberslist_fields, $this->advancedmemberslist_fields);
                    $key = array_search('selected', $search_fields);
                    unset($search_fields[$key]);
                    $key = array_search('unreachable', $search_fields);
                    unset($search_fields[$key]);
                    $key = array_search('query', $search_fields);
                    unset($search_fields[$key]);
                    return $search_fields;
            }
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
        return
            in_array($name, $this->pagination_fields)
            || in_array($name, $this->memberslist_fields)
            || in_array($name, $this->advancedmemberslist_fields)
            || in_array($name, $this->virtuals_advancedmemberslist_fields);
    }

    /**
     * Global setter method
     *
     * @param string $name  name of the property we want to assign a value to
     * @param mixed  $value a relevant value for the property
     */
    public function __set(string $name, mixed $value): void
    {
        if (
            in_array($name, $this->pagination_fields)
            || in_array($name, $this->memberslist_fields)
        ) {
            parent::__set($name, $value);
            return;
        }

        Analog::log(
            '[AdvancedMembersList] Setting property `' . $name . '`',
            Analog::DEBUG
        );

        if ($this->isDateBound($name)) {
            if (RelativeDate::isRelative($value)) {
                //checked from validate()
                $this->$name = $value;
            } else {
                $this->setFilterDate($name, (string)$value, str_contains($name, 'begin'));
            }
            return;
        }

        switch ($name) {
            case 'contrib_min_amount':
            case 'contrib_max_amount':
                $this->setAmount($name, $value);
                break;
            case 'show_public_infos':
                $this->setShowPublicInfos($value);
                break;
            case 'status':
                $this->status = $this->keepNumericValues($value, 'status');
                break;
            case 'contributions_types':
                $this->contributions_types = $this->keepNumericValues($value, 'contribution type');
                break;
            case 'payments_types':
                $this->payments_types = $this->keepNumericValues($value, 'payment type');
                break;
            case 'free_search':
                $this->setFreeSearch($value);
                break;
            case 'contrib_dynamic':
                $this->setContribDynamic($value);
                break;
            case 'groups_search':
                $this->setGroupsSearch($value);
                break;
            case 'groups_search_log_op':
                $this->setGroupsSearchLogOp($value);
                break;
            default:
                $this->setContribDynamicField($name, $value);
                break;
        }
    }

    /**
     * Is given property a date bound (like birth_date_begin)?
     *
     * @param string $name Property name
     */
    private function isDateBound(string $name): bool
    {
        $date = preg_replace('/_(begin|end)$/', '', $name);
        return $date !== $name && in_array($date, self::DATES, strict: true);
    }

    /**
     * Set a contribution amount bound
     *
     * @param string $name  Property name
     * @param mixed  $value Amount
     */
    private function setAmount(string $name, mixed $value): void
    {
        if (is_float($value)) {
            $this->$name = $value;
        } elseif ($value !== null) {
            Analog::log(
                'Incorrect amount for ' . $name . '! '
                . 'Should be a float (' . gettype($value) . ' given)',
                Analog::WARNING
            );
        }
    }

    /**
     * Set public information filter
     *
     * @param mixed $value Value
     */
    private function setShowPublicInfos(mixed $value): void
    {
        if (is_numeric($value)) {
            $this->show_public_infos = (int)$value;
        } else {
            Analog::log(
                '[AdvancedMembersList] Value for property `show_public_infos'
                . '` should be an integer (' . gettype($value) . ' given)',
                Analog::WARNING
            );
        }
    }

    /**
     * Keep integer values only, logging the others
     *
     * @param mixed  $value A value or a list of values
     * @param string $label Filter label, for the log message
     *
     * @return array<int>
     */
    private function keepNumericValues(mixed $value, string $label): array
    {
        if (!is_array($value)) {
            $value = [$value];
        }
        $kept = [];
        foreach ($value as $v) {
            $int = filter_var($v, FILTER_VALIDATE_INT);
            if ($int !== false) {
                $kept[] = $int;
            } else {
                Analog::log(
                    '[AdvancedMembersList] Value for ' . $label . ' filter should be an '
                    . 'integer (' . gettype($v) . ' given',
                    Analog::WARNING
                );
            }
        }
        return $kept;
    }

    /**
     * Set free search criteria
     *
     * @param mixed $value One criteria, or a list of criteria
     */
    private function setFreeSearch(mixed $value): void
    {
        if (isset($this->free_search['empty']) && !isset($value['empty'])) {
            unset($this->free_search['empty']);
        }

        if (static::isValidFreeSearch($value)) {
            //should this happen?
            $values = [$value];
        } else {
            $values = $value;
        }

        foreach ($values as $key => $criteria) {
            if ($key === 'empty') {
                //placeholder for the form, not a criteria
                continue;
            }
            if (static::isValidFreeSearch($criteria)) {
                $this->free_search[$criteria['idx']] = $this->buildFreeSearchDate($criteria);
            } else {
                Analog::log(
                    '[AdvancedMembersList] bad construct for free filter',
                    Analog::WARNING
                );
            }
        }
    }

    /**
     * Convert the searched value of a date free search criteria to ISO format
     *
     * @param array<string,mixed> $criteria Free search criteria
     *
     * @return array<string,mixed>
     */
    private function buildFreeSearchDate(array $criteria): array
    {
        if (
            $criteria['type'] == DynamicField::DATE
            && !RelativeDate::isRelative($criteria['search'])
            && $criteria['search'] !== null
            && trim((string)$criteria['search']) !== ''
        ) {
            try {
                $criteria['search'] = $this->buildDate($criteria['search']);
            } catch (Throwable) {
                Analog::log(
                    'Incorrect date format for ' . $criteria['field']
                    . '! was: ' . $criteria['search'],
                    Analog::WARNING
                );
            }
        }
        return $criteria;
    }

    /**
     * Set dynamic contributions fields criteria
     *
     * @param mixed $value Criteria
     */
    private function setContribDynamic(mixed $value): void
    {
        if (is_array($value)) {
            //fields existence and dates are checked from validate()
            $this->contrib_dynamic = array_map($this->keepScalarOptions(...), $value);
        } else {
            Analog::log(
                '[AdvancedMembersList] Value for dynamic contribution fields filter should be an '
                . 'array (' . gettype($value) . ' given',
                Analog::WARNING
            );
        }
    }

    /**
     * Set groups criteria
     *
     * @param mixed $value One criteria, or a list of criteria
     */
    private function setGroupsSearch(mixed $value): void
    {
        if (isset($this->groups_search['empty'])) {
            unset($this->groups_search['empty']);
        }
        if (!is_array($value)) {
            Analog::log(
                '[AdvancedMembersList] Value for group filter should be an '
                . 'array (' . gettype($value) . ' given',
                Analog::WARNING
            );
            return;
        }

        if (isset($value['group']) && isset($value['idx'])) {
            $id = $value['idx'];
            unset($value['idx']);
            $value = [$id => $value];
        }

        //a whole list, as stored in saved searches
        $valid = $value !== [];
        foreach ($value as $gs) {
            $valid = $valid && is_array($gs) && isset($gs['group']);
        }

        if (!$valid) {
            Analog::log(
                '[AdvancedMembersList] bad construct for group filter',
                Analog::WARNING
            );
            return;
        }

        foreach ($value as $id => $gs) {
            if ($id === 'empty' || trim((string)$gs['group']) === '') {
                //placeholder for the form, not a criteria
                continue;
            }
            //existence is checked from validate()
            $this->groups_search[$id] = ['group' => $gs['group']];
        }
        if ($this->groups_search === []) {
            //form needs a first row to work on
            $this->groups_search = ['empty' => ['group' => '']];
        }
    }

    /**
     * Set groups criteria logical operator
     *
     * @param mixed $value Operator
     */
    private function setGroupsSearchLogOp(mixed $value): void
    {
        if ($value == self::OP_AND || $value == self::OP_OR) {
            $this->groups_search_log_op = $value;
        } else {
            Analog::log(
                '[AdvancedMembersList] Value for group filter logical operator should be '
                . ' in [0,1] (' . gettype($value) . '-> ' . $value . ' given )',
                Analog::WARNING
            );
        }
    }

    /**
     * Set a dynamic contribution field criteria (cds_* or cdsc_* properties)
     *
     * @param string $name  Property name
     * @param mixed  $value Criteria
     */
    private function setContribDynamicField(string $name, mixed $value): void
    {
        if (
            !str_starts_with($name, 'cds_')
            && !str_starts_with($name, 'cdsc_')
        ) {
            Analog::log(
                '[AdvancedMembersList] Unable to set property `'
                . $name . '`',
                Analog::WARNING
            );
            return;
        }

        if (is_array($value) || trim((string)$value) !== '') {
            $id = str_starts_with($name, 'cdsc_') ? substr($name, 5, strlen($name)) : substr($name, 4, strlen($name));
            //field existence and dates are checked from validate()
            $this->contrib_dynamic[$id] = $this->keepScalarOptions($value);
        }
    }

    /**
     * Keep only scalar options of a dynamic choice, so nothing but values
     * ever reaches the query
     *
     * @param mixed $value Criteria
     */
    private function keepScalarOptions(mixed $value): mixed
    {
        return is_array($value) ? array_values(array_filter($value, is_scalar(...))) : $value;
    }

    /**
     * Remove criteria that refer to something that does not exist
     *
     * Checks status, contributions and payments types, dynamic fields, groups
     * and relative dates.
     *
     * @param Db          $zdb         Database instance
     * @param Preferences $preferences Preferences instance
     * @param Login       $login       Login instance
     *
     * @return array<string> Human readable description of each removed criteria
     */
    public function validate(Db $zdb, Preferences $preferences, Login $login): array
    {
        $discarded = parent::validate($zdb, $preferences, $login);

        array_push($discarded, ...$this->validateDates($preferences));
        array_push($discarded, ...$this->validateStatus($zdb));
        array_push($discarded, ...$this->validateContributionsTypes($zdb));
        array_push($discarded, ...$this->validatePaymentsTypes($zdb, $preferences, $login));
        array_push($discarded, ...$this->validateFreeSearch($zdb, $preferences));
        array_push($discarded, ...$this->validateContribDynamic($zdb, $preferences));
        array_push($discarded, ...$this->validateGroupsSearch($zdb));

        return $discarded;
    }

    /**
     * Discard invalid relative dates criteria
     *
     * @param Preferences $preferences Preferences instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validateDates(Preferences $preferences): array
    {
        $discarded = [];
        $labels = [
            'birth_date' => _T('Birth date'),
            'creation_date' => _T('Creation date'),
            'modif_date' => _T('Modification date'),
            'due_date' => _T('Due date'),
            'contrib_creation_date' => _T('Contribution creation date'),
            'contrib_begin_date' => _T('Contribution begin date'),
            'contrib_end_date' => _T('Contribution end date'),
            'membership_period' => _T('Membership over a period'),
            'first_membership_date' => _T('First membership date'),
        ];
        foreach (self::DATES as $date) {
            foreach (['begin', 'end'] as $bound) {
                $name = $date . '_' . $bound;
                $value = $this->$name;
                if (!is_string($value) || !RelativeDate::isRelative($value)) {
                    continue;
                }
                $issue = $this->getRelativeDateIssue($value, $labels[$date], $preferences);
                if ($issue !== null) {
                    $discarded[] = $issue;
                    $this->$name = null;
                }
            }
        }

        return $discarded;
    }

    /**
     * Discard removed status
     *
     * @param Db $zdb Database instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validateStatus(Db $zdb): array
    {
        $discarded = [];
        $status = new Status($zdb);
        foreach ($this->status as $key => $id) {
            if ($status->get((int)$id) === false) {
                Analog::log('Status #' . $id . ' does not exists!', Analog::WARNING);
                //TRANS: %1$s is the status identifier
                $discarded[] = sprintf(_T('status #%1$s no longer exists'), $id);
                unset($this->status[$key]);
            }
        }
        $this->status = array_values($this->status);

        return $discarded;
    }

    /**
     * Discard removed contributions types
     *
     * @param Db $zdb Database instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validateContributionsTypes(Db $zdb): array
    {
        $discarded = [];
        $ctypes = new ContributionsTypes($zdb);
        foreach ($this->contributions_types as $key => $id) {
            if ($ctypes->get((int)$id) === false) {
                Analog::log('Contribution type #' . $id . ' does not exists!', Analog::WARNING);
                //TRANS: %1$s is the contribution type identifier
                $discarded[] = sprintf(_T('contribution type #%1$s no longer exists'), $id);
                unset($this->contributions_types[$key]);
            }
        }
        $this->contributions_types = array_values($this->contributions_types);

        return $discarded;
    }

    /**
     * Discard removed payments types
     *
     * @param Db          $zdb         Database instance
     * @param Preferences $preferences Preferences instance
     * @param Login       $login       Login instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validatePaymentsTypes(Db $zdb, Preferences $preferences, Login $login): array
    {
        $discarded = [];
        if ($this->payments_types !== []) {
            $ptlist = (new PaymentTypes($zdb, $preferences, $login))->getList();
            foreach ($this->payments_types as $key => $id) {
                if (!isset($ptlist[$id])) {
                    Analog::log('Payment type #' . $id . ' does not exists!', Analog::WARNING);
                    //TRANS: %1$s is the payment type identifier
                    $discarded[] = sprintf(_T('payment type #%1$s no longer exists'), $id);
                    unset($this->payments_types[$key]);
                }
            }
            $this->payments_types = array_values($this->payments_types);
        }

        return $discarded;
    }

    /**
     * Discard free search criteria on removed dynamic fields or with invalid relative dates
     *
     * @param Db          $zdb         Database instance
     * @param Preferences $preferences Preferences instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validateFreeSearch(Db $zdb, Preferences $preferences): array
    {
        $discarded = [];
        foreach ($this->free_search as $key => $fs) {
            if ($key === 'empty') {
                //placeholder for the form, not a criteria
                continue;
            }

            $field = (string)$fs['field'];
            if (str_starts_with($field, 'dyn_') && DynamicField::loadFieldType($zdb, (int)substr($field, 4)) === false) {
                Analog::log('Dynamic field ' . $field . ' does not exists!', Analog::WARNING);
                //TRANS: %1$s is the dynamic field identifier
                $discarded[] = sprintf(_T('dynamic field #%1$s no longer exists'), substr($field, 4));
                unset($this->free_search[$key]);
                continue;
            }

            if ((int)$fs['type'] === DynamicField::DATE && RelativeDate::isRelative($fs['search'])) {
                $issue = $this->getRelativeDateIssue($fs['search'], $field, $preferences);
                if ($issue !== null) {
                    $discarded[] = $issue;
                    unset($this->free_search[$key]);
                }
            }
        }

        return $discarded;
    }

    /**
     * Discard dynamic contributions fields criteria on removed fields or with invalid dates
     *
     * @param Db          $zdb         Database instance
     * @param Preferences $preferences Preferences instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validateContribDynamic(Db $zdb, Preferences $preferences): array
    {
        $discarded = [];
        foreach ($this->contrib_dynamic as $id => $cd) {
            $dyn_field = DynamicField::loadFieldType($zdb, (int)$id);
            if ($dyn_field === false) {
                Analog::log('Contribution dynamic field #' . $id . ' does not exists!', Analog::WARNING);
                $discarded[] = sprintf(_T('dynamic field #%1$s no longer exists'), $id);
                unset($this->contrib_dynamic[$id]);
                continue;
            }

            if (!$this->isUsableCriteria($dyn_field, $cd)) {
                //forged input
                unset($this->contrib_dynamic[$id]);
                continue;
            }

            if (!$dyn_field instanceof \Galette\DynamicFields\Date || !is_string($cd)) {
                continue;
            }

            if (RelativeDate::isRelative($cd)) {
                $issue = $this->getRelativeDateIssue($cd, $dyn_field->getName(), $preferences);
                if ($issue !== null) {
                    $discarded[] = $issue;
                    unset($this->contrib_dynamic[$id]);
                }
                continue;
            }

            try {
                $this->contrib_dynamic[$id] = $this->buildDate($cd);
            } catch (Throwable $e) {
                Logs::exception($e, 'Incorrect date format for ' . $dyn_field->getName() . '! was: ' . $cd, Analog::WARNING);
                $discarded[] = sprintf(_T('%1$s: invalid date "%2$s"'), $dyn_field->getName(), $cd);
                unset($this->contrib_dynamic[$id]);
            }
        }

        return $discarded;
    }

    /**
     * Can a value be searched on a dynamic field?
     *
     * An array is only legitimate for a multiple choice.
     *
     * @param DynamicField $field Dynamic field
     * @param mixed        $value Searched value
     */
    private function isUsableCriteria(DynamicField $field, mixed $value): bool
    {
        return !is_array($value) || $field instanceof \Galette\DynamicFields\Choice;
    }

    /**
     * Discard groups criteria on removed groups
     *
     * @param Db $zdb Database instance
     *
     * @return array<int, string> Discarded criteria
     */
    private function validateGroupsSearch(Db $zdb): array
    {
        $discarded = [];
        foreach ($this->groups_search as $key => $gs) {
            if ($key === 'empty') {
                //placeholder for the form, not a criteria
                continue;
            }
            if (!Groups::exists($zdb, (int)$gs['group'])) {
                Analog::log('Group #' . $gs['group'] . ' does not exists!', Analog::WARNING);
                $discarded[] = sprintf(_T('group #%1$s no longer exists'), $gs['group']);
                unset($this->groups_search[$key]);
            }
        }
        if ($this->groups_search === []) {
            //form needs a first row to work on
            $this->groups_search = ['empty' => ['group' => '']];
        }

        return $discarded;
    }

    /**
     * Tell why a relative date expression cannot be used
     *
     * @param string      $value       Relative date expression
     * @param string      $label       Field label, for reporting
     * @param Preferences $preferences Preferences instance
     *
     * @return ?string Human readable reason, null when the date can be resolved
     */
    private function getRelativeDateIssue(string $value, string $label, Preferences $preferences): ?string
    {
        if (!RelativeDate::isValid($value)) {
            Analog::log('Invalid relative date `' . $value . '` for ' . $label, Analog::WARNING);
            //TRANS: %1$s is the field label, %2$s the date
            return sprintf(_T('%1$s: invalid date "%2$s"'), $label, $value);
        }

        try {
            RelativeDate::resolve($value, $preferences);
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to resolve `' . $value . '`', Analog::WARNING);
            return sprintf(
                //TRANS: %1$s is the field label, %2$s the relative date (start of the membership period, ...)
                _T('%1$s: "%2$s" is not available'),
                $label,
                RelativeDate::describe($value)
            );
        }

        return null;
    }

    /**
     * Resolve a date filter value
     *
     * A relative date is computed against today; a regular date is returned
     * as is.
     *
     * @param ?string     $value       Date filter value
     * @param Preferences $preferences Preferences instance
     */
    public function resolveDate(?string $value, Preferences $preferences): ?string
    {
        if (!RelativeDate::isRelative($value)) {
            return $value;
        }

        try {
            return RelativeDate::resolve((string)$value, $preferences)->format('Y-m-d');
        } catch (Throwable $e) {
            //membership period may have been changed since the filter has been set
            Logs::exception($e, 'Unable to resolve date `' . $value . '`', Analog::WARNING);
            return null;
        }
    }

    /**
     * Get a date bound, in ISO format
     *
     * @param string      $field       Bound name, like birth_date_begin
     * @param Preferences $preferences Preferences instance
     */
    public function getResolvedDate(string $field, Preferences $preferences): ?string
    {
        if (!in_array(preg_replace('/_(begin|end)$/', '', $field), self::DATES, strict: true) || !property_exists($this, $field)) {
            throw new \RuntimeException(sprintf('"%s" is not a date bound of %s', $field, static::class));
        }

        if (RelativeDate::isRelative($this->$field)) {
            return $this->resolveDate($this->$field, $preferences);
        }

        $date = $this->getDate($field, formatted: true, translated: false);
        return is_string($date) ? $date : null;
    }

    /**
     * Get search parameters, to be saved
     *
     * Dates are kept language neutral: ISO format, or relative expression.
     *
     * @return array<string, mixed>
     */
    public function getSearchParameters(): array
    {
        $parameters = [];
        foreach ($this->search_fields as $field) {
            if (
                str_ends_with($field, '_date_begin')
                || str_ends_with($field, '_date_end')
                || str_starts_with($field, 'membership_period_')
            ) {
                $parameters[$field] = RelativeDate::isRelative($this->$field)
                    ? $this->$field
                    : $this->getDate($field, formatted: true, translated: false);
            } else {
                $parameters[$field] = $this->$field;
            }
        }

        return $parameters;
    }

    /**
     * Validate free search internal array
     *
     * Only the shape is checked here; the field name itself is checked against
     * the fields the form does offer when the query gets built, see
     * Galette\Repository\Members::getAllowedSearchFields().
     *
     * @param array<string,mixed> $data Array to validate
     */
    public static function isValidFreeSearch(array $data): bool
    {
        return isset($data['field']) && is_scalar($data['field'])
            && isset($data['search']) && is_scalar($data['search'])
            && isset($data['log_op']) && is_numeric($data['log_op'])
            && isset($data['qry_op']) && is_numeric($data['qry_op'])
            && isset($data['idx']) && is_numeric($data['idx'])
            && isset($data['type']) && is_numeric($data['type']);
    }
}
