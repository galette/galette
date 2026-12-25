<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Features;

use Galette\Core\Authentication;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Repository\DynamicFieldsSet;
use Psr\Http\Message\UploadedFileInterface;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\DynamicFields\DynamicField;
use Galette\DynamicFields\File;
use Galette\DynamicFields\Date;
use Galette\DynamicFields\Boolean;
use Galette\DynamicFields\Choice;
use Galette\Entity\DynamicFieldsHandle;
use Galette\Entity\FieldsConfig;
use Galette\Helpers\ChecksHelper;
use Galette\IO\UnsafeFiles;
use Galette\IO\UploadExtensions;
use Galette\IO\UploadSize;
use Galette\Util\Filesize;
use LogicException;

use function Safe\class_parents;
use function Safe\preg_grep;

/**
 * Dynamics fields trait
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

trait Dynamics
{
    use ChecksHelper;
    use Dependencies;

    protected string $name_pattern = 'info_field_';

    protected DynamicFieldsHandle $dynamics;

    /**
     * Load dynamic fields for member
     */
    private function loadDynamicFields(): void
    {
        $this->dynamics = new DynamicFieldsHandle($this->zdb, $this->getDynamicsLogin(), $this);
    }

    /**
     * Get login dynamic fields are checked against
     */
    abstract private function getDynamicsLogin(): Login;

    /**
     * Get preferences uploaded files are checked against
     */
    abstract private function getDynamicsPreferences(): Preferences;

    /**
     * Get dynamic fields
     */
    public function getDynamicFields(): DynamicFieldsHandle
    {
        if (empty($this->dynamics)) {
            $this->loadDynamicFields();
        }
        return $this->dynamics;
    }

    /**
     * Extract posted values for dynamic fields
     *
     * Errors go to the object errors; the result is false as well when a value
     * is wrong or a required one is missing, and, without any error, when nothing
     * at all is posted.
     *
     * @param array<string, mixed>                  $post     Posted values
     * @param array<string,int|bool>                $required Array of required fields
     * @param array<string>                         $disabled Array of disabled fields
     * @param ?array<string, UploadedFileInterface> $files    Uploaded files, given when the whole form is posted; otherwise required files, and required fields the post lacks, are not checked
     */
    protected function dynamicsCheck(array $post, array $required, array $disabled, ?array $files = null): bool
    {
        if (!isset($this->dynamics)) {
            $this->loadDynamicFields();
        }

        //a form may only hold files
        if ($post === [] && ($files ?? []) === []) {
            return false;
        }

        $fields = $this->dynamics->getFields();
        //fields the object does not use, or current login can only read: posted
        //values are ignored, stored ones are kept
        $used_fields = array_filter(
            $fields,
            fn(DynamicField $field): bool => !$this->isDynamicFieldIgnored($field)
        );

        $dynamic_fields = array_filter(
            $this->getPostedDynamicFields($post, $disabled),
            fn(array $dfield_values): bool => isset($used_fields[(int)$dfield_values['field_id']])
        );
        $dynamic_fields = $this->addMissingDynamicBooleans($used_fields, $disabled, $dynamic_fields);

        //a repeatable field is required as a whole: one filled occurrence is enough,
        //and a field that is missing it is reported once, not once per occurrence
        $posted_values = [];
        foreach ($dynamic_fields as $dfield_values) {
            $posted_values[(int)$dfield_values['field_id']][(int)$dfield_values['val_index']]
                = $dfield_values['value'];
        }

        $this->dropRemovedDynamicOccurrences($fields, $posted_values);

        $valid = true;
        $missing = $this->checkRequiredDynamicValues($fields, $posted_values);
        if ($files !== null) {
            //the whole form is posted: a required field it lacks is missing as well
            $missing += $this->checkRequiredUnpostedDynamicValues($used_fields, $posted_values, $disabled);

            //files are stored once the object is: check them before
            $failed = [];
            $received = [];
            foreach ($this->getDynamicUploads($files) as [$field_id, $field, $file]) {
                if (!isset($used_fields[$field_id])) {
                    //ignored, as it will be when files are stored
                    continue;
                }
                $error = $this->checkDynamicUpload($field, $file);
                if ($error === null) {
                    $received[$field_id] = true;
                } else {
                    $valid = false;
                    $failed[$field_id] = true;
                    $this->errors[] = $error;
                }
            }
            //a failed upload is reported already
            $missing += $this->checkRequiredDynamicFiles(
                array_diff_key($used_fields, $failed),
                $posted_values,
                $received
            );
        }

        return $this->setDynamicValues($fields, $dynamic_fields, $missing) && $valid && $missing === [];
    }

    /**
     * Extract dynamic fields values from posted data
     *
     * @param array<string, mixed> $post     Posted values
     * @param array<string>        $disabled Array of disabled fields
     *
     * @return array<string, array<string, mixed>> Values, with their field ID and value index, by posted name
     */
    private function getPostedDynamicFields(array $post, array $disabled): array
    {
        $dynamic_fields = [];
        //posted fields
        foreach ($post as $key => $value) {
            // if the field is enabled, and match patterns check it
            if (isset($disabled[$key]) || substr($key, 0, 11) != $this->name_pattern) {
                continue;
            }

            [$field_id, $val_index] = explode('_', str_replace($this->name_pattern, '', $key));
            if (!is_numeric($field_id)) {
                continue;
            }

            //a multiple choice posts all its picked values at once, one occurrence each
            if ($val_index === Choice::MULTIPLE_VALUES && is_array($value)) {
                $dynamic_fields = array_merge(
                    $dynamic_fields,
                    $this->getPostedDynamicChoices($field_id, $value)
                );
                continue;
            }

            if (!is_numeric($val_index)) {
                continue;
            }

            $dynamic_fields[$key] = [
                'value'     => $value,
                'field_id'  => $field_id,
                'val_index' => $val_index
            ];
        }
        return $dynamic_fields;
    }

    /**
     * Extract values of a multiple choice field, one occurrence per picked value
     *
     * @param string       $field_id Field ID
     * @param array<mixed> $value    Picked values
     *
     * @return array<string, array<string, mixed>> Values, with their field ID and value index, by posted name
     */
    private function getPostedDynamicChoices(string $field_id, array $value): array
    {
        $dynamic_fields = [];
        $picked = array_values(array_unique(array_filter(
            array_map(strval(...), $value),
            fn(string $val): bool => trim($val) !== ''
        )));
        //nothing picked still posts the field, so that stored values are dropped
        foreach ($picked ?: [''] as $position => $val) {
            $dynamic_fields[$this->name_pattern . $field_id . '_' . ($position + 1)] = [
                'value'     => $val,
                'field_id'  => $field_id,
                'val_index' => $position + 1
            ];
        }
        return $dynamic_fields;
    }

    /**
     * Add boolean fields missing from posted values (unchecked checkboxes are not posted)
     *
     * @param array<int, DynamicField>            $fields         Dynamic fields
     * @param array<string>                       $disabled       Array of disabled fields
     * @param array<string, array<string, mixed>> $dynamic_fields Posted values
     *
     * @return array<string, array<string, mixed>>
     */
    private function addMissingDynamicBooleans(array $fields, array $disabled, array $dynamic_fields): array
    {
        //some fields may be missing in posted values (checkboxes)
        foreach ($fields as $field) {
            $pattern = '/' . $this->name_pattern . $field->getId() . '_(\d)/';
            if (
                $field instanceof Boolean
                && !isset($disabled[$this->name_pattern . $field->getId() . '_1'])
                && !preg_grep($pattern, array_keys($dynamic_fields))
            ) {
                $dynamic_fields[$this->name_pattern . $field->getId() . '_1'] = [
                    'value'     => '',
                    'field_id'  => $field->getId(),
                    'val_index' => 1
                ];
            }
        }
        return $dynamic_fields;
    }

    /**
     * Drop stored occurrences that are no longer posted
     *
     * @param array<int, DynamicField>      $fields        Dynamic fields
     * @param array<int, array<int, mixed>> $posted_values Posted values, by field and value index
     */
    private function dropRemovedDynamicOccurrences(array $fields, array $posted_values): void
    {
        //an occurrence removed from the form is no longer posted; drop what is gone.
        //files are left out: they travel apart, and have their own delete control.
        foreach ($posted_values as $field_id => $values) {
            if ($fields[$field_id] instanceof File) {
                continue;
            }
            foreach ($this->dynamics->getValueIndexes($field_id) as $val_index) {
                if (!isset($values[$val_index])) {
                    $this->dynamics->unsetValue($field_id, $val_index);
                }
            }
        }
    }

    /**
     * Check required fields have at least one filled occurrence, files excepted
     *
     * @param array<int, DynamicField>      $fields        Dynamic fields
     * @param array<int, array<int, mixed>> $posted_values Posted values, by field and value index
     *
     * @return array<int, true> Missing fields IDs, as keys
     */
    private function checkRequiredDynamicValues(array $fields, array $posted_values): array
    {
        $missing = [];
        foreach ($posted_values as $field_id => $values) {
            //a posted file value is its delete control, not a value
            if (!$this->isDynamicFieldRequired($fields[$field_id]) || $fields[$field_id] instanceof File) {
                continue;
            }
            foreach ($values as $value) {
                if ($value !== null && trim((string)$value) !== '') {
                    continue 2;
                }
            }
            $missing[$field_id] = true;
            $this->errors[] = sprintf(
                //TRANS: parameter is a field name
                _T('Missing required field %1$s'),
                $fields[$field_id]->getName(),
            );
        }
        return $missing;
    }

    /**
     * Check required fields the posted form lacks, files excepted
     *
     * @param array<int, DynamicField>      $fields        Dynamic fields
     * @param array<int, array<int, mixed>> $posted_values Posted values, by field and value index
     * @param array<string>                 $disabled      Array of disabled fields
     *
     * @return array<int, true> Missing fields IDs, as keys
     */
    private function checkRequiredUnpostedDynamicValues(array $fields, array $posted_values, array $disabled): array
    {
        $missing = [];
        foreach ($fields as $field_id => $field) {
            if (
                isset($posted_values[$field_id])
                || isset($disabled[$this->name_pattern . $field_id . '_1'])
                || $field instanceof File
                || !$field->hasData()
                || !$this->isDynamicFieldRequired($field)
            ) {
                continue;
            }
            $missing[$field_id] = true;
            $this->errors[] = sprintf(
                //TRANS: parameter is a field name
                _T('Missing required field %1$s'),
                $field->getName(),
            );
        }
        return $missing;
    }

    /**
     * Check required file fields hold a file
     *
     * @param array<int, DynamicField>      $fields        Dynamic fields
     * @param array<int, array<int, mixed>> $posted_values Posted values, by field and value index
     * @param array<int, true>              $received      IDs of the fields a file to store is uploaded for, as keys
     *
     * @return array<int, true> Missing fields IDs, as keys
     */
    private function checkRequiredDynamicFiles(array $fields, array $posted_values, array $received): array
    {
        $missing = [];
        foreach ($fields as $field_id => $field) {
            if (
                !$field instanceof File
                || !$this->isDynamicFieldRequired($field)
                || isset($received[$field_id])
                || $this->keepsDynamicFile($field_id, $posted_values[$field_id] ?? [])
            ) {
                continue;
            }
            $missing[$field_id] = true;
            $this->errors[] = sprintf(
                //TRANS: parameter is a field name
                _T('Missing required field %1$s'),
                $field->getName(),
            );
        }
        return $missing;
    }

    /**
     * Set posted values, leaving untouched fields that miss a required value
     *
     * @param array<int, DynamicField>            $fields         Dynamic fields
     * @param array<string, array<string, mixed>> $dynamic_fields Posted values
     * @param array<int, true>                    $missing        Missing fields IDs, as keys
     *
     * @return bool False if a date is invalid
     */
    private function setDynamicValues(array $fields, array $dynamic_fields, array $missing): bool
    {
        $valid = true;
        foreach ($dynamic_fields as $dfield_values) {
            $field_id = (int)$dfield_values['field_id'];
            $value = $dfield_values['value'];
            $val_index = (int)$dfield_values['val_index'];

            if (isset($missing[$field_id])) {
                //already reported, do not touch stored values
                continue;
            }

            if ($fields[$field_id] instanceof File) {
                //the delete checkbox: the occurrence goes away entirely, and the file
                //on disk goes with it once the values are stored
                $this->dynamics->unsetValue($field_id, $val_index);
                continue;
            }

            if ($fields[$field_id] instanceof Date && !empty(trim((string)$value))) {
                $date = $this->formatDynamicDate($fields[$field_id], $field_id, $value);
                if ($date === null) {
                    $valid = false;
                } else {
                    $value = $date;
                }
            }

            $this->setDynamicValue($field_id, $val_index, $value);
        }
        return $valid;
    }

    /**
     * Set a dynamic field value, or unset it when empty
     *
     * @param int   $field_id  Field ID
     * @param int   $val_index Value index
     * @param mixed $value     Value
     */
    private function setDynamicValue(int $field_id, int $val_index, mixed $value): void
    {
        //actual field value
        if ($value !== null && trim((string)$value) !== '') {
            $this->dynamics->setValue(
                item: $this->getID() ?? null,
                field: $field_id,
                index: $val_index,
                value: $value
            );
        } else {
            $this->dynamics->unsetValue($field_id, $val_index);
        }
    }

    /**
     * Convert a posted date to default format
     *
     * @param DynamicField $field    Dynamic field
     * @param int          $field_id Field ID
     * @param mixed        $value    Posted date
     *
     * @return ?string Date in default format, null (logged and reported) if invalid
     */
    private function formatDynamicDate(DynamicField $field, int $field_id, mixed $value): ?string
    {
        //check date format
        try {
            $d = \DateTime::createFromFormat(__("Y-m-d"), $value);
            if ($d === false) {
                //try with non localized date
                $d = \DateTime::createFromFormat("Y-m-d", $value);
                if ($d === false) {
                    throw new \Exception('Incorrect format');
                }
            }
            $derrors = \DateTime::getLastErrors();
            if (!empty($derrors['warning_count'])) {
                throw new \Exception(implode("\n", $derrors['warnings']));
            }
            //always store date with default format
            return $d->format('Y-m-d');
        } catch (Throwable $e) {
            Logs::exception(
                $e,
                'Wrong date format. field: ' . $field_id
                . ', value: ' . $value . ', expected fmt: '
                . __("Y-m-d"),
                Analog::INFO
            );
            $this->errors[] = sprintf(
                //TRANS: %1$s date format, %2$s is the field name
                _T('- Wrong date format (%1$s) for %2$s!'),
                __("Y-m-d"),
                $field->getName()
            );
            return null;
        }
    }

    /**
     * Is a dynamic field read only for current login?
     *
     * @param DynamicField $field Dynamic field
     */
    private function isReadOnlyDynamicField(DynamicField $field): bool
    {
        return $field->getPermission() == FieldsConfig::USER_READ
            && $this->getDynamicsLogin()->getAccessLevel() == Authentication::ACCESS_USER;
    }

    /**
     * Are posted values ignored for a dynamic field, and stored ones kept?
     *
     * @param DynamicField $field Dynamic field
     */
    private function isDynamicFieldIgnored(DynamicField $field): bool
    {
        return $this->isDynamicFieldHidden($field) || $this->isReadOnlyDynamicField($field);
    }

    /**
     * Does a file field keep a stored file once the form is stored?
     *
     * @param int               $field_id Field ID
     * @param array<int, mixed> $deleted  Posted delete controls, by occurrence
     */
    private function keepsDynamicFile(int $field_id, array $deleted): bool
    {
        if (count($this->dynamics->getValueIndexes($field_id))) {
            foreach ($this->dynamics->getValues($field_id) as $value) {
                if ((string)$value['field_val'] !== '' && !isset($deleted[(int)$value['val_index']])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Stores dynamic fields
     *
     * @param bool $transaction True if a transaction already exists
     */
    protected function dynamicsStore(bool $transaction = false): bool
    {
        if (!isset($this->dynamics)) {
            $this->loadDynamicFields();
        }
        $return = $this->dynamics->storeValues($this->getID(), $transaction);
        //@phpstan-ignore function.alreadyNarrowedType
        if (method_exists($this, 'updateModificationDate') && $this->dynamics->hasChanged()) {
            $this->updateModificationDate();
        }
        return $return;
    }

    /**
     * Store dynamic Files
     *
     * Errors go to the object errors: other values are already stored,
     * the user is to send the files again.
     *
     * @param array<UploadedFileInterface> $files Posted files
     */
    protected function dynamicsFiles(array $files): void
    {
        //occurrences may have moved when values were stored
        $moved = isset($this->dynamics) ? $this->dynamics->getMovedIndexes() : [];
        $files_moved = !isset($this->dynamics) || $this->dynamics->areFilesMoved();
        $this->loadDynamicFields();
        $stored = [];

        foreach ($this->getDynamicUploads($files) as [$field_id, $field, $file, $val_index]) {
            if ($this->isDynamicFieldIgnored($field)) {
                continue;
            }

            $error = $this->checkDynamicUpload($field, $file);
            if ($error !== null) {
                $this->errors[] = $error;
                continue;
            }

            if (!$files_moved && isset($moved[$field_id])) {
                //the new index may still be the one of another file on disk
                Analog::log(
                    'File not stored for field #' . $field_id . ', former ones have not been moved.',
                    Analog::ERROR
                );
                $this->errors[] = $this->getUnstoredFileError($field);
                continue;
            }

            if ($this->moveDynamicUpload($field_id, $field, $file, $moved[$field_id][$val_index] ?? $val_index)) {
                $stored[] = $field;
            }
        }

        if ($stored !== []) {
            $this->storeDynamicFilesValues($stored);
        }
    }

    /**
     * Move an uploaded file to its place, and set the value that refers to it
     *
     * @param int                   $field_id  Field ID
     * @param File                  $field     Dynamic file field
     * @param UploadedFileInterface $file      Uploaded file
     * @param int                   $val_index Occurrence
     *
     * @return bool False, with an object error, if the file cannot be moved
     */
    private function moveDynamicUpload(int $field_id, File $field, UploadedFileInterface $file, int $val_index): bool
    {
        $new_filename = $field->getFileName($this->getStoredID(), $val_index);
        Analog::log("new file: $new_filename", Analog::DEBUG);

        try {
            $file->moveTo(GALETTE_FILES_PATH . $new_filename);
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to store file ' . $new_filename);
            $this->errors[] = $this->getUnstoredFileError($field);
            return false;
        }

        $this->dynamics->setValue(
            $this->getStoredID(),
            $field_id,
            $val_index,
            $file->getClientFilename() ?? basename($new_filename)
        );
        return true;
    }

    /**
     * Store values of the files that have been moved, reporting them all on failure
     *
     * @param list<File> $fields Fields of the files
     */
    private function storeDynamicFilesValues(array $fields): void
    {
        try {
            $this->dynamicsStore();
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to store values of dynamic files');
            foreach ($fields as $field) {
                $this->errors[] = $this->getUnstoredFileError($field);
            }
        }
    }

    /**
     * Get the error for a valid file that could not be stored
     *
     * @param File $field Dynamic file field
     */
    private function getUnstoredFileError(File $field): string
    {
        return sprintf(
            //TRANS: parameter is a field name
            _T('File for %1$s could not be stored.'),
            $field->getName()
        );
    }

    /**
     * Get ID of the object dynamic files are stored for: their names are built from it
     */
    private function getStoredID(): int
    {
        return $this->getID() ?? throw new LogicException('Dynamic files can only be stored for a stored object');
    }

    /**
     * Get the files posted for file fields
     *
     * @param array<UploadedFileInterface> $files Posted files
     *
     * @return list<array{int, File, UploadedFileInterface, int}> Field ID, field, file and occurrence of each upload attempt
     */
    private function getDynamicUploads(array $files): array
    {
        if (!isset($this->dynamics)) {
            $this->loadDynamicFields();
        }
        $fields = $this->dynamics->getFields();

        $uploads = [];
        foreach ($files as $key => $file) {
            if (substr((string)$key, 0, 11) != $this->name_pattern) {
                continue;
            }

            [$field_id, $val_index] = explode('_', str_replace($this->name_pattern, '', (string)$key)) + [1 => ''];
            $field = $fields[(int)$field_id] ?? null;
            if (!is_numeric($field_id) || !is_numeric($val_index) || !$field instanceof File) {
                continue;
            }
            if ($file->getError() == UPLOAD_ERR_NO_FILE && $file->getClientFilename() == '') {
                //no upload attempt
                continue;
            }
            $uploads[] = [(int)$field_id, $field, $file, (int)$val_index];
        }
        return $uploads;
    }

    /**
     * Why an uploaded file cannot be stored: not fully received, extension, content or size
     *
     * @param File                  $field Dynamic file field
     * @param UploadedFileInterface $file  Uploaded file
     *
     * @return ?string Error message, null if the file can be stored
     */
    private function checkDynamicUpload(File $field, UploadedFileInterface $file): ?string
    {
        if ($file->getError() !== UPLOAD_ERR_OK) {
            Analog::log('file upload error: ' . $file->getError(), Analog::ERROR);
            return sprintf(
                //TRANS: parameter is a field name
                _T('File for %1$s has not been received, please send it again.'),
                $field->getName()
            );
        }

        $extensions = UploadExtensions::get($this->getDynamicsPreferences());
        if (!UploadExtensions::allows((string)$file->getClientFilename(), $extensions)) {
            Analog::log('Refused file ' . $file->getClientFilename() . ', its extension is not allowed.', Analog::ERROR);
            return str_replace(
                '%s',
                implode(', ', $extensions),
                _T("File extension is not allowed, only %s files are.")
            );
        }

        $uri = (string)$file->getStream()->getMetadata('uri');
        if (
            UnsafeFiles::hasUnsafeExtension((string)$file->getClientFilename())
            || (is_file($uri) && UnsafeFiles::hasUnsafeContent($uri))
        ) {
            Analog::log(
                'Refused file ' . $file->getClientFilename() . ', a web server could run it.',
                Analog::ERROR
            );
            return _T("File does not comply with requirements.");
        }

        //a field declaring no size of its own follows the preference
        $max_size = $field->getSize() ?: UploadSize::DynamicFiles->get($this->getDynamicsPreferences());
        if ($file->getSize() > $max_size * 1024) {
            Analog::log(
                'file too large: ' . Filesize::fromBytes((int)$file->getSize())
                . ', vs ' . Filesize::fromKilobytes($max_size) . ' allowed',
                Analog::ERROR
            );
            return sprintf(
                _T('File is too big. Maximum allowed size is %1$s'),
                Filesize::fromKilobytes($max_size)
            );
        }

        return null;
    }

    /**
     * Is a dynamic field hidden for this object?
     *
     * Objects that do not use every field of their form override it: hidden
     * fields are neither displayed nor checked, their stored values are kept.
     *
     * @param DynamicField $field Dynamic field
     */
    public function isDynamicFieldHidden(DynamicField $field): bool
    {
        return false;
    }

    /**
     * Is a dynamic field required for this object?
     *
     * Objects override it to require a field for some of them only.
     *
     * @param DynamicField $field Dynamic field
     */
    public function isDynamicFieldRequired(DynamicField $field): bool
    {
        return $field->isRequired();
    }

    /**
     * Remove dynamic fields values
     *
     * @param bool $transaction True if a transaction already exists
     */
    protected function dynamicsRemove(bool $transaction = false): bool
    {
        if (!isset($this->dynamics)) {
            $this->loadDynamicFields();
        }
        return $this->dynamics->removeValues($this->getID(), $transaction);
    }

    /**
     * Validate data for dynamic fields
     * Set valid data in current object, also resets errors list
     *
     * @param array<string> $values Dynamic fields values
     * @param string        $prefix Prefix to replace, default to 'dynfield_'
     */
    public function dynamicsValidate(array $values, string $prefix = 'dynfield_'): bool
    {
        $dfields = [];
        foreach ($values as $key => $value) {
            $dfields[str_replace($prefix, $this->name_pattern, $key)] = $value;
        }
        return $this->dynamicsCheck($dfields, [], []);
    }

    /**
     * Get form name
     *
     * The form the class was declared for, or the one of its closest declared parent.
     *
     * @throws LogicException when no form is declared for the class: its plugin may be inactive
     */
    public function getFormName(): string
    {
        $classes = DynamicFieldsSet::getClasses();
        $form_name = array_search(static::class, $classes, strict: true);
        if ($form_name !== false) {
            return $form_name;
        }

        foreach (class_parents($this) as $parent) {
            $form_name = array_search($parent, $classes, strict: true);
            if ($form_name !== false) {
                return $form_name;
            }
        }

        throw new LogicException(
            sprintf('No dynamic form is declared for class %s: is its plugin active?', static::class)
        );
    }

    /**
     * Get ID
     */
    public function getID(): ?int
    {
        return $this->id ?? null;
    }
}
