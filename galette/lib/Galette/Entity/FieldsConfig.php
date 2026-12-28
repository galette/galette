<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Galette\Features\Permissions;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Db;
use Galette\Core\RowsCache;
use Galette\Core\Login;
use Galette\Core\Authentication;

use function Safe\preg_match;

/**
 * Fields config class for galette :
 * defines fields visibility for lists and forms
 * defines fields order and requirement flag for forms
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FieldsConfig
{
    use Permissions;

    public const int TYPE_STR = 0;
    public const int TYPE_HIDDEN = 1;
    public const int TYPE_BOOL = 2;
    public const int TYPE_INT = 3;
    public const int TYPE_DEC = 4;
    public const int TYPE_DATE = 5;
    public const int TYPE_TXT = 6;
    public const int TYPE_PASS = 7;
    public const int TYPE_EMAIL = 8;
    public const int TYPE_URL = 9;
    public const int TYPE_RADIO = 10;
    public const int TYPE_SELECT = 11;
    public const int TYPE_PICTURE = 12;
    /** @var array<string, array<string, mixed>> */
    protected array $core_db_fields = [];
    /** @var array<string, bool> */
    protected array $all_required = [];
    /** @var array<string, int> */
    protected array $all_visibles = [];
    /** @var array<int, array<int, array<string, mixed>>> */
    protected array $categorized_fields = [];

    /** @var array<string> */
    private array $staff_fields = [
        'activite_adh',
        'id_statut',
        'bool_exempt_adh',
        'date_crea_adh',
        'info_adh'
    ];
    /** @var array<string> */
    private array $admin_fields = [
        'bool_admin_adh'
    ];

    public const string TABLE = 'fields_config';

    /**
     * Fields that are not visible in the
     * form should not be visible here.
     *
     * @var array<string>
     */
    private array $non_required = [
        'id_adh',
        'date_echeance',
        'bool_display_info',
        'bool_exempt_adh',
        'bool_admin_adh',
        'activite_adh',
        'date_crea_adh',
        'date_modif_adh',
        //Fields we do not want to be set as required
        'societe_adh',
        'id_statut',
        'pref_lang',
        'sexe_adh',
        'parent_id'
    ];

    /** @var array<string> */
    private array $non_form_elements = [
        'date_echeance',
        'date_modif_adh'
    ];

    /**
     * Fields always shown on self subscription, whatever their visibility;
     * password field holds the captcha. A hidden login is generated.
     *
     * @var array<string>
     */
    private array $self_shown_fields = [
        'email_adh',
        'mdp_adh'
    ];

    /** @var array<string> */
    private array $non_display_elements = [
        'date_echeance',
        'photo',
        'mdp_adh',
        'titre_adh',
        'sexe_adh',
        'prenom_adh'
    ];

    /**
     * Default constructor
     *
     * @param Db                               $zdb           Database
     * @param string                           $table         the table for which to get fields configuration
     * @param array<string, mixed>             $defaults      default values
     * @param array<int, array<string, mixed>> $cats_defaults default categories values
     * @param bool                             $install       Are we calling from installer?
     */
    public function __construct(
        protected Db $zdb,
        protected string $table,
        protected array $defaults,
        protected array $cats_defaults,
        bool $install = false
    ) {
        //prevent check at install time...
        if (!$install) {
            $this->load();
            $this->checkUpdate();
        }
    }

    /**
     * Load current fields configuration from database.
     */
    public function load(): bool
    {
        try {
            //fields and lists configurations read the same rows
            $results = RowsCache::query(
                self::TABLE,
                'table_name=' . $this->table,
                function (): iterable {
                    $select = $this->zdb->select(self::TABLE);
                    $select
                        ->where(['table_name' => $this->table])
                        ->order([FieldsCategories::PK, 'position ASC']);
                    return $this->zdb->execute($select);
                }
            );
            $this->core_db_fields = [];

            foreach ($results as $k) {
                /** @var ArrayObject<string, int|string> $k */
                if (!isset($this->defaults[$k->field_id])) {
                    //not a core field, cannot be built from defaults
                    $this->loadExtraField($k);
                    continue;
                }
                $field = $this->buildField($k);
                $this->core_db_fields[$k->field_id] = $field;
            }

            $this->buildLists();
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Fields configuration cannot be loaded!', Analog::URGENT);
            throw $e;
        }
    }

    /**
     * Handle a stored row that is not a core field
     *
     * @param ArrayObject<string, int|string> $rset DB ResultSet row
     */
    protected function loadExtraField(ArrayObject $rset): void
    {
        //core fields configuration knows nothing else
    }

    /**
     * Prepare a field (required data, automation)
     *
     * @param ArrayObject<string, int|string> $rset DB ResultSet row
     *
     * @return ArrayObject<string, int|string>
     */
    protected function prepareField(ArrayObject $rset): ArrayObject
    {
        if ($rset->field_id === 'parent_id') {
            $rset->readonly = true;
            $rset->required = false;
        }
        return $rset;
    }

    /**
     * Prepare a field (required data, automation)
     *
     * @param ArrayObject<string, int|string> $rset DB ResultSet row
     *
     * @return array<string, mixed>
     */
    protected function buildField(ArrayObject $rset): array
    {
        $rset = $this->prepareField($rset);
        return [
            'field_id'       => $rset->field_id,
            'label'          => $this->defaults[$rset->field_id]['label'],
            'category'       => (int)$rset->id_field_category,
            'visible'        => $this->restrictVisibility((string)$rset->field_id, (int)$rset->visible),
            'required'       => (bool)$rset->required,
            'propname'       => $this->defaults[$rset->field_id]['propname'],
            'position'       => (int)$rset->position,
            'disabled'       => false,
            'width_in_forms' => (int)$rset->width_in_forms,
        ];
    }

    /**
     * Restrict visibility of fields that must never be exposed to members
     *
     * @param string $field_id Field name
     * @param int    $visible  Configured visibility
     */
    private function restrictVisibility(string $field_id, int $visible): int
    {
        if (
            $field_id === 'info_adh'
            && !in_array($visible, [self::NOBODY, self::ADMIN, self::STAFF], strict: true)
        ) {
            return self::STAFF;
        }
        return $visible;
    }

    /**
     * Create field array configuration,
     * Several lists of fields are kept (visible, requireds, etc), build them.
     */
    protected function buildLists(): void
    {
        $this->categorized_fields = [];
        $this->all_required = [];
        $this->all_visibles = [];

        foreach ($this->core_db_fields as $field) {
            $this->addToLists($field);
        }
    }

    /**
     * Adds a field to lists
     *
     * @param array<string,mixed> $field Field values
     */
    protected function addToLists(array $field): void
    {
        if ($field['position'] >= 0) {
            $this->categorized_fields[$field['category']][] = $field;
        }

        //array of all required fields
        if ($field['required']) {
            $this->all_required[$field['field_id']] = $field['required'];
        }

        //array of all fields visibility
        $this->all_visibles[$field['field_id']] = $field['visible'];
    }

    /**
     * Is a field set as required?
     *
     * @param string $field Field name
     */
    public function isRequired(string $field): bool
    {
        return isset($this->all_required[$field]);
    }

    /**
     * Temporary set a field as not required
     * (password for existing members for example)
     *
     * @param string $field Field name
     */
    public function setNotRequired(string $field): void
    {
        if (isset($this->all_required[$field])) {
            unset($this->all_required[$field]);
        }

        foreach ($this->categorized_fields as &$cat) {
            foreach ($cat as &$f) {
                if ($f['field_id'] === $field) {
                    $f['required'] = false;
                    return;
                }
            }
        }
    }

    /**
     * Checks if all fields are present in the database.
     *
     * For now, this function only checks if count matches.
     */
    private function checkUpdate(): void
    {
        $class = static::class;

        try {
            $_all_fields = [];
            if (count($this->core_db_fields)) {
                array_walk(
                    $this->core_db_fields,
                    function ($field) use (&$_all_fields): void {
                        $_all_fields[$field['field_id']] = $field;
                    }
                );
            } else {
                //hum... no records. Let's check if any category exists
                $select = $this->zdb->select(FieldsCategories::TABLE);
                $results = $this->zdb->execute($select);

                if ($results->count() == 0) {
                    //categories are missing, add them
                    $categories = new FieldsCategories($this->zdb, $this->cats_defaults);
                    $categories->installInit();
                }
            }

            if (count($this->defaults) != count($_all_fields)) {
                Analog::log(
                    'Fields configuration count for `' . $this->table
                    . '` columns does not match records. Is : '
                    . count($_all_fields) . ' and should be '
                    . count($this->defaults),
                    Analog::WARNING
                );

                $params = [];
                foreach ($this->defaults as $k => $f) {
                    if (!isset($_all_fields[$k])) {
                        Analog::log(
                            'Missing field configuration for field `' . $k . '`',
                            Analog::INFO
                        );
                        $params[] = [
                            'field_id'       => $k,
                            'table_name'     => $this->table,
                            'required'       => $f['required'],
                            'visible'        => $f['visible'],
                            'position'       => $f['position'],
                            'category'       => $f['category'],
                            'list_visible'   => $f['list_visible'] ?? false,
                            'list_position'  => $f['list_position'] ?? null,
                            'width_in_forms' => $f['width_in_forms'] ?? 1
                        ];
                    }
                }

                if (count($params) > 0) {
                    $this->insert($params);
                    $this->load();
                }
            }
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                '[' . $class . '] An error occurred while checking update for '
                . 'fields configuration for table `' . $this->table . '`.'
            );
            throw $e;
        }
    }

    /**
     * Set default fields configuration at install time. All previous
     * existing values will be dropped first, including fields categories.
     *
     * @throws Throwable
     */
    public function installInit(): bool
    {
        try {
            $fields = array_keys($this->defaults);
            $categories = new FieldsCategories($this->zdb, $this->cats_defaults);

            //first, we drop all values
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where(
                ['table_name' => $this->table]
            );
            $this->zdb->execute($delete);
            //take care of fields categories, for db relations
            $categories->installInit();

            $params = [];
            foreach ($fields as $f) {
                //build default config for each field
                $params[] = [
                    'field_id'       => $f,
                    'table_name'     => $this->table,
                    'required'       => $this->defaults[$f]['required'],
                    'visible'        => $this->defaults[$f]['visible'],
                    'position'       => (int)$this->defaults[$f]['position'],
                    'category'       => $this->defaults[$f]['category'],
                    'list_visible'   => $this->defaults[$f]['list_visible'] ?? false,
                    'list_position'  => $this->defaults[$f]['list_position'] ?? -1,
                    'width_in_forms' => $this->defaults[$f]['width_in_forms'] ?? 1
                ];
            }
            $this->insert($params);

            Analog::log(
                'Default fields configuration were successfully stored.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to initialize default fields configuration.');

            throw $e;
        }
    }

    /**
     * Get non required fields
     *
     * @return array<string>
     */
    public function getNonRequired(): array
    {
        return $this->non_required;
    }

    /**
     * Retrieve form elements
     *
     * @param Login $login Login instance
     * @param bool  $new   True when adding a new member
     * @param bool  $selfs True if we're called from self subscription page
     *
     * @return array<string, array<int,\stdClass>>
     */
    public function getFormElements(Login $login, bool $new, bool $selfs = false): array
    {
        $hidden_elements = [];
        $form_elements = [];

        //get columns descriptions
        $columns = $this->zdb->getColumns($this->table);

        $access_level = $login->getAccessLevel();
        $categories = FieldsCategories::getList($this->zdb);
        try {
            foreach ($categories as $c) {
                $cpk = FieldsCategories::PK;
                $cat = (object)[
                    'id'        => (int)$c->$cpk,
                    'label'     => $this->getCategoryLabel($c),
                    'elements'  => []
                ];

                $elements = $this->categorized_fields[$c->$cpk];
                $cat->elements = [];

                foreach ($elements as $elt) {
                    $o = (object)$elt;
                    $o->readonly = false;

                    if ($o->field_id == 'parent_id') {
                        //parents are a list, the form handles it apart
                        continue;
                    }

                    if ($o->field_id == 'id_adh' && $new === true) {
                        // ignore access control, as member ID is always needed
                        $hidden_elements[$o->field_id] = $o;
                    } elseif ($o->field_id == 'id_adh') {
                        $o->type = self::TYPE_STR;
                        $o->readonly = true;
                        $cat->elements[$o->field_id] = $o;
                    } elseif ($this->isFormElement($o, $access_level, $selfs)) {
                        $cat->elements[$o->field_id] = $this->describeFormElement(o: $o, columns: $columns, access_level: $access_level, selfs: $selfs);
                    }
                }

                if (count($cat->elements) > 0) {
                    $form_elements[] = $cat;
                }
            }
            return [
                'fieldsets' => $form_elements,
                'hiddens'   => $hidden_elements
            ];
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred getting form elements');
            throw $e;
        }
    }

    /**
     * Whether a field is shown in form; enforces admin visibility of admin only fields
     *
     * @param \stdClass $o            Field
     * @param int       $access_level Access level of current login
     * @param bool      $selfs        True if we're called from self subscription page
     */
    private function isFormElement(\stdClass $o, int $access_level, bool $selfs): bool
    {
        // skip fields blacklisted for edition
        if (
            in_array($o->field_id, $this->non_form_elements)
            || $selfs && $this->isSelfExcluded($o->field_id)
        ) {
            return false;
        }

        // enforce access control on admin only visible fields
        if (
            $o->visible !== self::NOBODY
            && in_array($o->field_id, $this->admin_fields)
        ) {
            $o->visible = self::ADMIN;
        }

        // skip fields according to access control, except mandatory ones for self subscription
        return self::isGranted((int)$o->visible, $access_level)
            || $selfs && in_array($o->field_id, $this->self_shown_fields);
    }

    /**
     * Describe a form element: type, database information, disabled and required states
     *
     * @param \stdClass                $o            Field
     * @param array<int|string, mixed> $columns      Columns descriptions; found one is removed
     * @param int                      $access_level Access level of current login
     * @param bool                     $selfs        True if we're called from self subscription page
     */
    private function describeFormElement(\stdClass $o, array &$columns, int $access_level, bool $selfs): \stdClass
    {
        $o->type = $this->getFormElementType((string)$o->field_id);

        //retrieve field information from DB
        foreach ($columns as $k => $column) {
            if ($column->getName() === $o->field_id) {
                $o->max_length
                    = $column->getCharacterMaximumLength();
                $o->default = $column->getColumnDefault();
                $o->datatype = $column->getDataType();
                unset($columns[$k]);
                break;
            }
        }

        // disabled field according to access control
        if (
            $o->visible == self::USER_READ
                && $access_level == Authentication::ACCESS_USER
        ) {
            $o->disabled = true;
        } else {
            $o->disabled = false;
        }

        if ($selfs === true) {
            //email and login are always required for self subscription
            $srequireds = ['email_adh', 'login_adh'];
            if (in_array($o->field_id, $srequireds)) {
                $o->required = true;
            }
        }
        return $o;
    }

    /**
     * Form element type of a field
     *
     * @param string $field_id Field name
     */
    private function getFormElementType(string $field_id): int
    {
        if (preg_match('/date/', $field_id)) {
            return self::TYPE_DATE;
        } elseif (preg_match('/bool/', $field_id)) {
            return self::TYPE_BOOL;
        } elseif (
            $field_id == 'titre_adh'
            || $field_id == 'pref_lang'
            || $field_id == 'id_statut'
        ) {
            return self::TYPE_SELECT;
        } elseif ($field_id == 'sexe_adh') {
            return self::TYPE_RADIO;
        } elseif ($field_id == 'photo') {
            return self::TYPE_PICTURE;
        }
        return self::TYPE_STR;
    }

    /**
     * Get fields that are allowed for current user
     *
     * @param Login $login Login instance
     * @param bool  $selfs True if we're called from self subscription
     *
     * @return string[]
     */
    public function getAllowedFields(Login $login, bool $selfs = false): array
    {
        $form_elements = $this->getFormElements($login, new: false, selfs: $selfs);
        $to_check = [];
        foreach ($form_elements['fieldsets'] as $fieldset) {
            $to_check = array_merge($to_check, array_keys($fieldset->elements));
        }
        $to_check = array_merge($to_check, array_keys($form_elements['hiddens']));
        //array keys made of digits only would have become integers
        $to_check = array_map(strval(...), $to_check);

        //fields stored apart are handled on their own
        return array_values(array_filter(
            $to_check,
            fn(string $field): bool => self::isColumn($this->defaults[$field])
        ));
    }

    /**
     * Is a field definition a column of the table?
     *
     * Some fields are only listed (name, state of dues), others are stored apart (picture).
     *
     * @param array<string, mixed> $definition Field definition
     */
    public static function isColumn(array $definition): bool
    {
        return (int)$definition['position'] !== -1 && ($definition['db_column'] ?? true);
    }

    /**
     * Retrieve display elements
     *
     * @param Login $login Login instance
     *
     * @return array<int,\stdClass>
     */
    public function getDisplayElements(Login $login): array
    {
        $display_elements = [];
        $access_level = $login->getAccessLevel();
        $categories = FieldsCategories::getList($this->zdb);
        try {
            foreach ($categories as $c) {
                $cpk = FieldsCategories::PK;
                $cat = (object)[
                    'id'        => (int)$c->$cpk,
                    'label'     => $this->getCategoryLabel($c),
                    'elements'  => []
                ];

                $cat->elements = $this->getCategoryDisplayElements(
                    $this->categorized_fields[$c->$cpk],
                    $access_level
                );

                if (count($cat->elements) > 0) {
                    $display_elements[] = $cat;
                }
            }
            return $display_elements;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred getting display elements');
            throw $e;
        }
    }

    /**
     * Get category label, from defaults if any
     *
     * @param ArrayObject<string, int|string> $category Category row
     */
    private function getCategoryLabel(ArrayObject $category): mixed
    {
        $cpk = FieldsCategories::PK;
        foreach ($this->cats_defaults as $conf_cat) {
            if ($conf_cat['id'] == $category->$cpk) {
                return $conf_cat['category'] ?? $category->category;
            }
        }
        return $category->category;
    }

    /**
     * Get displayable elements of a category
     *
     * @param array<int, array<string, mixed>> $elements     Category fields
     * @param int                              $access_level Current access level
     *
     * @return array<string, \stdClass>
     */
    private function getCategoryDisplayElements(array $elements, int $access_level): array
    {
        $display_elements = [];
        foreach ($elements as $elt) {
            $o = (object)$elt;

            if ($o->field_id == 'id_adh') {
                // ignore access control, as member ID is always needed
                $o->type = self::TYPE_STR;
                $display_elements[$o->field_id] = $o;
            } elseif (
                // skip fields blacklisted for display
                !in_array($o->field_id, $this->non_display_elements)
                // skip fields according to access control
                && self::isGranted((int)$o->visible, $access_level)
            ) {
                $display_elements[$o->field_id] = $o;
            }
        }
        return $display_elements;
    }

    /**
     * Get required fields
     *
     * @return array<string, bool> of all required fields. Field names = keys
     */
    public function getRequired(): array
    {
        return $this->all_required;
    }

    /**
     * Get visible fields
     *
     * @return array<string,int> of all visibles fields
     */
    public function getVisibilities(): array
    {
        return $this->all_visibles;
    }

    /**
     * Get visibility for specified field
     *
     * @param string $field The requested field
     */
    public function getVisibility(string $field): int
    {
        return $this->all_visibles[$field];
    }

    /**
     * Is specified field visible at given access level?
     *
     * Unknown fields are never visible.
     *
     * @param string $field        Field name
     * @param int    $access_level Access level, one of Authentication::ACCESS_* constants
     */
    public function isVisibleFor(string $field, int $access_level): bool
    {
        return self::isGranted((int)($this->all_visibles[$field] ?? self::NOBODY), $access_level);
    }

    /**
     * Does given access level grant access to a field with specified visibility?
     *
     * User related visibilities (read, write) and public ones do not restrict
     * anything here: they only matter on the member own pages.
     *
     * @param int $visibility   Field visibility, one of Permissions constants
     * @param int $access_level Access level, one of Authentication::ACCESS_* constants
     */
    public static function isGranted(int $visibility, int $access_level): bool
    {
        return match ($visibility) {
            self::NOBODY => false,
            self::ADMIN => $access_level >= Authentication::ACCESS_ADMIN,
            self::STAFF => $access_level >= Authentication::ACCESS_STAFF,
            self::MANAGER => $access_level >= Authentication::ACCESS_MANAGER,
            default => true
        };
    }

    /**
     * Get all fields with their categories
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    public function getCategorizedFields(): array
    {
        return $this->categorized_fields;
    }

    /**
     * Set fields
     *
     * @param array<int, array<int, array<string, mixed>>> $fields categorized fields array
     */
    public function setFields(array $fields): bool
    {
        $this->categorized_fields = $fields;
        return $this->store();
    }

    /**
     * Store config in database
     */
    private function store(): bool
    {
        $class = static::class;

        try {
            $this->zdb->beginTransaction();

            $update = $this->zdb->update(self::TABLE);
            $update->set(
                [
                    'required'              => ':required',
                    'visible'               => ':visible',
                    'position'              => ':position',
                    FieldsCategories::PK    => ':' . FieldsCategories::PK,
                    'width_in_forms'          => ':width_in_forms'
                ]
            )->where(
                [
                    'field_id'      => ':field_id',
                    'table_name'    => $this->table
                ]
            );
            $stmt = $this->zdb->sql->prepareStatementForSqlObject($update);

            foreach ($this->categorized_fields as $cat) {
                foreach ($cat as $pos => $field) {
                    if (in_array($field['field_id'], $this->non_required)) {
                        $field['required'] = false;
                    }

                    if ($field['field_id'] === 'parent_id') {
                        $field['visible'] = 0;
                    }
                    $field['visible'] = $this->restrictVisibility($field['field_id'], (int)$field['visible']);

                    $params = [
                        'required'              => $field['required'],
                        'visible'               => $field['visible'],
                        'position'              => $pos,
                        FieldsCategories::PK    => $field['category'],
                        'field_id'              => $field['field_id'],
                        'width_in_forms'          => $field['width_in_forms']
                    ];

                    $stmt->execute($params);
                }
            }

            Analog::log(
                '[' . $class . '] Fields configuration stored successfully! ',
                Analog::DEBUG
            );
            Analog::log(
                str_replace(
                    '%s',
                    $this->table,
                    '[' . $class . '] Fields configuration for table %s stored '
                    . 'successfully.'
                ),
                Analog::INFO
            );

            $this->zdb->commit();
            return $this->load();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception(
                $e,
                '[' . $class . '] An error occurred while saving fields '
                . 'configuration for table `' . $this->table . '`.'
            );
            throw $e;
        }
    }

    /**
     * Insert values in database
     *
     * @param array<int,mixed> $values Values to insert
     */
    protected function insert(array $values): void
    {
        $insert = $this->zdb->insert(self::TABLE);
        $insert->values(
            [
                'field_id'              => ':field_id',
                'table_name'            => ':table_name',
                'required'              => ':required',
                'visible'               => ':visible',
                FieldsCategories::PK    => ':category',
                'position'              => ':position',
                'list_visible'          => ':list_visible',
                'list_position'         => ':list_position',
                'width_in_forms'          => ':width_in_forms'
            ]
        );
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);
        foreach ($values as $d) {
            $stmt->execute(
                [
                    'field_id'              => $d['field_id'],
                    'table_name'            => $d['table_name'],
                    'required'              => $d['required'],
                    'visible'               => $d['visible'],
                    'category'              => $d['category'],
                    'position'              => $d['position'],
                    'list_visible'          => $d['list_visible'] ?? false,
                    'list_position'         => $d['list_position'] ?? -1,
                    'width_in_forms'        => $d['width_in_forms'] ?? 1
                ]
            );
        }
    }

    /**
     * Does field should be displayed in self subscription page
     *
     * @param string $name Field name
     */
    public function isSelfExcluded(string $name): bool
    {
        return in_array(
            $name,
            array_merge(
                $this->staff_fields,
                $this->admin_fields
            )
        );
    }

    /**
     * Filter visible fields
     *
     * @param Login               $login  Login instance
     * @param array<string,mixed> $fields Fields list
     */
    public function filterVisible(Login $login, array &$fields): void
    {
        $access_level = $login->getAccessLevel();
        $visibles = $this->getVisibilities();

        //remove not searchable fields
        unset($fields['mdp_adh']);

        foreach (array_keys($fields) as $k) {
            if (!self::isGranted((int)$visibles[$k], $access_level)) {
                unset($fields[$k]);
            }
        }
    }

    /**
     * Get fields for massive changes
     * @see self::getFormElements
     *
     * @param array<string,mixed> $fields Member fields
     * @param Login               $login  Login instance
     *
     * @return array<string,mixed>
     */
    public function getMassiveFormElements(array $fields, Login $login): array
    {
        $this->filterVisible($login, $fields);

        $mass_fields = [
            'titre_adh',
            'sexe_adh',
            'pref_lang',
            'cp_adh',
            'ville_adh',
            'pays_adh',
            'bool_display_info',
            'activite_adh',
            Status::PK,
            'bool_admin_adh',
            'bool_exempt_adh',
        ];
        $mass_fields = array_intersect(array_keys($fields), $mass_fields);

        foreach ($mass_fields as $mass_field) {
            $this->setNotRequired($mass_field);
        }
        $form_elements = $this->getFormElements($login, new: false);
        unset($form_elements['hiddens']);

        foreach ($form_elements['fieldsets'] as &$form_element) {
            $form_element->elements = array_intersect_key($form_element->elements, array_flip($mass_fields));
        }
        return $form_elements;
    }

    /**
     * Get fields categories, as they are ordered
     *
     * @return list<array{id: int, label: string}> Labels are not translated
     */
    public function getCategories(): array
    {
        $categories = [];
        foreach (FieldsCategories::getList($this->zdb) as $category) {
            $categories[] = [
                'id' => (int)$category[FieldsCategories::PK],
                'label' => (string)$this->getCategoryLabel($category)
            ];
        }
        return $categories;
    }

    /**
     * Get field configuration
     *
     * @param string $name Field name
     *
     * @return array<string,mixed>
     */
    public function getField(string $name): array
    {
        if (!isset($this->core_db_fields[$name])) {
            throw new \UnexpectedValueException("$name field does not exists");
        }
        return $this->core_db_fields[$name];
    }
}
