<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\DynamicFields;

use ArrayObject;
use Galette\Features\Permissions;
use Galette\Util\Html;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Db;
use Galette\Core\Authentication;
use Galette\Entity\Adherent;
use Galette\Entity\DynamicFieldsHandle;
use Galette\Entity\FieldsConfig;
use Galette\Entity\ListsConfig;
use Galette\Features\Translatable;
use Galette\Features\I18n;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\Expression as PredicateExpression;
use LogicException;

use function Safe\json_encode;

/**
 * Abstract dynamic field
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

abstract class DynamicField
{
    use Translatable;
    use I18n;
    use Permissions;

    public const string TABLE = 'field_types';
    public const string PK = 'field_id';

    /** Separator field */
    public const int SEPARATOR = 0;
    /** Simple text field */
    public const int TEXT = 1;
    /** Line field */
    public const int LINE = 2;
    /** Choice field (listbox) */
    public const int CHOICE = 3;
    /** Date field */
    public const int DATE = 4;
    /** Boolean field (checkbox) */
    public const int BOOLEAN = 5;
    /** File field (upload) */
    public const int FILE = 6;

    public const string MOVE_UP = 'up';
    public const string MOVE_DOWN = 'down';

    public const int DEFAULT_MAX_FILE_SIZE = 1024;

    protected bool $has_data = false;
    protected bool $has_width = false;
    protected bool $has_height = false;
    protected bool $has_size = false;
    protected bool $has_min_size = false;
    protected bool $multi_valued = false;
    protected bool $fixed_values = false;
    protected bool $has_permissions = true;

    protected ?int $id = null;
    protected ?int $index = null;
    protected bool $required = false;
    protected ?int $width_in_forms = 1;
    protected bool $information_above = false;
    protected ?int $width = null;
    protected ?int $height = null;
    protected ?int $repeat = null;
    protected ?int $min_size = null;
    protected ?int $size = null;
    protected ?int $old_size = null;
    /** @var string|array<string>|false */
    protected string|array|false $values = false;
    protected string $form;
    protected ?string $information = null;
    protected ?string $name = null;
    protected ?string $old_name = null;

    /** @var array<string> */
    protected array $errors = [];

    protected FieldSpecifications $specifications;

    /**
     * Default constructor
     *
     * @param Db    $zdb  Database instance
     * @param mixed $args Arguments
     */
    public function __construct(protected Db $zdb, mixed $args = null)
    {
        if (is_int($args)) {
            $this->load($args);
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args);
        }
    }

    /**
     * Load field from its id
     *
     * @param Db  $zdb Database instance
     * @param int $id  Field id
     */
    public static function loadFieldType(Db $zdb, int $id): DynamicField|false
    {
        try {
            $select = $zdb->select(self::TABLE);
            $select->where(['field_id' => $id]);

            $results = $zdb->execute($select);
            if ($results->count() > 0) {
                /** @var ArrayObject<string, int|string> $result */
                $result = $results->current();
                $field_type = (int)$result->field_type;
                $field_type = self::getFieldType($zdb, $field_type);
                $field_type->loadFromRS($result);
                return $field_type;
            }
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                __METHOD__ . ' | Unable to retrieve field `' . $id
                . '` information',
                Analog::ERROR
            );
            return false;
        }
        return false;
    }

    /**
     * Get correct field type instance
     *
     * @param Db       $zdb Database instance
     * @param int      $t   Field type
     * @param int|null $id  Optional dynamic field id (to load data)
     */
    public static function getFieldType(Db $zdb, int $t, ?int $id = null): DynamicField
    {
        return match ($t) {
            self::SEPARATOR => new Separator($zdb, $id),
            self::TEXT => new Text($zdb, $id),
            self::LINE => new Line($zdb, $id),
            self::CHOICE => new Choice($zdb, $id),
            self::DATE => new Date($zdb, $id),
            self::BOOLEAN => new Boolean($zdb, $id),
            self::FILE => new File($zdb, $id),
            default => throw new \Exception('Unknown field type ' . $t . '!'),
        };
    }

    /**
     * Load field
     *
     * @param int $id Id
     */
    public function load(int $id): void
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->where([self::PK => $id]);

            $results = $this->zdb->execute($select);
            if ($results->count() > 0) {
                /** @var ArrayObject<string, int|string> $result */
                $result = $results->current();
                $this->loadFromRS($result);
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to retrieve field type for field ' . $id, Analog::ERROR);
            throw $e;
        }
    }

    /**
     * Load field type from a db ResultSet
     *
     * @param ArrayObject<string, int|string> $rs     ResultSet
     * @param bool                            $values Whether to load values. Defaults to true
     */
    public function loadFromRS(ArrayObject $rs, bool $values = true): void
    {
        $this->id = (int)$rs->field_id;
        $this->name = $rs->field_name;
        $this->index = (int)$rs->field_index;
        $this->permission = (int)$rs->field_perm;
        $this->required = $rs->field_required == 1;
        if ($rs->field_min_size !== null) {
            $this->min_size = (int)$rs->field_min_size;
        }
        $this->width_in_forms = (int)$rs->field_width_in_forms;
        if ($rs->field_width !== null) {
            $this->width = (int)$rs->field_width;
        }
        if ($rs->field_height !== null) {
            $this->height = (int)$rs->field_height;
        }
        if ($rs->field_repeat !== null) {
            $this->repeat = (int)$rs->field_repeat;
        }
        if ($rs->field_size !== null) {
            $this->size = (int)$rs->field_size;
        }
        $this->form = $rs->field_form;
        $this->information = $rs->field_information;
        $this->information_above = $rs->field_information_above == 1;
        if (isset($this->specifications)) {
            $this->specifications->fromJson($rs->field_specifications ?? null);
            if ($values && $this->hasFixedValues()) {
                $this->loadFixedValues();
            }
        }
    }

    /**
     * Load an array of fixed valued for a field of type 'choice'.
     */
    private function loadFixedValues(): void
    {
        if ($this->specifications instanceof ChoiceSpecifications) {
            $this->values = $this->specifications->getChoices();
        }
    }

    /**
     * Get field type
     */
    abstract public function getType(): int;

    /**
     * Get field type name
     */
    public function getTypeName(): string
    {
        $types = static::getFieldsTypesNames();
        if (isset($types[$this->getType()])) {
            return $types[$this->getType()];
        } else {
            throw new \RuntimeException(
                'Unknown type ' . $this->getType()
            );
        }
    }

    /**
     * Does the field handle data?
     */
    public function hasData(): bool
    {
        return $this->has_data;
    }

    /**
     * Does the field has width?
     */
    public function hasWidth(): bool
    {
        return $this->has_width;
    }

    /**
     * Does the field has height?
     */
    public function hasHeight(): bool
    {
        return $this->has_height;
    }

    /**
     * Does the field has min size?
     */
    public function hasMinSize(): bool
    {
        return $this->has_min_size;
    }

    /**
     * Does the field has a size?
     */
    public function hasSize(): bool
    {
        return $this->has_size;
    }

    /**
     * Is the field multivalued?
     */
    public function isMultiValued(): bool
    {
        return $this->multi_valued;
    }

    /**
     * Does the field has fixed values?
     */
    public function hasFixedValues(): bool
    {
        return $this->fixed_values;
    }

    /**
     * Does the field require permissions?
     */
    public function hasPermissions(): bool
    {
        return $this->has_permissions;
    }

    /**
     * Can the field be seen at given access level?
     *
     * @param int $access_level Access level
     */
    public function isAccessible(int $access_level): bool
    {
        if (!$this->hasPermissions()) {
            return true;
        }

        return match ($this->permission) {
            FieldsConfig::NOBODY => false,
            FieldsConfig::MANAGER => $access_level >= Authentication::ACCESS_MANAGER,
            FieldsConfig::STAFF => $access_level >= Authentication::ACCESS_STAFF,
            FieldsConfig::ADMIN => $access_level >= Authentication::ACCESS_ADMIN,
            default => true
        };
    }

    /**
     * Get field id
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Is field required?
     */
    public function isRequired(): bool
    {
        return $this->required;
    }

    /**
     * Get field's width in forms
     */
    public function getWidthInForms(): ?int
    {
        return $this->width_in_forms;
    }

    /**
     * Get field width
     */
    public function getWidth(): ?int
    {
        return $this->width;
    }

    /**
     * Get field height
     */
    public function getHeight(): ?int
    {
        return $this->height;
    }

    /**
     * Does current field take several occurrences?
     *
     * A repeat of zero means as many occurrences as wanted; a null or single
     * one means the field takes a single occurrence.
     */
    public function isRepeatable(): bool
    {
        return $this->isMultiValued() && ($this->repeat === 0 || $this->repeat > 1);
    }

    /**
     * Get fields repetitions
     */
    public function getRepeat(): ?int
    {
        return $this->repeat;
    }

    /**
     * Get field min size
     */
    public function getMinSize(): ?int
    {
        return $this->min_size;
    }

    /**
     * Get field size
     */
    public function getSize(): ?int
    {
        return $this->size;
    }

    /**
     * Get field specifications
     */
    public function getSpecifications(): FieldSpecifications
    {
        return $this->specifications;
    }

    /**
     * Get field index
     */
    public function getIndex(): ?int
    {
        return $this->index;
    }

    /**
     * Get field information
     */
    public function getInformation(): string
    {
        return $this->information ?? '';
    }

    /**
     * Does the field information have to be displayed above input?
     */
    public function hasInformationAbove(): bool
    {
        return $this->information_above;
    }

    /**
     * Retrieve forms names
     *
     * @return array<string,string>
     */
    public static function getFormsNames(): array
    {
        return [
            'adh'       => _T("Members"),
            'contrib'   => _T("Contributions"),
            'trans'     => _T("Transactions"),
            'prefs'     => _T("Settings")
        ];
    }

    /**
     * Retrieve form name
     *
     * @param string $form_name Form name
     */
    public static function getFormTitle(string $form_name): string
    {
        $names = self::getFormsNames();
        return $names[$form_name];
    }

    /**
     * Get form
     */
    public function getForm(): string
    {
        return $this->form;
    }

    /**
     * Get field values
     *
     * @param bool $imploded Whether to implode values
     *
     * @return ($imploded is true ? string|false : array<string>|false)
     */
    public function getValues(bool $imploded = false): array|string|false
    {
        if (!is_array($this->values)) {
            return false;
        }
        if ($imploded === true) {
            return implode("\n", $this->values);
        } else {
            return $this->values;
        }
    }

    /**
     * Check posted values validity
     *
     * @param array<string,mixed> $values All values to check, basically the $_POST array
     *                                    after sending the form
     */
    public function check(array $values): bool
    {
        $this->errors = [];
        $this->warnings = [];

        $this->checkName($values);
        $this->checkPermission($values);

        if (!isset($this->id)) {
            $this->checkForm($values);
        }

        $this->required = isset($values['field_required']) ? $values['field_required'] == 1 : false;

        $this->width_in_forms = (int)($values['field_width_in_forms'] ?? 1);

        if (count($this->errors) === 0 && $this->isDuplicate()) {
            $this->errors[] = _T("- Field name already used.");
        }

        $this->checkDimensions($values);

        if ($this->isMultiValued()) {
            $this->checkRepeat($values);
        }

        if (isset($values['field_information']) && trim((string)$values['field_information']) != '') {
            $this->information = Html::clean((string)$values['field_information']);
        }

        $this->information_above = (bool)($values['field_information_above'] ?? false);

        if ($this->hasFixedValues() && isset($values['fixed_values'])) {
            $this->setFixedValues((string)$values['fixed_values']);
        }

        if (!isset($this->id)) {
            $this->index = $this->getNewIndex();
        }

        return count($this->errors) === 0;
    }

    /**
     * Check field name
     *
     * @param array<string,mixed> $values All values to check
     */
    private function checkName(array $values): void
    {
        if (!isset($values['field_name']) || trim((string)$values['field_name']) === '') {
            $this->errors[] = _T('Missing required field name!');
            return;
        }

        if ($this->old_name === null && $this->name !== null && $this->name != $values['field_name']) {
            $this->old_name = $this->name;
        }
        $this->name = $values['field_name'];
    }

    /**
     * Check field permission
     *
     * @param array<string,mixed> $values All values to check
     */
    private function checkPermission(array $values): void
    {
        if (!isset($values['field_perm']) || $values['field_perm'] === '') {
            $this->errors[] = _T('Missing required field permissions!');
        } elseif (in_array($values['field_perm'], array_keys(self::getPermissionsList()))) {
            $this->permission = (int)$values['field_perm'];
        } else {
            $this->errors[] = _T('Unknown permission!');
        }
    }

    /**
     * Check form of a new field
     *
     * @param array<string,mixed> $values All values to check
     */
    private function checkForm(array $values): void
    {
        if (!isset($values['form_name']) || $values['form_name'] == '') {
            $this->errors[] = _T('Missing required form!');
        } elseif (in_array($values['form_name'], array_keys(self::getFormsNames()))) {
            $this->form = $values['form_name'];
        } else {
            $this->errors[] = _T('Unknown form!');
        }
    }

    /**
     * Check dimensions the field type has
     *
     * @param array<string,mixed> $values All values to check
     */
    private function checkDimensions(array $values): void
    {
        if ($this->hasWidth()) {
            $this->checkDimension($values, 'width', _T("- Width must be a positive integer!"));
        }

        if ($this->hasHeight()) {
            $this->checkDimension($values, 'height', _T("- Height must be a positive integer!"));
        }

        if ($this->hasSize()) {
            $this->checkDimension($values, 'size', _T("- Size must be a positive integer!"));
        }

        if ($this->hasMinSize()) {
            $this->checkDimension($values, 'min_size', _T("- Min size must be a positive integer!"));
        }

        if (
            $this->hasMinSize() && $this->min_size !== null && $this->hasSize() && $this->size !== null && $this->min_size > $this->size
        ) {
            $this->errors[] = _T("- Min size must be lower than size!");
        }
    }

    /**
     * Check a dimension: empty, or a positive integer
     *
     * @param array<string,mixed>                $values All values to check
     * @param 'width'|'height'|'size'|'min_size' $prop   Property name; posted as field_ followed by its name
     * @param string                             $error  Error message when not a positive integer
     */
    private function checkDimension(array $values, string $prop, string $error): void
    {
        $key = 'field_' . $prop;
        if (empty($values[$key]) && !is_numeric($values[$key] ?? null)) {
            $this->$prop = null;
        } elseif (!is_numeric($values[$key]) || $values[$key] <= 0) {
            $this->errors[] = $error;
        } else {
            $this->$prop = (int)$values[$key];
        }
    }

    /**
     * Check repeat
     *
     * @param array<string,mixed> $values All values to check
     */
    private function checkRepeat(array $values): void
    {
        if (!isset($values['field_repeat']) || trim((string)$values['field_repeat']) === '') {
            $this->repeat = null;
        } elseif (!is_numeric($values['field_repeat'])) {
            $this->errors[] = _T("- Repeat must be an integer!");
        } else {
            $this->repeat = (int)$values['field_repeat'];
        }
    }

    /**
     * Set fixed values, one per line; size grows to fit the longest one
     *
     * @param string $posted Posted fixed values
     */
    private function setFixedValues(string $posted): void
    {
        $fixed_values = [];
        foreach (explode("\n", $posted) as $val) {
            $val = trim($val);
            $len = mb_strlen($val);
            if ($len > 0) {
                $fixed_values[] = $val;
                if ($len > $this->size) {
                    $this->old_size ??= $this->size;
                    $this->size = $len;
                }
            }
        }

        $this->values = $fixed_values;
        if ($this->specifications instanceof ChoiceSpecifications) {
            $this->specifications->setChoices($fixed_values);
        }
    }

    /**
     * Store the field type
     *
     * @param array<string,mixed> $values All values to check, basically the $_POST array
     *                                    after sending the form
     */
    public function store(array $values): bool
    {
        if (!$this->check($values)) {
            Analog::log(
                'Store dynamic field #' . ($this->getId() ?? 'new') . ': invalid values. ' . implode(' ', $this->errors),
                Analog::INFO
            );
            return false;
        }

        $isnew = (!isset($this->id));
        if ($this->old_name !== null) {
            $this->renameTranslation($this->old_name, $this->getTranslationKey(), !empty($values['keep_translations']));
        }

        try {
            $specifications = (isset($this->specifications)) ? json_encode($this->specifications) : new Expression('NULL');
            $values = [
                'field_name'              => strip_tags((string)$this->name),
                'field_perm'              => $this->permission,
                'field_required'          => $this->required,
                'field_width_in_forms'    => $this->width_in_forms,
                'field_width'             => $this->width ?? new Expression('NULL'),
                'field_height'            => $this->height ?? new Expression('NULL'),
                'field_min_size'          => $this->min_size ?? new Expression('NULL'),
                'field_size'              => $this->size ?? new Expression('NULL'),
                'field_repeat'            => $this->repeat ?? new Expression('NULL'),
                'field_form'              => $this->form,
                'field_index'             => $this->index,
                'field_information'       => $this->information ?? new Expression('NULL'),
                'field_information_above' => $this->information_above,
                'field_specifications'    => $specifications
            ];

            if (!$isnew) {
                $update = $this->zdb->update(self::TABLE);
                $update->set($values)->where([self::PK => $this->id]);
                $this->zdb->execute($update);
            } else {
                $values['field_type'] = $this->getType();
                $insert = $this->zdb->insert(self::TABLE);
                $insert->values($values);
                $this->zdb->execute($insert);

                $this->id = $this->zdb->getLastGeneratedValue($this);

                if ($this->name != '') {
                    $this->addTranslation($this->name);
                }
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred storing field', Analog::ERROR);
            $this->errors[] = _T("An error occurred storing the field.");
        }

        return count($this->errors) === 0;
    }

    /**
     * Get new index
     */
    protected function getNewIndex(): int
    {
        $select = $this->zdb->select(self::TABLE);
        $select->columns(
            [
                'idx' => new \Laminas\Db\Sql\Expression('COUNT(*) + 1')
            ]
        );
        $select->where(['field_form' => $this->form]);
        $result = $this->zdb->executeRow($select);
        $idx = $result->idx;
        return (int)$idx;
    }

    /**
     * Is field duplicated?
     */
    public function isDuplicate(): bool
    {
        //let's consider field is duplicated, in case of future errors
        $duplicated = true;
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->columns(
                [
                    'cnt' => new \Laminas\Db\Sql\Expression('COUNT(' . self::PK . ')')
                ]
            )->where(
                [
                    'field_form' => $this->form,
                    'field_name' => $this->name
                ]
            );

            if (isset($this->id)) {
                $select->where->addPredicate(
                    new PredicateExpression(
                        'field_id NOT IN (?)',
                        [$this->id]
                    )
                );
            }

            $result = $this->zdb->executeRow($select);
            $dup = $result->cnt;
            if (!$dup > 0) {
                $duplicated = false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred checking field duplicity', Analog::ERROR);
            throw $e;
        }
        return $duplicated;
    }

    /**
     * Move a dynamic field
     *
     * @param string $action What to do (one of self::MOVE_*)
     */
    public function move(string $action): bool
    {
        if ($action !== self::MOVE_UP && $action !== self::MOVE_DOWN) {
            throw new \RuntimeException(('Unknown action ' . $action));
        }

        try {
            $this->zdb->beginTransaction();

            $old_rank = $this->index ?? throw new LogicException('Dynamic field has no rank');

            $direction = $action == self::MOVE_UP ? -1 : 1;
            $new_rank = $old_rank + $direction;
            $update = $this->zdb->update(self::TABLE);
            $update->set([
                'field_index' => $old_rank
            ])->where([
                'field_index'   => $new_rank,
                'field_form'    => $this->form
            ]);
            $this->zdb->execute($update);

            $update = $this->zdb->update(self::TABLE);
            $update->set(
                [
                    'field_index' => $new_rank
                ]
            )->where(
                [
                    self::PK => $this->id
                ]
            );
            $this->zdb->execute($update);
            $this->zdb->commit();

            return true;
        } catch (Throwable $e) {
            $this->zdb->rollback();
            Logs::exception($e, 'Unable to change field ' . $this->id . ' rank', Analog::ERROR);
            return false;
        }
    }

    /**
     * Delete a dynamic field
     */
    public function remove(): bool
    {
        try {
            $this->zdb->beginTransaction();
            $old_rank = $this->index ?? throw new LogicException('Dynamic field has no rank');

            $update = $this->zdb->update(self::TABLE);
            $update->set(
                [
                    'field_index' => new \Laminas\Db\Sql\Expression('field_index-1')
                ]
            )->where
                ->greaterThan('field_index', $old_rank)
                ->equalTo('field_form', $this->form);
            $this->zdb->execute($update);

            //file names are built from the values: get them before they are removed
            $files = $this instanceof File ? File::getStoredFiles($this->zdb, $this->form, field: $this->id) : [];

            //remove associated values
            try {
                $delete = $this->zdb->delete(DynamicFieldsHandle::TABLE);
                $delete->where(
                    [
                        'field_id'      => $this->id,
                        'field_form'    => $this->form
                    ]
                );
                $this->zdb->execute($delete);
                $this->zdb->afterCommit(fn() => File::removeFiles($files));
            } catch (Throwable $e) {
                throw new \RuntimeException('Unable to remove associated values for field ' . $this->id . '!', $e->getCode(), $e);
            }

            //remove field type
            try {
                $delete = $this->zdb->delete(self::TABLE);
                $delete->where(
                    [
                        'field_id'      => $this->id,
                        'field_form'    => $this->form
                    ]
                );
                $this->zdb->execute($delete);
            } catch (Throwable $e) {
                throw new \RuntimeException('Unable to remove field type ' . $this->id . '!', $e->getCode(), $e);
            }

            if ($this->form === 'adh') {
                //remove field from members list
                $delete = $this->zdb->delete(FieldsConfig::TABLE);
                $delete->where(
                    [
                        'table_name'    => Adherent::TABLE,
                        'field_id'      => ListsConfig::DYNAMIC_PREFIX . $this->id
                    ]
                );
                $this->zdb->execute($delete);
            }

            $this->deleteTranslation($this->getTranslationKey());

            $this->zdb->commit();

            return true;
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                //because of DROP autocommit on mysql...
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred deleting field', Analog::ERROR);
            return false;
        }
    }

    /**
     * Retrieve fields types names
     *
     * @return array<int, string>
     */
    public static function getFieldsTypesNames(): array
    {
        return [
            self::SEPARATOR => _T("separator"),
            self::TEXT      => _T("free text"),
            self::LINE      => _T("single line"),
            self::CHOICE    => _T("choice"),
            self::DATE      => _T("date"),
            self::BOOLEAN   => _T("boolean"),
            self::FILE      => _T("file")
        ];
    }

    /**
     * Get errors
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Get warnings
     *
     * @return array<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Get value to display for a field
     *
     * @param mixed $value Raw value to get displayed
     */
    public function getDisplayValue(mixed $value): string
    {
        return (string)$value;
    }
}
