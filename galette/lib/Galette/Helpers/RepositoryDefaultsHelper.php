<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Helpers;

use Analog\Analog;
use Throwable;

/**
 * Default entries of a repository
 *
 * Repositories using it must have $zdb, $entity and $defaults properties.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @internal
 */
trait RepositoryDefaultsHelper
{
    /**
     * Insert default entries
     *
     * @param array<int|string,mixed> $values Default entries, as in $defaults
     */
    abstract protected function insertDefaults(array $values): void;

    /**
     * Identifier of a default entry
     *
     * @param int|string $key     Key of the entry in $defaults
     * @param mixed      $default Default entry
     */
    abstract protected function getDefaultId(int|string $key, mixed $default): int|string;

    /**
     * Remove all entries, before default ones are inserted again
     */
    protected function emptyDefaultsTable(): void
    {
        $ent = $this->entity;
        $delete = $this->zdb->delete($ent::TABLE);
        $this->zdb->execute($delete);
    }

    /**
     * Put default entries back, or only add the missing ones
     *
     * @param bool $check_first Only add missing default entries, keep existing ones
     */
    private function initDefaults(bool $check_first): bool
    {
        //already initialized: only add missing entries, keep existing ones
        if ($check_first === true) {
            $this->addMissingDefaults();
            return true;
        }

        try {
            $ent = $this->entity;
            $this->zdb->beginTransaction();

            $this->emptyDefaultsTable();
            $this->zdb->handleSequence(
                $ent::TABLE,
                $ent::PK,
                count($this->defaults)
            );
            $this->insertDefaults($this->defaults);

            $this->zdb->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            throw $e;
        }
    }

    /**
     * Add default entries missing from the database
     *
     * @return bool Whether entries have been added
     */
    private function addMissingDefaults(): bool
    {
        try {
            $ent = $this->entity;
            $select = $this->zdb->select($ent::TABLE);
            $select->columns([$ent::PK]);
            $existing = [];
            foreach ($this->zdb->execute($select) as $row) {
                $existing[(string)$row->{$ent::PK}] = true;
            }

            $missing = [];
            foreach ($this->defaults as $key => $default) {
                if (!isset($existing[(string)$this->getDefaultId($key, $default)])) {
                    $missing[$key] = $default;
                }
            }

            if (count($missing) === 0) {
                return false;
            }

            $this->zdb->beginTransaction();
            $this->insertDefaults($missing);
            $this->zdb->handleSequence(
                $ent::TABLE,
                $ent::PK,
                count($this->defaults)
            );
            $this->zdb->commit();

            Analog::log(
                'Missing default entries were successfully stored into ' . $ent::TABLE . ' table.',
                Analog::INFO
            );
            return true;
        } catch (Throwable $e) {
            if ($this->zdb->inTransaction()) {
                $this->zdb->rollback();
            }
            throw $e;
        }
    }
}
