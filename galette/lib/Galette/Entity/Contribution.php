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
use Galette\Entity\Attributes\Column;
use Safe\DateTime;
use Safe\DateTimeImmutable;
use Galette\Util\RelativeDate;
use Galette\Events\GaletteEvent;
use Galette\Access\AccessControl;
use Galette\Access\MembersScope;
use Galette\Features\AccessControlled;
use Galette\Features\HasEvent;
use Galette\Interfaces\AccessManagementInterface;
use Galette\Interfaces\DynamicsInterface;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\IO\ExternalScript;
use Galette\IO\PdfContribution;
use Galette\Repository\PaymentTypes;
use Galette\Features\Dynamics;
use Galette\Helpers\EntityHelper;
use Galette\Util\Currency;
use League\Event\EventDispatcher;

use function Safe\mkdir;

/**
 * Contribution class for galette
 * Manage membership fees and donations.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property int                                  $id
 * @property ?string                              $date
 * @property ?DateTime                            $raw_date
 * @property ?int                                 $member
 * @property ?ContributionsTypes                  $type
 * @property ?float                               $amount
 * @property ?int                                 $payment_type
 * @property ?float                               $orig_amount
 * @property ?string                              $info
 * @property ?string                              $begin_date
 * @property ?DateTime                            $raw_begin_date
 * @property ?string                              $end_date
 * @property ?DateTime                            $raw_end_date
 * @property ?Transaction                         $transaction
 * @property ?int                                 $extension
 * @property int                                  $duration
 * @property ?int                                 $model
 * @property array<string, array<string, string>> $fields
 */
class Contribution implements AccessManagementInterface, DynamicsInterface
{
    use AccessControlled;
    use Dynamics;
    use HasEvent;
    use EntityHelper {
        getFieldLabel as protected trait_getFieldLabel;
        __isset as protected trait___isset;
    }

    public const string TABLE = 'cotisations';
    public const string PK = 'id_cotis';

    public const string TYPE_FEE = 'fee';
    public const string TYPE_DONATION = 'donation';

    public const int STATUS_NEVER = -1;
    public const int STATUS_UNKNOWN = 0;
    public const int STATUS_UPTODATE = 1;
    public const int STATUS_DUEFREE = 2;
    public const int STATUS_IMPENDING = 3;
    public const int STATUS_LATE = 4;
    public const int STATUS_OLD = 5;

    #[Column(name: 'id_cotis', insertable: false, updatable: false)]
    private int $id;
    #[Column(name: 'date_enreg')]
    private ?string $date = null;
    #[Column(name: 'id_adh')]
    private ?int $member = null;
    private ?int $orig_member = null;
    #[Column(name: 'id_type_cotis')]
    private ?ContributionsTypes $type = null;
    #[Column(name: 'montant_cotis')]
    private ?float $amount = null;
    #[Column(name: 'type_paiement_cotis')]
    private ?int $payment_type;
    private ?float $orig_amount = null;
    private ?string $info = null;
    private ?string $begin_date = null;
    private ?string $end_date = null;
    private ?Transaction $transaction = null;
    /** Identifier of the transaction contribution is part of, even when current user cannot load it */
    private ?int $transaction_id = null;
    private bool $is_cotis;
    private ?int $extension = null;
    /** @var array<int, PaymentType> */
    private array $ptypes_list;

    /** @var array<string> */
    protected array $errors = [];

    private bool $sendmail = false;
    private bool $checklogin = true;
    //known from the list the contribution belongs to
    private ?bool $has_schedule = null;
    private ?float $allocated = null;
    private ?string $member_name = null;

    /** @var string[] */
    protected array $forbidden_fields = ['is_cotis'];

    /** @var string[] */
    protected array $virtual_fields = [
        'duration',
        'model',
        'raw_date',
        'raw_begin_date',
        'raw_end_date',
    ];

    /**
     * Default constructor
     *
     * @param Db                                                          $zdb           Database
     * @param Login                                                       $login         Login instance
     * @param Preferences                                                 $preferences   Preferences instance
     * @param History                                                     $history       History instance
     * @param EventDispatcher                                             $emitter       Event dispatcher
     * @param AccessControl                                               $accessControl Access control
     * @param ObjectFactory                                               $factory       Objects factory
     * @param Currency                                                    $currency      Currency of the instance
     * @param null|int|array<string,mixed>|ArrayObject<string,int|string> $args          Either a ResultSet row to
     *                                                                                   load a specific contribution,
     *                                                                                   or a type id to just
     *                                                                                   instantiate object
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly History $history,
        private readonly EventDispatcher $emitter,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        private readonly Currency $currency,
        int|array|ArrayObject|null $args = null
    ) {
        $this->payment_type = $this->preferences->pref_default_paymenttype;

        $this
            ->setFields()
            ->withAddEvent()
            ->withEditEvent()
            ->withoutDeleteEvent()
            ->activateEvents();


        if (is_int($args)) {
            $this->load($args);
        } elseif (is_array($args)) {
            $this->loadFromArray($args);
        } elseif (is_object($args)) {
            $this->loadFromRS($args);
        }

        //loading from database already loaded dynamic fields
        if (!isset($this->dynamics)) {
            $this->loadDynamicFields();
        }
    }

    /**
     * Set fields, must populate $this->fields
     */
    protected function setFields(): self
    {
        $this->fields = [
            'id_cotis'            => [
                'label'    => _T('Contribution id'), //not a field in the form
                'propname' => 'id'
            ],
            Adherent::PK          => [
                'label'    => _T("Contributor:"),
                'propname' => 'member'
            ],
            ContributionsTypes::PK => [
                'label'    => _T("Contribution type:"),
                'propname' => 'type'
            ],
            'montant_cotis'       => [
                'label'    => _T("Amount:"),
                'propname' => 'amount'
            ],
            'type_paiement_cotis' => [
                'label'    => _T("Payment type:"),
                'propname' => 'payment_type'
            ],
            'info_cotis'          => [
                'label'    => _T("Comments:"),
                'propname' => 'info'
            ],
            'date_enreg'          => [
                'label'    => _T('Date'), //not a field in the form
                'propname' => 'date'
            ],
            'date_debut_cotis'    => [
                'label'    => _T("Date of contribution:"),
                'cotlabel' => _T("Start date of membership:"), //if contribution is a membership fee, label differs
                'propname' => 'begin_date'
            ],
            'date_fin_cotis'      => [
                'label'    => _T("End date of membership:"),
                'propname' => 'end_date'
            ],
            Transaction::PK       => [
                'label'    => _T('Transaction ID'), //not a field in the form
                'propname' => 'transaction'
            ],
            //this one is not really a field, but is required in some cases...
            //adding it here make more simple to check required fields
            'duree_mois_cotis'    => [
                'label'    => _T("Membership extension:"),
                'propname' => 'extension'
            ]
        ];

        return $this;
    }

