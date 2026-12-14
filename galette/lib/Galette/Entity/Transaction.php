<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Galette\Access\AccessControl;
use Galette\Access\MembersScope;
use Galette\Events\GaletteEvent;
use Galette\Interfaces\AccessManagementInterface;
use Galette\Interfaces\DynamicsInterface;
use Galette\Repository\PaymentTypes;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Sql\Expression;
use Galette\Repository\Contributions;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Features\AccessControlled;
use Galette\Features\Dynamics;
use Galette\Helpers\EntityHelper;
use League\Event\EventDispatcher;

/**
 * Transaction class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?int    $id
 * @property string  $date
 * @property ?float  $amount
 * @property ?string $description
 * @property ?int    $member
 * @property ?int    $payment_type
 */
class Transaction implements AccessManagementInterface, DynamicsInterface
{
    use AccessControlled;
    use Dynamics;
    use EntityHelper;

    public const string TABLE = 'transactions';
    public const string PK = 'trans_id';

    private int $id;
    private string $date;
    private float $amount;
    private ?string $description = null;
    private ?int $member = null;
    private ?int $payment_type = null;
    //known from the list the transaction belongs to
    private ?float $dispatched = null;
    private ?string $member_name = null;

    /** @var array<string> */
    protected array $errors;
    /** @var string[] */
    protected array $forbidden_fields = [];

