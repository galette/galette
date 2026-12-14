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
use Galette\IO\UnsafeFiles;
use Galette\IO\UploadExtensions;
use Galette\IO\UploadSize;
use Galette\Util\Filesize;
use LogicException;

use function Safe\preg_grep;

/**
 * Dynamics fields trait
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

trait Dynamics
{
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
     * @param array<string, mixed>                  $post     Posted values
     * @param array<string,int|bool>                $required Array of required fields
     * @param array<string>                         $disabled Array of disabled fields
     * @param ?array<string, UploadedFileInterface> $files    Uploaded files; required files are not checked when null
     */
    protected function dynamicsCheck(array $post, array $required, array $disabled, ?array $files = null): bool
    {
        if (!isset($this->dynamics)) {
            $this->loadDynamicFields();
        }

        if ($post == null) {
            return false;
        }

        $fields = $this->dynamics->getFields();

        $dynamic_fields = $this->getPostedDynamicFields($post, $disabled);
        $dynamic_fields = $this->addMissingDynamicBooleans($fields, $disabled, $dynamic_fields);

        //a repeatable field is required as a whole: one filled occurrence is enough,
        //and a field that is missing it is reported once, not once per occurrence
        $posted_values = [];
        foreach ($dynamic_fields as $dfield_values) {
            $posted_values[(int)$dfield_values['field_id']][(int)$dfield_values['val_index']]
                = $dfield_values['value'];
        }

        $this->dropRemovedDynamicOccurrences($fields, $posted_values);

        $missing = $this->checkRequiredDynamicValues($fields, $posted_values);
        if ($files !== null) {
            $missing += $this->checkRequiredDynamicFiles($fields, $posted_values, $files);
        }

        return $this->setDynamicValues($fields, $dynamic_fields, $missing);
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
            if (!$fields[$field_id]->isRequired() || $fields[$field_id] instanceof File) {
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
     * Check required file fields hold a file
     *
     * @param array<int, DynamicField>             $fields        Dynamic fields
     * @param array<int, array<int, mixed>>        $posted_values Posted values, by field and value index
     * @param array<string, UploadedFileInterface> $files         Uploaded files
     *
     * @return array<int, true> Missing fields IDs, as keys
     */
    private function checkRequiredDynamicFiles(array $fields, array $posted_values, array $files): array
    {
        $missing = [];
        foreach ($fields as $field_id => $field) {
            if (
                !$field instanceof File
                || !$field->isRequired()
                || $this->isReadOnlyDynamicField($field)
                || $this->hasDynamicFile($field_id, $posted_values[$field_id] ?? [], $files)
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
     * Does a file field hold a file once the form is stored?
     *
     * @param int                                  $field_id Field ID
     * @param array<int, mixed>                    $deleted  Posted delete controls, by occurrence
     * @param array<string, UploadedFileInterface> $files    Uploaded files
     */
    private function hasDynamicFile(int $field_id, array $deleted, array $files): bool
    {
        foreach ($files as $key => $file) {
            if (
                str_starts_with((string)$key, $this->name_pattern . $field_id . '_')
                && $file->getError() === UPLOAD_ERR_OK
            ) {
                return true;
            }
        }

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
     * @param array<UploadedFileInterface> $files Posted files
     */
    protected function dynamicsFiles(array $files): void
    {
        $this->loadDynamicFields();
        $fields = $this->dynamics->getFields();
        $store = false;

        foreach ($files as $key => $file) {
            if (substr((string)$key, 0, 11) != $this->name_pattern) {
                continue;
            }

            [$field_id, $val_index] = explode('_', str_replace($this->name_pattern, '', $key));
            if (!is_numeric($field_id) || !is_numeric($val_index)) {
                continue;
            }

            if (!$this->isDynamicFileUploaded($file)) {
                continue;
            }

            $field = $fields[(int)$field_id] ?? null;
            if (!$field instanceof File) {
                continue;
            }

            if (!$this->isDynamicFileAllowed($file, $field)) {
                continue;
            }

            $new_filename = $field->getFileName($this->getStoredID(), (int)$val_index);
            Analog::log("new file: $new_filename", Analog::DEBUG);

            $file->moveTo(GALETTE_FILES_PATH . $new_filename);
            $this->dynamics->setValue(
                $this->getStoredID(),
                (int)$field_id,
                (int)$val_index,
                $file->getClientFilename() ?? basename($new_filename)
            );
            $store = true;
        }

        if ($store === true) {
            $this->dynamicsStore();
        }
    }

    /**
     * Get ID of the object dynamic files are stored for: their names are built from it
     */
    private function getStoredID(): int
    {
        return $this->getID() ?? throw new LogicException('Dynamic files can only be stored for a stored object');
    }

    /**
     * Is there an uploaded file to handle?
     *
     * @param UploadedFileInterface $file Posted file
     */
    private function isDynamicFileUploaded(UploadedFileInterface $file): bool
    {
        if (
            $file->getError() == UPLOAD_ERR_NO_FILE
            && $file->getClientFilename() == ''
        ) {
            //not upload atempt.
            return false;
        } elseif ($file->getError() !== UPLOAD_ERR_OK) {
            Analog::log("file upload error", Analog::ERROR);
            return false;
        }

        return true;
    }

    /**
     * Check uploaded file extension, content and size; store errors if any
     *
     * @param UploadedFileInterface $file  Posted file
     * @param File                  $field Dynamic file field
     */
    private function isDynamicFileAllowed(UploadedFileInterface $file, File $field): bool
    {
        $extensions = UploadExtensions::get($this->getDynamicsPreferences());
        if (!UploadExtensions::allows((string)$file->getClientFilename(), $extensions)) {
            Analog::log('Refused file ' . $file->getClientFilename() . ', its extension is not allowed.', Analog::ERROR);
            $this->errors[] = str_replace(
                '%s',
                implode(', ', $extensions),
                _T("File extension is not allowed, only %s files are.")
            );
            return false;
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
            $this->errors[] = _T("File does not comply with requirements.");
            return false;
        }

        //a field declaring no size of its own follows the preference
        $max_size = $field->getSize() ?: UploadSize::DynamicFiles->get($this->getDynamicsPreferences());
        if ($file->getSize() > $max_size * 1024) {
            Analog::log(
                'file too large: ' . Filesize::fromBytes($file->getSize())
                . ', vs ' . Filesize::fromKilobytes($max_size) . ' allowed',
                Analog::ERROR
            );
            $this->errors[] = sprintf(
                _T('File is too big. Maximum allowed size is %1$s'),
                Filesize::fromKilobytes($max_size)
            );
            return false;
        }

        return true;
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
     * Get errors
     *
     * @return array<string>
     */
    public function getErrors(): array
    {
        return $this->errors;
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
     */
    public function getFormName(): string
    {
        $form_name = array_search(static::class, DynamicFieldsSet::getClasses(), strict: true);
        if ($form_name === false) {
            throw new \LogicException('No dynamic fields form for ' . static::class);
        }
        return $form_name;
    }

    /**
     * Get ID
     */
    public function getID(): ?int
    {
        return $this->id ?? null;
    }
}