    /**
     * Sets end contribution date
     *
     * Nothing to do without a contribution type, which check() reports as missing.
     *
     * @param ?DateTime $reference Date offered months are counted from, defaults to now
     */
    private function retrieveEndDate(?DateTime $reference = null): void
    {
        //without begin date (i.e. when it has not been posted), there is nothing to compute from
        if ($this->type === null || $this->begin_date === null) {
            return;
        }

        $now = $reference ?? new DateTime();
        $begin_date = new DateTime($this->begin_date);
        $original_begin_date = clone $begin_date;

        if ($this->type->extension > ContributionsTypes::DONATION_TYPE && $this->preferences->pref_beg_membership == '') {
            $dext = new DateInterval('P' . $this->type->extension . 'M');
            $end_date = $begin_date->add($dext);
        } elseif ($this->preferences->pref_beg_membership != '') {
            //case beginning of membership
            $next_begin_date = $this->getNextMembershipBeginDate($begin_date, $now);
            $end_date = clone $next_begin_date;
        } elseif ($this->hasMembershipExtension() && $this->preferences->pref_membership_ext != 0) {
            //case membership extension
            if ($this->extension == null) {
                $this->extension = $this->getMembershipExtension();
            }
            $dext = new DateInterval('P' . $this->extension . 'M');
            // Caution : the end_date to retrieve is the day before the next_begin_date.
            $next_begin_date = $begin_date->add($dext);
            $end_date = clone $next_begin_date;
        } else {
            throw new \RuntimeException(
                'Unable to define end date; none of pref_beg_membership nor pref_membership_ext are defined!'
            );
        }

        // Caution : the end_date to retrieve is the day before the next_begin_date.
        $end_date->sub(new DateInterval('P1D'));
        // Edge case: when begin_date is exactly 1 day before pref_beg_membership,
        // end_date would equal begin_date (a zero-duration membership). Advance by one year.
        if ($end_date <= $original_begin_date) {
            $end_date->add(new DateInterval('P1Y'));
        }
        $this->end_date = $end_date->format('Y-m-d');
    }

    /**
     * Get next membership begin date, according to pref_beg_membership and offered months
     *
     * @param DateTime $begin_date Contribution begin date
     * @param DateTime $now        Date offered months are counted from
     */
    private function getNextMembershipBeginDate(DateTime $begin_date, DateTime $now): DateTime
    {
        [$j, $m] = explode('/', (string)$this->preferences->pref_beg_membership);
        $next_begin_date = new DateTime($begin_date->format('Y') . '-' . $m . '-' . $j);
        while ($next_begin_date <= $begin_date) {
            $next_begin_date->add(new DateInterval('P1Y'));
        }

        if ($this->preferences->pref_membership_offermonths > 0) {
            //count days until next membership begin date
            $diff1 = (int)$now->diff($next_begin_date)->format('%a');

            //count days between next membership begin date and offered months
            $tdate = clone $next_begin_date;
            $tdate->sub(new DateInterval('P' . $this->preferences->pref_membership_offermonths . 'M'));
            $diff2 = (int)$next_begin_date->diff($tdate)->format('%a');

            //when number of days until next membership begin date is less than or equal to the offered months, it's free :)
            if ($diff1 <= $diff2) {
                $next_begin_date->add(new DateInterval('P1Y'));
            }
        }

        return $next_begin_date;
    }

    /**
     * Loads a contribution from its id
     *
     * @param int  $id    the identifier for the contribution to load
     * @param bool $quiet log at INFO level rather than ERROR when contribution
     *                    cannot be loaded (missing, or not allowed for current user)
     *
     * @return bool true if query succeed, false otherwise
     */
    public function load(int $id, bool $quiet = false): bool
    {
        if (!$this->login->isLogged() && $this->login->id == '') {
            Analog::log('Load contribution #' . $id . ': refused, no logged in user', Analog::INFO);
            return false;
        }

        try {
            $select = $this->zdb->select(self::TABLE, 'c');
            $select->join(
                ['a' => PREFIX_DB . Adherent::TABLE],
                'c.' . Adherent::PK . '=a.' . Adherent::PK,
                []
            );
            $groups = $this->getLoadableGroups();
            if ($groups === null) {
                $select->where->equalTo(self::PK, $id);
            } else {
                //restrict query on current member, their children, and members
                //of the groups contributions can be displayed, created or edited on
                $members = $select->where
                    ->nest()
                        ->equalTo('a.' . Adherent::PK, $this->login->id ?? 0)
                        ->or
                        ->equalTo('a.parent_id', $this->login->id ?? 0);
                if (count($groups) > 0) {
                    $members
                        ->or
                        ->in(
                            'c.' . Adherent::PK,
                            (new MembersScope($this->zdb, $this->login, $groups))->getGroupsMembersSelect()
                        );
                }
                $members
                    ->unnest()
                    ->and
                    ->equalTo('c.' . self::PK, $id);
            }

            $row = $this->zdb->execute($select)->current();
            if ($row !== null) {
                $this->loadFromRS($row);
                return true;
            } else {
                Analog::log(
                    'No contribution #' . $id . ' (user ' . $this->login->id . ')',
                    $quiet ? Analog::INFO : Analog::ERROR
                );
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred attempting to load contribution #' . $id);
            throw $e;
        }
    }


    /**
     * Groups current user can load contributions from
     *
     * @return ?array<int> Null when all contributions can be loaded
     */
    private function getLoadableGroups(): ?array
    {
        $groups = [];
        foreach (['contribution:read', 'contribution:create', 'contribution:edit', 'contribution:schedule'] as $permission) {
            $scope = $this->getGroupScope($permission, $this->login);
            if ($scope === null) {
                return null;
            }
            $groups = array_merge($groups, $scope);
        }
        return array_values(array_unique($groups));
    }
    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string, int|string> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $pk = self::PK;
        //list data belongs to the contribution loaded before
        $this->has_schedule = null;
        $this->allocated = null;
        $this->member_name = null;
        $this->id = (int)$r->$pk;
        $this->date = $r->date_enreg;
        $this->amount = (float)$r->montant_cotis;
        //save original amount, we need it for transactions parts calculations
        $this->orig_amount = (float)$r->montant_cotis;
        $this->payment_type = (int)$r->type_paiement_cotis;
        $this->info = $r->info_cotis;
        $this->begin_date = $r->date_debut_cotis;
        $end_date = $r->date_fin_cotis;
        //do not work with knows bad dates...
        //the one with BC comes from 0.63/pgsql demo... Why the hell a so
        //strange date? don't know :(
        if (
            $end_date !== '0000-00-00'
            && $end_date !== Db::UNSET_DATE
            && $end_date !== '0001-01-01 BC'
        ) {
            $this->end_date = $r->date_fin_cotis;
        }
        $adhpk = Adherent::PK;
        $this->member = (int)$r->$adhpk;
        //save original member, its deadline must be updated if contribution is moved to another one
        $this->orig_member = $this->member;

        $transpk = Transaction::PK;
        if ($r->$transpk != '') {
            $this->transaction_id = (int)$r->$transpk;
            //loading from constructor does not load dynamic fields twice
            $transaction = $this->newTransaction($this->transaction_id, quiet: true);
            //a transaction current user cannot load is not shown, and is kept as is on store
            $this->transaction = $transaction->id !== null ? $transaction : null;
        } else {
            $this->transaction_id = null;
            $this->transaction = null;
        }

        $this->setContributionType((int)$r->id_type_cotis);
        $this->loadDynamicFields();
    }