    /**
     * Default constructor
     *
     * @param Db                                       $zdb           Database instance
     * @param Login                                    $login         Login instance
     * @param Preferences                              $preferences   Preferences instance
     * @param EventDispatcher                          $emitter       Event dispatcher
     * @param AccessControl                            $accessControl Access control
     * @param ObjectFactory                            $factory       Objects factory
     * @param null|int|ArrayObject<string, int|string> $args          Either a ResultSet row or its id for to load
     *                                                                a specific transaction, or null to just
     *                                                                instantiate object
     * @param bool                                     $quiet         See load()
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly EventDispatcher $emitter,
        private readonly AccessControl $accessControl,
        private readonly ObjectFactory $factory,
        ArrayObject|int|null $args = null,
        bool $quiet = false
    ) {
        $this->setFields();

        if ($args === null || is_int($args)) {
            $this->date = date("Y-m-d");

            if (is_int($args) && $args > 0) {
                $this->load($args, $quiet);
            }
        } elseif ($args instanceof ArrayObject) {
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
            self::PK            => [
                'label'    => null, //not a field in the form
                'propname' => 'id'
            ],
            'trans_date'          => [
                'label'    => _T("Date:"), //not a field in the form
                'propname' => 'date'
            ],
            'trans_amount'       => [
                'label'    => _T("Amount:"),
                'propname' => 'amount'
            ],
            'trans_desc'          => [
                'label'    => _T("Description:"),
                'propname' => 'description'
            ],
            Adherent::PK          => [
                'label'    => _T("Originator:"),
                'propname' => 'member'
            ],
            'type_paiement_trans' => [
                'label'    => _T("Payment type:"),
                'propname' => 'payment_type'
            ]
        ];
        return $this;
    }

    /**
     * Loads a transaction from its id
     *
     * @param int  $id    the identifier for the transaction to load
     * @param bool $quiet log at INFO level rather than ERROR when transaction
     *                    cannot be loaded (missing, or not allowed for current user)
     *
     * @return bool true if query succeed, false otherwise
     */
    public function load(int $id, bool $quiet = false): bool
    {
        if (!$this->login->isLogged()) {
            Analog::log(
                'Non-logged-in users cannot load transaction id `' . $id . '`',
                $quiet ? Analog::INFO : Analog::ERROR
            );
            return false;
        }

        try {
            $select = $this->zdb->select(self::TABLE, 't');
            $select->where([self::PK => $id]);
            $select->join(
                ['a' => PREFIX_DB . Adherent::TABLE],
                't.' . Adherent::PK . '=a.' . Adherent::PK,
                []
            );

            $groups = $this->getLoadableGroups();
            if ($groups === null) {
                $select->where->equalTo(self::PK, $id);
            } else {
                //restrict query on current member, their children, and members
                //of the groups transactions can be displayed, attached or edited on
                $members = $select->where
                    ->nest()
                        ->equalTo('a.' . Adherent::PK, $this->login->id ?? 0)
                        ->or
                        ->equalTo('a.parent_id', $this->login->id ?? 0);
                if (count($groups) > 0) {
                    $members
                        ->or
                        ->in(
                            't.' . Adherent::PK,
                            (new MembersScope($this->zdb, $this->login, $groups))->getGroupsMembersSelect()
                        );
                }
                $members
                    ->unnest()
                    ->and
                    ->equalTo('t.' . self::PK, $id);
            }

            $results = $this->zdb->execute($select);
            if ($results->count() > 0) {
                /** @var ArrayObject<string, int|string> $result */
                $result = $results->current();
                $this->loadFromRS($result);
                return true;
            } else {
                Analog::log(
                    'No transaction #' . $id . ' (user ' . $this->login->id . ')',
                    $quiet ? Analog::INFO : Analog::ERROR
                );
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred attempting to load transaction #' . $id);
            throw $e;
        }
    }

    /**
     * Groups current user can load transactions from
     *
     * @return ?array<int> Null when all transactions can be loaded
     */
    private function getLoadableGroups(): ?array
    {
        $groups = [];
        foreach (['transaction:read', 'transaction:attach', 'transaction:edit'] as $permission) {
            $scope = $this->getGroupScope($permission, $this->login);
            if ($scope === null) {
                return null;
            }
            $groups = array_merge($groups, $scope);
        }
        return array_values(array_unique($groups));
    }

    /**
     * Remove transaction (and all associated contributions) from database
     *
     * @param History $hist        History
     * @param bool    $transaction Activate transaction mode (defaults to true)
     */
    public function remove(History $hist, bool $transaction = true): bool
    {
        try {
            if ($transaction) {
                $this->zdb->beginTransaction();
            }

            //remove associated contributions if needed
            //a listed transaction may be outdated: ask the database
            if ($this->queryDispatchedAmount() > 0) {
                $c = $this->factory->make(Contributions::class, ['login' => $this->login]);
                $clist = $c->getListFromTransaction($this->id);
                $cids = [];
                foreach ($clist as $cid) {
                    $cids[] = $cid->id;
                }
                $c->remove($cids, $hist, transaction: false);
            }

            //remove transaction itself
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where([self::PK => $this->id]);
            $del = $this->zdb->execute($delete);
            if ($del->count() > 0) {
                $this->dynamicsRemove(transaction: true);
            } else {
                Analog::log(
                    'Transaction has not been removed!',
                    Analog::WARNING
                );
                return false;
            }

            if ($transaction) {
                $this->zdb->commit();
            }

            $this->emitter->dispatch(new GaletteEvent('transaction.remove', $this));
            return true;
        } catch (Throwable $e) {
            if ($transaction) {
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred trying to remove transaction #' . $this->id);
            throw $e;
        }
    }

    /**
     * Populate object from a resultset row
     *
     * @param ArrayObject<string,int|string> $r the resultset row
     */
    private function loadFromRS(ArrayObject $r): void
    {
        $pk = self::PK;
        //list data belongs to the transaction loaded before
        $this->dispatched = null;
        $this->member_name = null;
        $this->id = (int)$r->$pk;
        $this->date = $r->trans_date;
        $this->amount = (float)$r->trans_amount;
        $this->description = $r->trans_desc;
        $adhpk = Adherent::PK;
        if ($r->$adhpk !== null) {
            $this->member = (int)$r->$adhpk;
        }
        if ($r->type_paiement_trans != null) {
            $this->payment_type = (int)$r->type_paiement_trans;
        }

        $this->loadDynamicFields();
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
            $value = $this->getSanitizedValue($values, $key);

            // if the field is enabled, check it
            // now, check validity
            if (!isset($disabled[$key]) && $value != '') {
                $this->checkField($key, $value);
            }
        }

        //a transaction always belongs to a member, whatever the form requires
        $required[Adherent::PK] = 1;
        unset($disabled[Adherent::PK]);

        // missing required fields?
        $this->checkRequired($required, $disabled);

        if (isset($this->id)) {
            //a listed transaction may be outdated: ask the database
            $dispatched = $this->queryDispatchedAmount();
            if ($dispatched > $this->amount) {
                $this->errors[] = _T("- Sum of all contributions exceed corresponding transaction amount.");
            }
        }

        $this->dynamicsCheck(post: $values, required: $required, disabled: $disabled, files: $files);

        if (count($this->errors) > 0) {
            Analog::log(
                'Some errors has been thew attempting to edit/store a transaction'
                . print_r($this->errors, return: true),
                $quiet ? Analog::INFO : Analog::ERROR
            );
            return $this->errors;
        } else {
            Analog::log(
                'Transaction checked successfully.',
                Analog::DEBUG
            );
            return true;
        }
    }

    /**
     * Get a posted value, trimmed
     *
     * @param array<string, mixed> $values Posted values
     * @param string               $key    Field name
     */
    private function getSanitizedValue(array $values, string $key): mixed
    {
        if (isset($values[$key])) {
            $value = $values[$key];
            if (is_string($value)) {
                $value = trim($value);
            }
        } else {
            $value = null;
        }
        return $value;
    }

    /**
     * Check a posted field value
     *
     * @param string $key   Field name
     * @param mixed  $value Sanitized value
     */
    private function checkField(string $key, mixed $value): void
    {
        switch ($key) {
            // dates
            case 'trans_date':
                $this->setDate($key, $value);
                break;
            case Adherent::PK:
                if ($value != '') {
                    $this->checkMember($value);
                }
                break;
            case 'trans_amount':
                //FIXME: this is a hack to allow comma as decimal separator
                $value = strtr((string)$value, ',', '.');
                $this->amount = (float)$value;
                if (!is_numeric($value)) {
                    $this->errors[] = _T("- The amount must be an integer!");
                }
                break;
            case 'trans_desc':
                /** TODO: retrieve field length from database and check that */
                $this->description = strip_tags((string)$value);
                if (mb_strlen((string)$value) > 150) {
                    $this->errors[] = _T("- Transaction description must be 150 characters long maximum.");
                }
                break;
            case 'type_paiement_trans':
                if ($value == 0) {
                    break;
                }
                $this->checkPaymentType($value);
                break;
        }
    }

    /**
     * Check transaction member can be managed
     *
     * @param mixed $value Member id
     */
    private function checkMember(mixed $value): void
    {
        $member = $this->factory->make(Adherent::class, ['current_login' => $this->login, 'args' => (int)$value, 'deps' => false]);
        if (
            !$this->isGrantedOnMemberGroups(
                !isset($this->id) ? 'transaction:create' : 'transaction:edit',
                $this->login,
                $member
            )
        ) {
            $this->errors[] = _T("- Please select a member from a group you manage.");
            $this->member = null;
        } else {
            $this->member = (int)$value;
        }
    }

    /**
     * Check payment type exists
     *
     * @param mixed $value Payment type id
     */
    private function checkPaymentType(mixed $value): void
    {
        $ptypes = new PaymentTypes(
            $this->zdb,
            $this->preferences,
            $this->login
        );
        $ptlist = $ptypes->getList();
        if (isset($ptlist[$value])) {
            $this->payment_type = (int)$value;
        } else {
            $this->errors[] = _T("- Unknown payment type");
        }
    }

    /**
     * Check required fields are set
     *
     * @param array<string, int> $required Required fields
     * @param array<string>      $disabled Disabled fields
     */
    private function checkRequired(array $required, array $disabled): void
    {
        foreach ($required as $key => $val) {
            if ($val === 1) {
                $prop = $this->fields[$key]['propname'];
                if (!isset($disabled[$key]) && !isset($this->$prop)) {
                    $this->errors[] = sprintf(
                        //TRANS: parameter is an hTML link to the field with its name
                        _T('- Mandatory field %1$s empty.'),
                        '<a href="#' . $key . '">' . $this->getFieldLabel($key) . '</a>',
                    );
                }
            }
        }
    }

    /**
     * Store the transaction
     *
     * @param History $hist History
     *
     * @throws \LogicException when the transaction has no member
     */
    public function store(History $hist): bool
    {
        $member = $this->member ?? throw new \LogicException('A transaction must belong to a member, check it first');
        try {
            $this->zdb->beginTransaction();
            $values = [];
            $fields = $this->getDbFields($this->zdb);
            foreach ($fields as $field) {
                $prop = $this->fields[$field]['propname'];
                if (isset($this->$prop)) {
                    $values[$field] = $this->$prop;
                }
            }

            if (!isset($this->id)) {
                //we're inserting a new transaction
                unset($values[self::PK]);
                $insert = $this->zdb->insert(self::TABLE);
                $insert->values($values);
                $add = $this->zdb->execute($insert);
                if ($add->count() > 0) {
                    $this->id = $this->zdb->getLastGeneratedValue($this);

                    // logging
                    $hist->add(
                        _T("Transaction added"),
                        Adherent::getSName($this->zdb, $member)
                    );
                    $event = 'transaction.add';
                } else {
                    $hist->add(_T("Fail to add new transaction."));
                    throw new \RuntimeException(
                        'An error occurred inserting new transaction!'
                    );
                }
            } else {
                //we're editing an existing transaction
                $update = $this->zdb->update(self::TABLE);
                $update->set($values)->where([self::PK => $this->id]);
                $edit = $this->zdb->execute($update);
                //edit == 0 does not mean there were an error, but that there
                //were nothing to change
                if ($edit->count() > 0) {
                    $hist->add(
                        _T("Transaction updated"),
                        Adherent::getSName($this->zdb, $member)
                    );
                }
                $event = 'transaction.edit';
            }

            //dynamic fields
            $this->dynamicsStore(transaction: true);

            $this->zdb->commit();

            //send event at the end of process, once all has been stored
            $this->emitter->dispatch(new GaletteEvent($event, $this));

            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception($e, 'An error occurred storing transaction #' . ($this->id ?? 'new'));
            throw $e;
        }
    }

    /**
     * Retrieve amount that has already been dispatched into contributions
     */
    public function getDispatchedAmount(): float
    {
        if (empty($this->id)) {
            return (float)0;
        }
        return $this->dispatched ?? $this->queryDispatchedAmount();
    }

    /**
     * Read amount that has already been dispatched into contributions, ignoring list data
     */
    private function queryDispatchedAmount(): float
    {
        if (empty($this->id)) {
            return (float)0;
        }

        try {
            $select = $this->zdb->select(Contribution::TABLE);
            $select->columns(
                [
                    'sum' => new Expression('SUM(montant_cotis)')
                ]
            )->where([self::PK => $this->id]);

            $result = $this->zdb->executeRow($select);
            $dispatched_amount = $result->sum;
            return (float)$dispatched_amount;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred retrieving dispatched amounts');
            throw $e;
        }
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
     * Set what a list already knows about the transaction
     *
     * @param float  $dispatched  Amount dispatched to contributions
     * @param string $member_name Member name
     */
    public function setListData(float $dispatched, string $member_name): self
    {
        $this->dispatched = $dispatched;
        $this->member_name = $member_name;
        return $this;
    }

    /**
     * Retrieve amount that has not yet been dispatched into contributions
     */
    public function getMissingAmount(): float
    {
        if (empty($this->id)) {
            return $this->amount ?? 0;
        }
        if ($this->dispatched !== null) {
            return (float)$this->amount - $this->dispatched;
        }

        try {
            $select = $this->zdb->select(Contribution::TABLE);
            $select->columns(
                [
                    'sum' => new Expression('SUM(montant_cotis)')
                ]
            )->where([self::PK => $this->id]);

            $result = $this->zdb->executeRow($select);
            $dispatched_amount = $result->sum;
            return (float)$this->amount - (float)$dispatched_amount;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred retrieving missing amounts');
            throw $e;
        }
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
     * Retrieve fields from database
     *
     * @param Db $zdb Database instance
     *
     * @return array<string>
     */
    public function getDbFields(Db $zdb): array
    {
        $columns = $zdb->getColumns(self::TABLE);
        $fields = [];
        foreach ($columns as $col) {
            $fields[] = $col->getName();
        }
        return $fields;
    }

    /**
     * Get the relevant CSS class for current transaction
     *
     * @return string current transaction row class
     */
    public function getRowClass(): string
    {
        return ($this->getMissingAmount() == 0)
            ? 'transaction-normal' : 'transaction-uncomplete';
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
        if (!in_array($name, $this->forbidden_fields) && property_exists($this, $name)) {
            switch ($name) {
                case 'date':
                    return $this->getDate($name);
                case 'id':
                    if (isset($this->$name)) {
                        return (int)$this->$name;
                    }
                    return null;
                case 'amount':
                    if (isset($this->$name)) {
                        return (float)$this->$name;
                    }
                    return null;
                case 'fields':
                    return $this->fields;
                default:
                    return $this->$name;
            }
        } else {
            Analog::log(
                sprintf(
                    'Property %1$s does not exist for transaction',
                    $name
                ),
                Analog::WARNING
            );
            return false;
        }
    }

    /**
     * Handle files (dynamics files)
     *
     * @param array<UploadedFileInterface> $files Files sent
     *
     * @return array<string>|true
     */
    public function handleFiles(array $files): array|bool
    {
        $this->errors = [];

        $this->dynamicsFiles($files);

        if (count($this->errors) > 0) {
            Analog::log(
                'Some errors has been thew attempting to edit/store a transaction files' . "\n"
                . print_r($this->errors, return: true),
                Analog::ERROR
            );
            return $this->errors;
        } else {
            return true;
        }
    }

    /**
     * Can current logged-in user create a transaction?
     *
     * @param Login $login Login instance
     */
    public function canCreate(Login $login): bool
    {
        return $this->isGranted('transaction:create', $login);
    }

    /**
     * Can current logged-in user display transactions?
     *
     * @param Login $login Login instance
     */
    public function canShow(Login $login): bool
    {
        return $this->isGranted('transaction:read', $login);
    }

    /**
     * Can current logged-in user edit a transaction?
     *
     * @param Login $login Login instance
     */
    public function canEdit(Login $login): bool
    {
        return $this->isGranted('transaction:edit', $login);
    }

    /**
     * Can current logged-in user display transaction edit page?
     * Specific right for groups managers to attach/detach contributions from a transaction -_-
     *
     * @param Login $login Login instance
     */
    public function canAttachAndDetach(Login $login): bool
    {
        return $this->isGranted('transaction:attach', $login);
    }

    /**
     * Can current logged-in user delete a transaction?
     *
     * @param Login $login Login instance
     */
    public function canDelete(Login $login): bool
    {
        return $this->isGranted('transaction:delete', $login);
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
