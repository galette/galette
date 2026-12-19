<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Galette\DynamicFields\File;
use Galette\DynamicFields\Separator;
use Laminas\Db\ResultSet\ResultSet;
use RuntimeException;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Laminas\Db\Adapter\Driver\StatementInterface;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\DynamicFields\DynamicField;
use Galette\Repository\DynamicFieldsSet;
use Galette\Interfaces\DynamicsInterface;
use Galette\Util\Html;

use function Safe\rename;
use function Safe\unlink;

/**
 * Dynamic fields handle, aggregating field descriptors and values
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class DynamicFieldsHandle
{
    public const string TABLE = 'dynamic_fields';
    public const string PK = 'item_id';

    /** @var DynamicField[] */
    private array $dynamic_fields = [];
    /** @var array<int, array<int, mixed>> */
    private array $current_values = [];
    private string $form_name;
    private ?int $item_id = null;

    /** @var array<string> */
    private array $errors = [];

    private StatementInterface $insert_stmt;
    private StatementInterface $update_stmt;
    private StatementInterface $delete_stmt;

    private bool $has_changed = false;

    /** @var array<int, array<int, int>> Occurrences moved on store, new index by former one, by field */
    private array $moved_indexes = [];
    private bool $files_moved = true;

    /**
     * Default constructor
     *
     * @param Db                 $zdb      Database instance
     * @param Login              $login    Login instance
     * @param ?DynamicsInterface $instance Object instance
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        ?DynamicsInterface $instance = null
    ) {
        if ($instance !== null) {
            $this->load($instance);
        }
    }

    /**
     * Load dynamic fields values for specified object
     *
     * @param DynamicsInterface $object Object instance
     */
    public function load(DynamicsInterface $object): bool
    {
        $this->form_name = $object->getFormName();

        try {
            $this->item_id = $object->getID();
            $fields = new DynamicFieldsSet($this->zdb, $this->login);
            $this->dynamic_fields = $fields->getList($this->form_name);

            $results = $this->getCurrentFields();

            if ($results->count() > 0) {
                foreach ($results as $f) {
                    $this->addCurrentValue($f, $object);
                }
                return true;
            } else {
                return false;
            }
        } catch (Throwable $e) {
            Logs::exception($e, __METHOD__, Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Add a stored value to current values
     *
     * @param ArrayObject<string, mixed> $f      Stored value
     * @param DynamicsInterface          $object Object values are loaded for
     */
    private function addCurrentValue(ArrayObject $f, DynamicsInterface $object): void
    {
        if (!isset($this->dynamic_fields[$f->{DynamicField::PK}])) {
            Analog::log(
                'Dynamic values found for ' . $object::class . ' #' . $this->item_id
                . '; but no dynamic field configured!',
                Analog::WARNING
            );
            return;
        }

        $field = $this->dynamic_fields[$f->{DynamicField::PK}];
        if ($field->hasFixedValues()) {
            $this->setChoiceText($field, $f);
        }
        $this->current_values[$f->{DynamicField::PK}][] = array_filter(
            (array)$f,
            static fn($k) => $k != DynamicField::PK,
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Set text of a stored choice
     *
     * @param DynamicField               $field Dynamic field
     * @param ArrayObject<string, mixed> $f     Stored value
     */
    private function setChoiceText(DynamicField $field, ArrayObject $f): void
    {
        $choices = $field->getValues() ?: [];
        if (isset($choices[$f->field_val])) {
            $f->text_val = $choices[$f->field_val];
            return;
        }

        $idx = array_search($f->field_val, $choices);
        if ($idx !== false) {
            //text has been stored (from CSV import?), but we want the index
            $f->text_val = $f->field_val;
            $f->field_val = $idx;
        } else {
            //something went wrong here :(
            Analog::log(
                'Dynamic choice value "' . $f->field_val . '" does not exists!',
                Analog::WARNING
            );
            $f->text_val = $f->field_val;
        }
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
     * Get fields
     *
     * @return array<int, DynamicField>
     */
    public function getFields(): array
    {
        return $this->dynamic_fields;
    }

    /**
     * Get fields for search pages
     *
     * @return array<int, DynamicField>
     */
    public function getSearchFields(): array
    {
        $dynamics = $this->dynamic_fields;

        foreach ($dynamics as $key => $field) {
            if ($field instanceof Separator || $field instanceof File) {
                unset($dynamics[$key]);
            }
        }

        return $dynamics;
    }

    /**
     * Get values
     *
     * @param int $field Field ID
     *
     * @return array<int, array<string, mixed>>
     */
    public function getValues(int $field): array
    {
        if (!isset($this->current_values[$field])) {
            $this->current_values[$field][] = [
                'item_id'       => $this->item_id,
                'field_form'    => $this->dynamic_fields[$field]->getForm(),
                'val_index'     => 1,
                'field_val'     => '',
                'is_new'        => true
            ];
        }
        return $this->current_values[$field];
    }

    /**
     * Get the indexes of the occurrences currently held for a field
     *
     * Unlike getValues(), this does not create a pristine occurrence for a field
     * that has none.
     *
     * @param int $field Field ID
     *
     * @return array<int>
     */
    public function getValueIndexes(int $field): array
    {
        $indexes = [];
        foreach ($this->current_values[$field] ?? [] as $value) {
            $indexes[] = (int)$value['val_index'];
        }

        return $indexes;
    }

    /**
     * Set field value
     *
     * @param ?int       $item  Item ID
     * @param int        $field Field ID
     * @param int        $index Value index
     * @param string|int $value Value
     */
    public function setValue(?int $item, int $field, int $index, string|int $value): void
    {
        $idx = $index - 1;
        $input = [
            'item_id'       => $item,
            'field_form'    => $this->dynamic_fields[$field]->getForm(),
            'val_index'     => $index,
            //member forms and lists render the value with |raw
            'field_val'     => is_string($value) ? Html::clean($value) : $value,
        ];

        //getValues() gives fields without value a new occurrence: it is still to be inserted
        if (!isset($this->current_values[$field][$idx]) || isset($this->current_values[$field][$idx]['is_new'])) {
            $input['is_new'] = true;
        }

        $this->current_values[$field][$idx] = $input;
    }

    /**
     * Unset field value
     *
     * @param int $field Field ID
     * @param int $index Value index
     */
    public function unsetValue(int $field, int $index): void
    {
        $idx = $index - 1;
        if (isset($this->current_values[$field][$idx])) {
            unset($this->current_values[$field][$idx]);
        }
    }

    /**
     * Store values
     *
     * @param ?int $item_id     Current item id to use (will be used if current item_id is 0)
     * @param bool $transaction True if a transaction already exists
     */
    public function storeValues(?int $item_id = null, bool $transaction = false): bool
    {
        try {
            if ($item_id !== null && ($this->item_id === null || $this->item_id === 0)) {
                $this->item_id = $item_id;
            }
            if (!$transaction) {
                $this->zdb->beginTransaction();
            }

            $this->handleRemovals();

            foreach ($this->current_values as $field_id => $values) {
                foreach ($values as $idx => $value) {
                    $this->storeValue($field_id, $value);
                    //stored now: a later store updates it
                    unset($this->current_values[$field_id][$idx]['is_new']);
                }
            }

            if (!$transaction) {
                $this->zdb->commit();
            }
            return true;
        } catch (Throwable $e) {
            if (!$transaction) {
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred storing dynamic field. Form name: ' . $this->form_name);
            throw $e;
        } finally {
            unset(
                $this->update_stmt,
                $this->insert_stmt
            );
        }
    }

    /**
     * Store a single value
     *
     * @param int                 $field_id Dynamic field id
     * @param array<string,mixed> $value    Value to store
     */
    private function storeValue(int $field_id, array $value): void
    {
        $value[DynamicField::PK] = $field_id;
        if ($value['item_id'] == 0) {
            $value['item_id'] = $this->item_id;
        }

        if (isset($value['is_new'])) {
            unset($value['is_new']);
            $this->getInsertStatement()->execute($value);
            $this->has_changed = true;
        } else {
            $params = [
                'field_val' => $value['field_val'],
                'val_index' => $value['val_index'],
                'item_id'   => $value['item_id'],
                'field_id'  => $value['field_id'],
                'field_form' => $value['field_form'],
                'old_val_index' => $value['old_val_index'] ?? $value['val_index'] //:old_val_index
            ];
            $this->getUpdateStatement()->execute($params);
            $this->has_changed = true;
        }
    }

    /**
     * Get (and prepare if not done yet) insert statement
     */
    private function getInsertStatement(): StatementInterface
    {
        if (!isset($this->insert_stmt)) {
            $insert = $this->zdb->insert(self::TABLE);
            $insert->values([
                'item_id'       => ':item_id',
                'field_id'      => ':field_id',
                'field_form'    => ':field_form',
                'val_index'     => ':val_index',
                'field_val'     => ':field_val'
            ]);
            $this->insert_stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);
        }
        return $this->insert_stmt;
    }

    /**
     * Get (and prepare if not done yet) update statement
     */
    private function getUpdateStatement(): StatementInterface
    {
        if (!isset($this->update_stmt)) {
            $update = $this->zdb->update(self::TABLE);
            $update->set([
                'field_val'     => ':field_val',
                'val_index'     => ':val_index'
            ])->where([
                'item_id'       => ':item_id',
                'field_id'      => ':field_id',
                'field_form'    => ':field_form',
                'val_index'     => ':old_val_index'
            ]);
            $this->update_stmt = $this->zdb->sql->prepareStatementForSqlObject($update);
        }
        return $this->update_stmt;
    }

    /**
     * Handle values that have been removed
     */
    private function handleRemovals(): void
    {
        $fields = new DynamicFieldsSet($this->zdb, $this->login);
        $this->dynamic_fields = $fields->getList($this->form_name);

        $fromdb = $this->getStoredValues();

        if (!count($fromdb)) {
            //no entry in database, nothing to do.
            return;
        }

        foreach ($this->current_values as $field_id => $values) {
            foreach ($values as $value) {
                $key = $field_id . '_' . $value['val_index'];
                if (isset($fromdb[$key])) {
                    unset($fromdb[$key]);
                }
            }
        }

        if (!count($fromdb)) {
            return;
        }

        //files are removed and renumbered once the removal is committed, in the same order
        $file_operations = [];
        foreach ($fromdb as $entry) {
            array_push($file_operations, ...$this->removeStoredValue($entry));
        }
        if (count($file_operations)) {
            $this->scheduleFileOperations($file_operations);
        }
        $this->has_changed = true;
    }

    /**
     * Get values stored in database for current item
     *
     * @return array<string, array<string, mixed>> Values keys, indexed on field id and value index
     */
    private function getStoredValues(): array
    {
        $results = $this->getCurrentFields();

        $fromdb = [];
        if ($results->count() > 0) {
            foreach ($results as $result) {
                $fromdb[$result->field_id . '_' . $result->val_index] = [
                    'item_id'       => $this->item_id,
                    'field_form'    => $this->form_name,
                    'field_id'      => $result->field_id,
                    'val_index'     => $result->val_index
                ];
            }
        }
        return $fromdb;
    }

    /**
     * Remove a stored value, and renumber following ones
     *
     * @param array<string, mixed> $entry Stored value keys
     *
     * @return array<int, callable> Files operations
     */
    private function removeStoredValue(array $entry): array
    {
        if (!isset($this->delete_stmt)) {
            $delete = $this->zdb->delete(self::TABLE);
            $delete->where([
                'item_id'       => ':item_id',
                'field_form'    => ':field_form',
                'field_id'      => ':field_id',
                'val_index'     => ':val_index'
            ]);
            $this->delete_stmt = $this->zdb->sql->prepareStatementForSqlObject($delete);
        }
        $this->delete_stmt->execute($entry);

        $file_operations = [];
        $field_id = $entry['field_id'];
        $field = $this->dynamic_fields[$field_id] ?? null;
        if ($field instanceof File) {
            //the file on disk is named after the value index
            $file_operations[] = fn() => $this->removeFile($field, (int)$entry['val_index']);
        }
        //update val index
        if (
            isset($this->current_values[$field_id])
            && count($this->current_values[$field_id])
        ) {
            $val_index = (int)$entry['val_index'];
            foreach ($this->current_values[$field_id] as &$current) {
                if ((int)$current['val_index'] === $val_index + 1) {
                    //the index the form posted, before any move
                    $original = $current['original_val_index'] ?? (int)$current['val_index'];
                    $current['original_val_index'] = $original;
                    $current['val_index'] = $val_index;
                    $this->moved_indexes[(int)$field_id][$original] = $val_index;
                    ++$val_index;
                    $current['old_val_index'] = $val_index;
                    if ($field instanceof File) {
                        $file_operations[] = fn() => $this->moveFile($field, $val_index, $val_index - 1);
                    }
                }
            }
        }
        return $file_operations;
    }

    /**
     * Run files operations once removals are committed
     *
     * @param array<int, callable> $file_operations Files operations
     *
     * @throws RuntimeException when files directory is not writable
     */
    private function scheduleFileOperations(array $file_operations): void
    {
        //once committed, values could no longer be restored if files cannot be renumbered
        if (!is_writable(GALETTE_FILES_PATH)) {
            throw new RuntimeException(
                'Files directory ' . GALETTE_FILES_PATH . ' is not writable, dynamic files cannot be updated.'
            );
        }
        $this->files_moved = false;
        $this->zdb->afterCommit(function () use ($file_operations): void {
            //stop on first failure: going on would overwrite files that have not been moved
            try {
                foreach ($file_operations as $operation) {
                    $operation();
                }
                $this->files_moved = true;
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to update files of removed dynamic fields values');
            }
        });
    }

    /**
     * Remove the file stored for a dynamic file field occurrence
     *
     * @param File $field     Field descriptor
     * @param int  $val_index Value index
     */
    private function removeFile(File $field, int $val_index): void
    {
        $filename = $field->getFilePath((int)$this->item_id, $val_index);
        if ($filename !== null) {
            unlink($filename);
        }
    }

    /**
     * Move the file stored for a dynamic file field occurrence to another index
     *
     * @param File $field Field descriptor
     * @param int  $from  Current value index
     * @param int  $to    New value index
     */
    private function moveFile(File $field, int $from, int $to): void
    {
        $filename = $field->getFilePath((int)$this->item_id, $from);
        if ($filename !== null) {
            rename($filename, GALETTE_FILES_PATH . $field->getFileName((int)$this->item_id, $to));
        }
    }

    /**
     * Get the occurrences moved when removed ones were dropped on store
     *
     * Files are sent after values are stored: an upload replacing an occurrence
     * that moved goes to its new index.
     *
     * @return array<int, array<int, int>> New index by former one, by field
     */
    public function getMovedIndexes(): array
    {
        return $this->moved_indexes;
    }

    /**
     * Do files on disk follow the occurrences moved on store?
     *
     * Files are moved once values are committed: if that failed, a file may
     * still be at the index another occurrence moved to.
     */
    public function areFilesMoved(): bool
    {
        return $this->files_moved;
    }

    /**
     * Is there any change in dynamic fields?
     */
    public function hasChanged(): bool
    {
        return $this->has_changed;
    }

    /**
     * Remove values
     *
     * @param ?int $item_id     Current item id to use (will be used if current item_id is 0)
     * @param bool $transaction True if a transaction already exists
     */
    public function removeValues(?int $item_id = null, bool $transaction = false): bool
    {
        try {
            if ($item_id !== null && ($this->item_id === null || $this->item_id === 0)) {
                $this->item_id = $item_id;
            }
            if (!$transaction) {
                $this->zdb->beginTransaction();
            }

            //file names are built from the values: get them before they are removed
            $files = File::getStoredFiles($this->zdb, $this->form_name, [(int)$this->item_id]);

            $delete = $this->zdb->delete(self::TABLE);
            $delete->where(
                [
                    'item_id'       => $this->item_id,
                    'field_form'    => $this->form_name
                ]
            );
            $this->zdb->execute($delete);
            //files are not part of the transaction: wait for its owner to commit
            $this->zdb->afterCommit(fn() => File::removeFiles($files));

            if (!$transaction) {
                $this->zdb->commit();
            }
            return true;
        } catch (Throwable $e) {
            if (!$transaction) {
                $this->zdb->rollback();
            }
            Logs::exception($e, 'An error occurred removing dynamic field. Form name: ' . $this->form_name);
            throw $e;
        }
    }

    /**
     * Get current fields resultset
     */
    protected function getCurrentFields(): ResultSet
    {
        $select = $this->zdb->select(self::TABLE, 'd');
        $select->join(
            ['t' => PREFIX_DB . DynamicField::TABLE],
            'd.' . DynamicField::PK . '=t.' . DynamicField::PK,
            ['field_id']
        )->where(
            [
                'item_id'       => $this->item_id,
                'd.field_form'  => $this->form_name
            ]
        );

        /** only load values for accessible fields*/
        $accessible_fields = [];
        $access_level = $this->login->getAccessLevel();

        foreach ($this->dynamic_fields as $field) {
            if ($field->isAccessible($access_level)) {
                $accessible_fields[] = $field->getId();
            }
        }

        if (!count($accessible_fields)) {
            //no field to see: the values of hidden ones must not be loaded,
            //nor removed on store as if they had been dropped from the form
            return (new ResultSet())->initialize([]);
        }
        $select->where->in('d.' . DynamicField::PK, $accessible_fields);

        //occurrences are numbered, they must come back in order
        $select->order('val_index ASC');

        return $this->zdb->execute($select);
    }
}