    /**
     * Are memberships extended by a number of months, rather than from a fixed date?
     *
     * The preference is an empty string when a fixed start date is set instead.
     */
    public function hasMembershipExtension(): bool
    {
        return $this->preferences->pref_membership_ext !== '';
    }

    /**
     * Get membership extension, in months; 0 when memberships start on a fixed date
     */
    private function getMembershipExtension(): int
    {
        $extension = $this->preferences->pref_membership_ext;
        return $extension === '' ? 0 : $extension;
    }

    /**
     * Build a scheduled payment
     */
    private function newScheduledPayment(): ScheduledPayment
    {
        return $this->factory->make(ScheduledPayment::class, ['login' => $this->login]);
    }

    /**
     * Build a transaction
     *
     * @param int  $id    Transaction identifier
     * @param bool $quiet See Transaction::load()
     */
    private function newTransaction(int $id, bool $quiet = false): Transaction
    {
        return $this->factory->make(
            Transaction::class,
            ['zdb' => $this->zdb, 'login' => $this->login, 'args' => $id, 'quiet' => $quiet]
        );
    }

    /**
     * Populate object from an array
     *
     * @param array<string,mixed> $args Instanciation arguments
     */
    private function loadFromArray(array $args): void
    {
        $this->date = date("Y-m-d");
        if (isset($args['adh']) && $args['adh'] != '') {
            $this->member = (int)$args['adh'];
        }
        if (isset($args['amount'])) {
            $this->amount = $args['amount'];
        }
        if (isset($args['trans'])) {
            $transaction = $this->newTransaction((int)$args['trans']);
            //a transaction current user cannot load is not attached
            if ($transaction->id !== null) {
                $this->transaction = $transaction;
                $this->transaction_id = $transaction->id;
                $this->member ??= $this->transaction->member;
                $this->amount = $this->transaction->getMissingAmount();
                $this->payment_type = $this->transaction->payment_type;
            }
        }
        $this->setContributionType((int)$args['type']);
        if (!$this->isFee()) {
            //for donations, begin date is current date
            $this->begin_date = $this->date;
        } else {
            if ($this->hasMembershipExtension()) {
                //calculate begin date for membership fee with membership extension
                $this->loadWithMembershipExt();
            } else {
                //calculate begin date for membership fee with beginning of membership date
                $this->loadWithEndofMembershipDate();
            }
            $this->retrieveEndDate();
        }
        if (isset($args['payment_type'])) {
            $this->setPaymentType((int)$args['payment_type']);
        }
    }

    /**
     * Contribution created with a membership extension
     */
    private function loadWithMembershipExt(): void
    {
        $this->begin_date = $this->date;
        $due_date = self::getDueDate($this->zdb, $this->member);
        if ($due_date != '') {
            //compare dates only, see loadWithEndofMembershipDate()
            $now = new DateTime();
            $now->setTime(0, 0);
            $due_date = new DateTime($due_date);
            if ($due_date < $now && !$this->continuesMembership($due_date, $now)) {
                // Member didn't renew on time
                $this->begin_date = $now->format('Y-m-d');
            } else {
                // Member is up to date, or renews late within the continuity months:
                // the new membership continues the previous one.
                // Caution : the next_begin_date is the day after the due_date.
                $next_begin_date = clone $due_date;
                $next_begin_date->add(new DateInterval('P1D'));
                $this->begin_date = $next_begin_date->format('Y-m-d');
            }
        }
    }

    /**
     * Does a late renewal still continue the previous membership?
     *
     * Continuity months are added calendar-wise, without overflowing into
     * the next month; a membership ending on the last day of a month
     * continues until the last day of a month: December 31st plus two months
     * is February 28th or 29th, not March 3rd.
     *
     * @param DateTime $due_date Current end of membership, already passed
     * @param DateTime $now      Today, at midnight
     */
    private function continuesMembership(DateTime $due_date, DateTime $now): bool
    {
        $months = (int)$this->preferences->pref_membership_continuity;
        if ($months <= 0) {
            return false;
        }
        $due = new DateTimeImmutable($due_date->format('Y-m-d'));
        $continuity_end = RelativeDate::addMonths($due, $months);
        if ($due->format('j') === $due->format('t')) {
            $continuity_end = $continuity_end->modify('last day of this month');
        }
        return $now <= $continuity_end;
    }

    /**
     * Contribution created with an en date of membership
     */
    private function loadWithEndofMembershipDate(): void
    {
        //compare dates only: due_date is stored without time, so $now must be
        //reset to midnight - otherwise, on the very last valid day of membership
        //(due_date === today), the member would be wrongly considered expired and
        //the next contribution would start one year in the past.
        $now = new DateTime();
        $now->setTime(0, 0);
        $due_date = self::getDueDate($this->zdb, $this->member);

        if ($due_date != '' && new DateTime($due_date) >= $now) {
            //member is still up to date: next contribution starts the day after
            //the current end of membership (continuous renewal).
            $next_begin_date = new DateTime($due_date);
            $next_begin_date->add(new DateInterval('P1D'));
        } else {
            //no current membership (new member or membership expired):
            //align begin date to the start of the current membership period,
            //that is the most recent membership begin date on or before now.
            $next_begin_date = $this->preferences->getMembershipPeriodStart($now)
                ?? throw new \RuntimeException('Beginning of membership date is not defined!');
        }
        $this->begin_date = $next_begin_date->format('Y-m-d');
    }

