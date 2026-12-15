<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Repository;

use Laminas\Db\ResultSet\ResultSet;
use DI\Attribute\Inject;
use Galette\Core\ObjectFactory;
use Throwable;
use Analog\Analog;
use Galette\Core\Logs;
use Galette\Entity\PdfModel;
use Galette\Helpers\RepositoryDefaultsHelper;

/**
 * PDF models
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PdfModels extends Repository
{
    use RepositoryDefaultsHelper;

    //only set when built from the container, installation does not list models
    #[Inject]
    protected ObjectFactory $factory;

    /**
     * Get models list
     *
     * @return array<int, PdfModel>|ResultSet
     */
    public function getList(): array|ResultSet
    {
        try {
            $select = $this->zdb->select(PdfModel::TABLE, 'a');
            $select->order(PdfModel::PK);

            $models = [];
            $results = $this->zdb->execute($select);
            foreach ($results as $row) {
                $class = PdfModel::getTypeClass((int)$row->model_type);
                $models[] = $this->factory->make($class, ['args' => $row]);
            }
            return $models;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot list pdf models', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Add default models in database
     *
     * @param bool $check_first Only add missing entries, existing ones are kept
     */
    public function installInit(bool $check_first = true): bool
    {
        return $this->initDefaults($check_first);
    }

    /**
     * Checks for missing texts in the database
     */
    protected function checkUpdate(): bool
    {
        return $this->addMissingDefaults();
    }

    /**
     * Remove all models, before default ones are inserted again
     */
    protected function emptyDefaultsTable(): void
    {
        //models are linked to their parent one
        $update = $this->zdb->update(PdfModel::TABLE);
        $update->set(['model_parent' => null]);
        $this->zdb->execute($update);

        $delete = $this->zdb->delete(PdfModel::TABLE);
        $this->zdb->execute($delete);
    }

    /**
     * Insert default models
     *
     * @param array<int|string,mixed> $values Models to insert
     */
    protected function insertDefaults(array $values): void
    {
        $insert = $this->zdb->insert(PdfModel::TABLE);
        $insert->values(
            [
                'model_id'      => ':model_id',
                'model_name'    => ':model_name',
                'model_title'   => ':model_title',
                'model_type'    => ':model_type',
                'model_header'  => ':model_header',
                'model_footer'  => ':model_footer',
                'model_body'    => ':model_body',
                'model_styles'  => ':model_styles',
                'model_parent'  => ':model_parent'
            ]
        );
        $stmt = $this->zdb->sql->prepareStatementForSqlObject($insert);

        foreach ($values as $value) {
            $stmt->execute($value);
        }
    }

    /**
     * Identifier of a default model
     *
     * @param int|string $key     Key of the model in $defaults
     * @param mixed      $default Model
     */
    protected function getDefaultId(int|string $key, mixed $default): int|string
    {
        return $default['model_id'];
    }

    /**
     * Load and get default PDF models
     *
     * @return array<int|string,mixed>
     */
    protected function loadDefaults(): array
    {
        if (!count($this->defaults)) {
            $this->defaults = \Galette\Defaults\PdfModels::get();
        }
        return parent::loadDefaults();
    }
}