    /**
     * Check posted values validity
     *
     * @param array<string,mixed>                  $values   All values to check, basically the $_POST array
     *                                                       after sending the form
     * @param array<string,int>                    $required Array of required fields
     * @param array<string>                        $disabled Array of disabled fields
     * @param ?array<string,UploadedFileInterface> $files    Uploaded files, to check required files
     * @param bool                                 $quiet    Do not log errors as such, when values
     *                                                       already checked are checked again
     *
     * @return true|array<string>
     */
    public function check(
        array $values,
        array $required,
        array $disabled,
        ?array $files = null,
        bool $quiet = false
    ): bool|array {
        $this->errors = [];

        $fields = array_keys($this->fields);
        foreach ($fields as $key) {
            //first, let's sanitize values
            $key = strtolower($key);
            $value = $this->getPostedValue($key, $values);

            // if the field is enabled, check it
            if (!isset($disabled[$key])) {
                $this->checkField($key, $value, $values);
            }
        }

        //check end date
        if (
            !$this->hasMembershipExtension()
            && $this->isFee()
            && $this->endsBeforeBeginning()
        ) {
            $this->errors[] = _T("- The end date must be after the start date!");
        }

        // missing required fields?
        $this->checkRequired($required, $disabled);
        $this->checkTransactionAmount();
        $this->checkAmountDecimals();

        if ($this->isFee() && count($this->errors) == 0) {
            $overlap = $this->checkOverlap();
            if ($overlap !== true) {
                //method directly return error message
                $this->errors[] = $overlap;
            }
        }

        $this->dynamicsCheck(post: $values, required: $required, disabled: $disabled, files: $files);

        return $this->getCheckResult(
            quiet: $quiet,
            errors_log: 'Some errors has been threw attempting to edit/store a contribution',
            success_log: 'Contribution checked successfully.'
        );
    }

    /**
     * Check validity of a field, and fill up the contribution structure
     *
     * @param string              $key    Field name
     * @param mixed               $value  Value to check
     * @param array<string,mixed> $values All values to check
     */
    private function checkField(string $key, mixed $value, array $values): void
    {
        match ($key) {
            'date_enreg', 'date_debut_cotis', 'date_fin_cotis' => $this->checkDate($key, $value),
            Adherent::PK => $this->checkMember($value),
            ContributionsTypes::PK => $this->checkType($value),
            'montant_cotis' => $this->checkAmount($value),
            'type_paiement_cotis' => $this->checkPaymentType($value),
            'info_cotis' => $this->info = $value,
            Transaction::PK => $this->checkTransaction($value, $values),
            'duree_mois_cotis' => $this->checkDuration($value),
            default => null,
        };
    }

    /**
     * Check a date
     *
     * @param string $key   Field name
     * @param mixed  $value Value to check
     */
    private function checkDate(string $key, mixed $value): void
    {
        if ($value != '') {
            $this->setDate($key, $value);
        }
    }

    /**
     * Check member
     *
     * @param mixed $value Value to check
     */
    private function checkMember(mixed $value): void
    {
        if ($value == '') {
            return;
        }

        $member = $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => (int)$value, 'deps' => false]);
        if (
            $this->checklogin
            && !$this->isGrantedOnMemberGroups(
                !isset($this->id) ? 'contribution:create' : 'contribution:edit',
                $this->login,
                $member
            )
        ) {
            $this->errors[] = _T("- Please select a member from a group you manage.");
            unset($this->member);
        } else {
            $this->member = (int)$value;
        }
    }

    /**
     * Check contribution type
     *
     * @param mixed $value Value to check
     */
    private function checkType(mixed $value): void
    {
        if ($value != '') {
            $this->setContributionType((int)$value);
        }
    }

    /**
     * Check amount
     *
     * @param mixed $value Value to check
     */
    private function checkAmount(mixed $value): void
    {
        $value = $this->getPostedAmount($value);
        if (!empty($value) || $value === '0') {
            $this->amount = (float)$value;
        }
        if (!is_numeric($value) && $value !== '') {
            $this->errors[] = _T('Amount must be a positive number');
        }
    }

    /**
     * Check decimals of the amount, unless it is the stored one, or all that
     * remains of the transaction
     */
    private function checkAmountDecimals(): void
    {
        if ($this->amount === null) {
            return;
        }
        $error = $this->currency->checkDecimals($this->amount, $this->orig_amount);
        if ($error !== null && $this->transaction !== null && !$this->isHiddenTransactionPart()) {
            $missing = $this->transaction->getMissingAmount();
            $error = $this->currency->checkDecimals($this->amount, $missing, $missing + (float)$this->orig_amount);
        }
        if ($error !== null) {
            $this->errors[] = $error;
        }
    }

    /**
     * Check payment type
     *
     * @param mixed $value Value to check
     */
    private function checkPaymentType(mixed $value): void
    {
        if ($value != '') {
            $this->setPaymentType((int)$value);
        }
    }

    /**
     * Check transaction
     *
     * @param mixed               $value  Value to check
     * @param array<string,mixed> $values All values to check
     */
    private function checkTransaction(mixed $value, array $values): void
    {
        if ($value == '') {
            return;
        }

        if ($this->isHiddenTransactionPart()) {
            $this->checkHiddenTransaction($value);
            return;
        }

        $transaction = $this->newTransaction((int)$value);
        //attaching to another transaction is granted on that transaction;
        //a transaction that cannot be loaded is never attached
        if (
            $transaction->id === null
            || (
                $transaction->id !== $this->transaction?->id
                && !$transaction->canAttachAndDetach($this->login)
            )
        ) {
            Analog::log(
                'Trying to attach a contribution to transaction #' . $value
                    . ' without appropriate permissions',
                Analog::WARNING
            );
            $this->errors[] = _T("- You are not allowed to attach a contribution to this transaction!");
            return;
        }
        $this->transaction = $transaction;
        $this->transaction_id = $transaction->id;
        if (!isset($values['type_paiement_cotis']) && isset($this->transaction->payment_type)) {
            $this->payment_type = $this->transaction->payment_type;
        }
    }

    /**
     * Check transaction when current one is hidden from current user
     *
     * @param mixed $value Value to check
     */
    private function checkHiddenTransaction(mixed $value): void
    {
        if ((int)$value === $this->transaction_id) {
            //current transaction is hidden from current user: keep it as is
            return;
        }
        //current transaction is hidden from current user: it cannot be detached
        Analog::log(
            'Trying to detach a contribution from hidden transaction #' . $this->transaction_id,
            Analog::WARNING
        );
        $this->errors[] = _T("- You are not allowed to attach a contribution to this transaction!");
    }

    /**
     * Check duration
     *
     * @param mixed $value Value to check
     */
    private function checkDuration(mixed $value): void
    {
        $prop = $this->fields['duree_mois_cotis']['propname'];
        if (!$this->hasMembershipExtension() || $value == '') {
            return;
        }

        if (!$this->isPositiveNumber($value)) {
            $this->errors[] = _T("- The duration must be a positive integer!");
        } else {
            $this->$prop = (int)$value;
            $this->retrieveEndDate();
        }
    }

    /**
     * Check required fields are not empty
     *
     * @param array<string,int> $required Array of required fields
     * @param array<string>     $disabled Array of disabled fields
     */
    private function checkRequired(array $required, array $disabled): void
    {
        foreach ($required as $key => $val) {
            if ($val == 0) {
                continue;
            }
            $prop = $this->fields[$key]['propname'];

            if (!isset($disabled[$key]) && (!isset($this->$prop) || $this->$prop == '')) {
                $this->errors[] = $this->mandatoryFieldError($this->getFieldLabel($key), $key);
            }
        }
    }

    /**
     * Check amount against transaction
     */
    private function checkTransactionAmount(): void
    {
        if ($this->isHiddenTransactionPart()) {
            //transaction cannot be loaded: its balance must not be disclosed, amount cannot change
            if ($this->amount !== null && $this->amount != $this->orig_amount) {
                $this->errors[] = _T("- You are not allowed to change the amount of a contribution attached to a transaction you cannot access!");
            }
        } elseif ($this->transaction != null && $this->amount != null) {
            $missing = $this->transaction->getMissingAmount();
            //calculate new missing amount
            $missing = $missing + $this->orig_amount - $this->amount;
            //rounded, since subtracting floats is not exact
            if (round($missing, 2) < 0) {
                $this->errors[] = _T("- Sum of all contributions exceed corresponding transaction amount.");
            }
        }
    }

    /**
     * Check that membership fees does not overlap
     *
     * @return true|string True if all is ok, error message if overlap
     */
    public function checkOverlap(): true|string
    {
        try {
            $select = $this->zdb->select(self::TABLE, 'c');
            //@phpstan-ignore property.notFound ("Access to an undefined property Laminas\Db\Sql\Where::$where" which exists)
            $select->columns(
                ['date_debut_cotis', 'date_fin_cotis']
            )->join(
                ['ct' => PREFIX_DB . ContributionsTypes::TABLE],
                'c.' . ContributionsTypes::PK . '=ct.' . ContributionsTypes::PK,
                []
            )->where([Adherent::PK => $this->member])
                ->where->notEqualTo('cotis_extension', ContributionsTypes::DONATION_TYPE)
                //periods overlap when each one begins before the other ends
                ->where->lessThanOrEqualTo('date_debut_cotis', $this->end_date)
                ->greaterThanOrEqualTo('date_fin_cotis', $this->begin_date);

            if (isset($this->id)) {
                $select->where->notEqualTo(self::PK, $this->id);
            }

            $results = $this->zdb->execute($select);
            foreach ($results as $result) {
                $d_begin = new DateTime($result->date_debut_cotis);
                $d_end = new DateTime($result->date_fin_cotis);

                if ($d_begin->format('m-d') == $d_end->format('m-d') && $result->date_fin_cotis == $this->begin_date) {
                    //see https://bugs.galette.eu/issues/1762
                    continue;
                }

                return _T("- Membership period overlaps period starting at ")
                    . $d_begin->format(__("Y-m-d"));
            }
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred checking overlapping fee.');
            throw $e;
        }
    }

    /**
     * Store the contribution
     */
    public function store(): bool
    {
        if (count($this->errors) > 0) {
            throw new \RuntimeException(
                'Existing errors prevents storing contribution: '
                . print_r($this->errors, return: true)
            );
        }

        try {
            $this->zdb->beginTransaction();
            $values = $this->getStoreValues();

            if (!isset($this->id)) {
                //we're inserting a new contribution
                $event = $this->insertContribution($values);
            } else {
                //we're editing an existing contribution
                $event = $this->updateContribution($values);
            }
            //update deadline
            if ($this->isFee()) {
                $this->updateDeadlines();
            }

            //dynamic fields
            $this->dynamicsStore(transaction: true);

            $this->zdb->commit();
            $this->orig_amount = $this->amount;
            $this->orig_member = $this->member;

            //send event at the end of process, once all has been stored
            if ($this->areEventsEnabled() && $event !== null) {
                $this->emitter->dispatch(new GaletteEvent($event, $this));
            }

            return true;
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            throw $e;
        }
    }

    /**
     * Get values to store
     *
     * @return array<string, mixed>
     */
    private function getStoreValues(): array
    {
        $values = [];
        $fields = self::getDbFields($this->zdb);
        foreach ($fields as $field) {
            $prop = $this->fields[$field]['propname'];
            if (!isset($this->$prop)) {
                continue;
            }
            $values[$field] = match ($field) {
                ContributionsTypes::PK, Transaction::PK => $this->$prop->id,
                default => $this->$prop,
            };
        }

        //no end date for donation
        if (!$this->isFee()) {
            $values['date_fin_cotis'] = new Expression('NULL');
        }

        return $values;
    }

    /**
     * Insert a new contribution
     *
     * @param array<string, mixed> $values Values to store
     *
     * @return ?string Event name
     */
    private function insertContribution(array $values): ?string
    {
        unset($values[self::PK]);

        $insert = $this->zdb->insert(self::TABLE);
        $insert->values($values);
        $add = $this->zdb->execute($insert);

        if ($add->count() > 0) {
            $this->id = $this->zdb->getLastGeneratedValue($this);

            // logging
            $this->history->add(
                _T("Contribution added"),
                Adherent::getSName($this->zdb, $this->member ?? throw new \LogicException('Stored contribution has no member'))
            );
            return $this->getAddEventName();
        }

        $this->history->add(_T("Fail to add new contribution."));
        throw new \Exception(
            'An error occurred inserting new contribution!'
        );
    }

    /**
     * Update an existing contribution
     *
     * @param array<string, mixed> $values Values to store
     *
     * @return ?string Event name
     */
    private function updateContribution(array $values): ?string
    {
        $update = $this->zdb->update(self::TABLE);
        $update->set($values)->where([self::PK => $this->id]);
        $edit = $this->zdb->execute($update);

        //edit == 0 does not mean there were an error, but that there
        //were nothing to change
        if ($edit->count() > 0) {
            $this->history->add(
                _T("Contribution updated"),
                Adherent::getSName($this->zdb, $this->member ?? throw new \LogicException('Stored contribution has no member'))
            );
        }

        return $this->getEditEventName();
    }

    /**
     * Update deadline of the member, and of the previous one if contribution has been moved
     */
    private function updateDeadlines(): void
    {
        $this->updateDeadline($this->member);
        if ($this->orig_member !== null && $this->orig_member !== $this->member) {
            //contribution has been moved from another member
            $this->updateDeadline($this->orig_member);
        }
    }

    /**
     * Update member deadline
     *
     * @param ?int $member_id Member ID
     */
    private function updateDeadline(?int $member_id): bool
    {
        try {
            $due_date = self::getDueDate($this->zdb, $member_id);

            $due_date_update = $due_date != '' ? $due_date : new Expression('NULL');

            $update = $this->zdb->update(Adherent::TABLE);
            $update->set(
                ['date_echeance' => $due_date_update]
            )->where(
                [Adherent::PK => $member_id]
            );
            $this->zdb->execute($update);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred updating member ' . $member_id . '\'s deadline');
            throw $e;
        }
    }

    /**
     * Remove contribution from database
     *
     * @param bool $transaction Activate transaction mode (defaults to true)
     */
    public function remove(bool $transaction = true): bool
    {
        try {
            if ($transaction) {
                $this->zdb->beginTransaction();
            }

            $delete = $this->zdb->delete(self::TABLE);
            $delete->where([self::PK => $this->id]);
            $del = $this->zdb->execute($delete);
            if ($del->count() > 0) {
                $this->updateDeadline($this->member);
                $this->dynamicsRemove(transaction: true);
            } else {
                Analog::log(
                    'Contribution has not been removed!',
                    Analog::WARNING
                );
                return false;
            }
            if ($transaction) {
                $this->zdb->commit();
            }
            $this->emitter->dispatch(new GaletteEvent('contribution.remove', $this));
            return true;
        } catch (Throwable $e) {
            if ($transaction) {
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred trying to remove contribution #' . $this->id);
            throw $e;
        }
    }

    /**
     * Get field label
     *
     * @param string $field Field name
     * @param string $entry Array entry to use (defaults to "label")
     */
    public function getFieldLabel(string $field, string $entry = 'label'): string
    {
        if ($field == 'date_debut_cotis' && !empty($this->is_cotis) && $this->isFee()) {
            $entry = 'cotlabel';
        }
        return $this->trait_getFieldLabel($field, $entry);
    }

    /**
     * Retrieve fields from database
     *
     * @param Db $zdb Database instance
     *
     * @return array<string>
     */
    public static function getDbFields(Db $zdb): array
    {
        $columns = $zdb->getColumns(self::TABLE);
        $fields = [];
        foreach ($columns as $col) {
            $fields[] = $col->getName();
        }
        return $fields;
    }

    /**
     * Get the relevant CSS class for current contribution
     *
     * @return string current contribution row class
     */
    public function getRowClass(): string
    {
        return ($this->end_date != $this->begin_date && $this->is_cotis)
            ? 'cotis-normal' : 'cotis-give';
    }

    /**
     * Retrieve member due date
     *
     * @param Db   $zdb       Database instance
     * @param ?int $member_id Member identifier
     */
    public static function getDueDate(Db $zdb, ?int $member_id): ?string
    {
        if (!$member_id) {
            return '';
        }
        try {
            $select = $zdb->select(self::TABLE, 'c');
            $select->columns(
                [
                    'max_date' => new Expression('MAX(date_fin_cotis)')
                ]
            )->join(
                ['ct' => PREFIX_DB . ContributionsTypes::TABLE],
                'c.' . ContributionsTypes::PK . '=ct.' . ContributionsTypes::PK,
                []
            )->where(
                [Adherent::PK => $member_id]
            )
            ->where->notEqualTo('cotis_extension', ContributionsTypes::DONATION_TYPE);

            $result = $zdb->executeRow($select);
            $due_date = $result->max_date;

            //avoid bad dates in postgres and bad mysql return from zenddb
            if ($due_date == '0001-01-01 BC' || $due_date == Db::UNSET_DATE) {
                $due_date = '';
            }
            return $due_date;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred trying to retrieve member\'s due date');
            throw $e;
        }
    }

    /**
     * Detach a contribution from a transaction
     *
     * @param int $trans_id Transaction identifier
     */
    public function unsetTransactionPart(int $trans_id): bool
    {
        try {
            //first, we check if contribution is part of transaction
            $c = $this->factory->make(
                self::class,
                ['zdb' => $this->zdb, 'login' => $this->login, 'args' => $this->id]
            );
            if ($c->isTransactionPartOf($trans_id)) {
                $update = $this->zdb->update(self::TABLE);
                $update->set(
                    [Transaction::PK => null]
                )->where(
                    [self::PK => $this->id]
                );
                $this->zdb->execute($update);
                return true;
            } else {
                Analog::log(
                    'Contribution #' . $this->id
                    . ' is not actually part of transaction #' . $trans_id,
                    Analog::WARNING
                );
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Unable to detach contribution #' . $this->id . ' to transaction #' . $trans_id
            );
            throw $e;
        }
    }

    /**
     * Set a contribution as a transaction part
     *
     * @param int $trans_id Transaction identifier
     */
    public function setTransactionPart(int $trans_id): bool
    {
        try {
            $update = $this->zdb->update(self::TABLE);
            $update->set(
                [Transaction::PK => $trans_id]
            )->where([self::PK => $this->id]);

            $this->zdb->execute($update);
            return true;
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Unable to attach contribution #' . $this->id . ' to transaction #' . $trans_id
            );
            throw $e;
        }
    }

    /**
     * Is current contribution a membership fee
     */
    public function isFee(): bool
    {
        return $this->is_cotis ?? false;
    }

    /**
     * Does the end date not come after the begin date?
     *
     * Missing dates are left to the required fields checks.
     */
    private function endsBeforeBeginning(): bool
    {
        if ($this->begin_date === null || $this->end_date === null) {
            return false;
        }

        return new DateTime($this->end_date) <= new DateTime($this->begin_date);
    }

    /**
     * Get duration of the contribution, in months
     *
     * @return int|'' Empty while its type or its begin date are not known
     */
    private function getDuration(): int|string
    {
        if (!isset($this->is_cotis) || $this->begin_date === null) {
            return '';
        }

        // Caution : the end_date stored is actually the due date.
        // Adding a day to compute the next_begin_date is required
        // to return the right number of months.
        $next_begin_date = new DateTime($this->end_date ?? $this->begin_date);
        $next_begin_date->add(new DateInterval('P1D'));
        $begin_date = new DateTime($this->begin_date);
        $diff = $next_begin_date->diff($begin_date);
        return (int)$diff->format('%y') * 12 + (int)$diff->format('%m');
    }

    /**
     * Is current contribution part of specified transaction
     *
     * @param int $id Transaction identifier
     */
    public function isTransactionPartOf(int $id): bool
    {
        return $this->transaction !== null && $id == $this->transaction->id;
    }

    /**
     * Is current contribution part of transaction
     *
     * @phpstan-assert-if-true !null $this->transaction
     */
    public function isTransactionPart(): bool
    {
        return $this->transaction !== null;
    }

    /**
     * Get identifier of the transaction contribution is part of
     *
     * Set even when current user cannot load that transaction.
     */
    public function getTransactionId(): ?int
    {
        return $this->transaction_id;
    }

    /**
     * Is current contribution part of a transaction current user cannot load
     *
     * Only the link can be shown, never any detail of the transaction.
     */
    public function isHiddenTransactionPart(): bool
    {
        return $this->transaction === null && $this->transaction_id !== null;
    }

    /**
     * Execute post contribution script
     *
     * @param ExternalScript       $es     External script to execute
     * @param ?array<string,mixed> $extra  Extra information on contribution
     *                                     Defaults to null
     * @param ?array<string,mixed> $pextra Extra information on payment
     *                                     Defaults to null
     *
     * @return string|bool Script return value on success, values and script output on fail
     *
     * @deprecated 1.4.0 Webhooks replace the post contribution script, removed in 1.5
     */
    public function executePostScript(
        ExternalScript $es,
        ?array $extra = null,
        ?array $pextra = null
    ): string|bool {
        $payment = [
            'id'    => $this->getPaymentTypeId(),
            'type'  => $this->getPaymentType()
        ];

        if ($pextra !== null) {
            $payment = array_merge($payment, $pextra);
        }

        if (!file_exists(GALETTE_CACHE_DIR . '/pdf_contribs')) {
            @mkdir(GALETTE_CACHE_DIR . '/pdf_contribs');
        }

        $voucher_path = null;
        if (isset($this->id)) {
            $voucher = $this->factory->make(PdfContribution::class, ['contrib' => $this]);
            $voucher->store(GALETTE_CACHE_DIR . '/pdf_contribs');
            $voucher_path = $voucher->getPath();
        }

        $type = $this->type ?? throw new \LogicException('Contribution type has not been set');
        $contrib = [
            'id'        => $this->id,
            'date'      => $this->date,
            'type'      => $this->getRawType(),
            'amount'    => $this->amount,
            'voucher'   => $voucher_path,
            'category'  => [
                'id'    => $type->id,
                'label' => $type->libelle
            ],
            'payment'   => $payment
        ];

        if ($this->member !== null) {
            $m = $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => (int)$this->member]);
            $member = [
                'id'            => (int)$this->member,
                'name'          => $m->sfullname,
                'email'         => $m->email,
                'organization'  => ($m->isCompany() ? 1 : 0),
                'status'        => [
                    'id'    => $m->status,
                    'label' => $m->sstatus
                ],
                'country'       => $m->country
            ];

            if ($m->isCompany()) {
                $member['organization_name'] = $m->company_name;
            }

            $contrib['member'] = $member;
        }

        $contrib['auth_token'] = defined('SCRIPT_AUTH_TOKEN') ? SCRIPT_AUTH_TOKEN : '';

        if ($extra !== null) {
            $contrib = array_merge($contrib, $extra);
        }

        $res = $es->send($contrib);

        if ($res !== true) {
            Analog::log(
                'An error occurred calling post contribution '
                . "script:\n" . $es->getOutput(),
                Analog::ERROR
            );
            $res = _T("Contribution information") . "\n";
            $res .= print_r($contrib, return: true);
            $res .= "\n\n" . _T("Script output") . "\n";
            $res .= $es->getOutput();
        }

        return $res;
    }
    /**
     * Get raw contribution type
     */
    public function getRawType(): string
    {
        if ($this->isFee()) {
            return 'membership';
        } else {
            return 'donation';
        }
    }

    /**
     * Get contribution type label
     */
    public function getTypeLabel(): string
    {
        if ($this->isFee()) {
            return _T("Membership fee");
        } else {
            return _T("Donation");
        }
    }

    /**
     * Get payment type id
     */
    public function getPaymentTypeId(): int
    {
        if ($this->payment_type === null) {
            return 0;
        }

        $ptype = new PaymentType($this->zdb, $this->payment_type);
        return $ptype->id;
    }

    /**
     * Get payment type label
     *
     * @param bool $translated Translated label (default) or original one
     */
    public function getPaymentType(bool $translated = true): string
    {
        if ($this->payment_type === null) {
            return '-';
        }

        $ptype = new PaymentType($this->zdb, $this->payment_type);
        return $ptype->getName(translated: $translated);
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
        if (in_array($name, $this->forbidden_fields)) {
            Analog::log(
                "Call to __get for '$name' is forbidden!",
                Analog::WARNING
            );

            return match ($name) {
                'is_cotis' => $this->isFee(),
                default => throw new \RuntimeException("Call to __get for '$name' is forbidden!"),
            };
        }

        if (
            !property_exists($this, $name)
            && !in_array($name, $this->virtual_fields)
        ) {
            Analog::log(
                "Unknown property '$name'",
                Analog::WARNING
            );
            return null;
        }

        return match ($name) {
            'raw_date', 'raw_begin_date', 'raw_end_date' => $this->getDate(substr($name, 4), formatted: false),
            'date', 'begin_date', 'end_date' => $this->getDate($name),
            'duration' => $this->getDuration(),
            'model' => $this->getPdfModel(),
            'fields' => $this->fields,
            default => $this->getPropertyValue($name),
        };
    }

    /**
     * Get PDF model to use for contribution, if its kind is known
     */
    private function getPdfModel(): ?int
    {
        if (!isset($this->is_cotis)) {
            return null;
        }
        return ($this->isFee())
            ? PdfModel::INVOICE_MODEL : PdfModel::RECEIPT_MODEL;
    }

    /**
     * Get a property value, null if not set
     *
     * @param string $name Property name
     */
    private function getPropertyValue(string $name): mixed
    {
        if (!property_exists($this, $name)) {
            throw new \LogicException("Property '" . static::class . "::$name' does not exist!");
        }
        return $this->$name ?? null;
    }

    /**
     * Global setter method
     *
     * @param string $name  name of the property we want to assign a value to
     * @param mixed  $value a relevant value for the property
     */
    public function __set(string $name, mixed $value): void
    {
        $forbidden = ['fields', 'is_cotis', 'end_date'];

        if (in_array($name, $forbidden)) {
            return;
        }

        switch ($name) {
            case 'transaction':
                $this->setTransactionFromId($value);
                break;
            case 'type':
                $this->setContributionType($value);
                break;
            case 'begin_date':
                $this->setDate($name, $value);
                break;
            case 'amount':
                $this->setAmount($value);
                break;
            case 'member':
                if (is_int($value)) {
                    //set type
                    $this->$name = $value;
                }
                break;
            case 'payment_type':
                $this->setPaymentType((int)$value);
                break;
            default:
                Analog::log(
                    '[' . static::class . ']: Trying to set an unknown property ('
                    . $name . ')',
                    Analog::WARNING
                );
                break;
        }
    }

    /**
     * Attach a transaction from its identifier
     *
     * @param mixed $value Transaction identifier
     */
    private function setTransactionFromId(mixed $value): void
    {
        if (!is_int($value)) {
            Analog::log(
                'Trying to set a transaction from an id that is not an integer.',
                Analog::WARNING
            );
            return;
        }

        $transaction = $this->newTransaction($value);
        //a transaction current user cannot load is not attached
        if ($transaction->id !== null) {
            $this->transaction = $transaction;
            $this->transaction_id = $transaction->id;
        }
    }

    /**
     * Set amount, if it is a positive number
     *
     * @param mixed $value Amount
     */
    private function setAmount(mixed $value): void
    {
        if (is_numeric($value) && $value > 0) {
            $this->amount = (float)$value;
        } else {
            Analog::log(
                'Trying to set an amount with a non numeric value, '
                . 'or with a zero value',
                Analog::WARNING
            );
        }
    }

    /**
     * Flag creation mail sending
     *
     * @param bool $send True (default) to send creation email
     */
    public function setSendmail(bool $send = true): self
    {
        $this->sendmail = $send;
        return $this;
    }

    /**
     * Should we send administrative emails to member?
     */
    public function sendEMail(): bool
    {
        return $this->sendmail;
    }

    /**
     * Handle files (dynamics files)
     *
     * @param array<UploadedFileInterface> $files Files sent
     *
     * @return array<string>|true
     */
    public function handleFiles(array $files): bool|array
    {
        $this->errors = [];

        $this->dynamicsFiles($files);

        if (count($this->errors) > 0) {
            Analog::log(
                'Some errors has been threw attempting to edit/store a contribution files' . "\n"
                . print_r($this->errors, return: true),
                Analog::ERROR
            );
            return $this->errors;
        } else {
            return true;
        }
    }

    /**
     * Get required fields list
     *
     * @return array<string, int>
     */
    public function getRequired(): array
    {
        return [
            'id_type_cotis'     => 1,
            'id_adh'            => 1,
            'date_enreg'        => 1,
            'date_debut_cotis'  => 1,
            'date_fin_cotis'    => $this->isFee() ? 1 : 0,
            'montant_cotis'     => $this->isFee() ? 1 : 0
        ];
    }

    /**
     * Can current logged-in user create a contribution?
     *
     * @param Login $login Login instance
     */
    public function canCreate(Login $login): bool
    {
        return $this->isGranted('contribution:create', $login);
    }

    /**
     * Can current logged-in user display contribution?
     *
     * @param Login $login Login instance
     */
    public function canShow(Login $login): bool
    {
        return $this->isGranted('contribution:read', $login);
    }

    /**
     * Can current logged-in user edit a contribution?
     *
     * @param Login $login Login instance
     */
    public function canEdit(Login $login): bool
    {
        return $this->isGranted('contribution:edit', $login);
    }

    /**
     * Can current logged-in user delete a contribution?
     *
     * @param Login $login Login instance
     */
    public function canDelete(Login $login): bool
    {
        return $this->isGranted('contribution:delete', $login);
    }

    /**
     * Can current logged-in user manage contribution scheduled payments?
     *
     * @param Login $login Login instance
     */
    public function canSchedule(Login $login): bool
    {
        return $this->isGranted('contribution:schedule', $login);
    }

    /**
     * Set contribution type and determine if it is a contribution or a donation
     *
     * @param int $type Type
     */
    public function setContributionType(int $type): self
    {
        //set type
        $this->type = new ContributionsTypes($this->zdb, $type);
        //set is_cotis according to type
        $this->is_cotis = $this->type->extension != ContributionsTypes::DONATION_TYPE;

        return $this;
    }

    /**
     * Get prefix for events
     */
    protected function getEventsPrefix(): string
    {
        return 'contribution';
    }

    /**
     * Does contribution have attached scheduled payment?
     *
     * @throws Throwable
     */
    public function hasSchedule(): bool
    {
        //a schedule may be added later: only rely on what the list knew
        return $this->has_schedule ?? $this->newScheduledPayment()->isContributionHandled($this->id ?? 0);
    }

    /**
     * Get member name
     */
    public function getMemberName(): string
    {
        if ($this->member === null) {
            return '';
        }
        return $this->member_name ?? Adherent::getSName($this->zdb, $this->member);
    }

    /**
     * Set what a list already knows about the contribution
     *
     * @param bool   $has_schedule Whether a scheduled payment handles the contribution
     * @param float  $allocated    Amount allocated by scheduled payments
     * @param string $member_name  Member name
     */
    public function setListData(bool $has_schedule, float $allocated, string $member_name): self
    {
        $this->has_schedule = $has_schedule;
        $this->allocated = $allocated;
        $this->member_name = $member_name;
        return $this;
    }

    /**
     * Is schedule fully allocated
     *
     * @throws Throwable
     */
    public function isScheduleFullyAllocated(): bool
    {
        if ($this->allocated !== null) {
            return $this->allocated >= $this->amount;
        }
        $schedule = $this->newScheduledPayment();
        return $schedule->isFullyAllocated($this);
    }

    /**
     * Set (and check) payment type
     *
     * @param int $value Payment type to set
     *
     * @throws Throwable
     */
    public function setPaymentType(int $value): void
    {
        if (!isset($this->ptypes_list)) {
            $ptypes = new PaymentTypes(
                $this->zdb,
                $this->preferences,
                $this->login
            );
            $this->ptypes_list = $ptypes->getList();
        }
        if (isset($this->ptypes_list[$value])) {
            //a listed contribution may be outdated: ask the database
            if (
                isset($this->id)
                && $this->payment_type != $value
                && $this->newScheduledPayment()->isContributionHandled($this->id)
            ) {
                $this->errors[] = _T("Cannot change payment type if there is an attached scheduled payment");
            } else {
                $this->payment_type = $value;
            }
        } else {
            Analog::log(
                'Unknown payment type ' . $value,
                Analog::WARNING
            );
            $this->errors[] = _T("- Unknown payment type");
        }
    }

    /**
     * Set begin date, and get the end date of a membership fee from it
     *
     * For contributions built without a form, which posts both dates.
     * A date that cannot be read is left to check().
     *
     * @param string $value Begin date
     */
    public function setBeginDate(string $value): self
    {
        $errors = count($this->errors);
        $this->setDate('date_debut_cotis', $value);
        if (count($this->errors) === $errors && $this->isFee()) {
            //offered months depend on when the membership begins, not on when it is recorded
            $this->retrieveEndDate(new DateTime($this->begin_date ?? throw new \LogicException('Begin date has not been set')));
        }

        return $this;
    }

    /**
     * Disable login on checks
     */
    public function setNoCheckLogin(): self
    {
        $this->checklogin = false;
        return $this;
    }

    /**
     * Get login dynamic fields are checked against
     */
    private function getDynamicsLogin(): Login
    {
        return $this->login;
    }

    /**
     * Get preferences uploaded files are checked against
     */
    private function getDynamicsPreferences(): Preferences
    {
        return $this->preferences;
    }

    /**
     * Get access control service
     */
    protected function getAccessControl(): AccessControl
    {
        return $this->accessControl;
    }
}
