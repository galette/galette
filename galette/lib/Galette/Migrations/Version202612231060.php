<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Entity\Adherent;
use Galette\Util\Text;

/**
 * Store the key members with the same name share, whatever accents or case
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231060 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Members with the same name');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $describe = static fn(TableBuilder $table) => $table
            ->string(
                name: 'dedup_key',
                length: 255,
                nullable: true,
                binary: true
            )
            ->index(['dedup_key'], pgsql: 'galette_adherents_dedup_key_idx', mysql: 'galette_adherents_dedup_key');
        $this->addColumn('adherents', $describe);
        $this->addIndex('adherents', $describe);

        //only members without a key: an interrupted update goes on where it stopped
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'nom_adh', 'prenom_adh']);
        $select->where->isNull(Adherent::NAME_KEY);
        //compute all keys first: rows are changed while going through them
        $keys = [];
        foreach ($this->zdb->execute($select) as $row) {
            $key = Text::nameKey((string)$row->nom_adh, (string)$row->prenom_adh);
            if ($key !== '') {
                $keys[(int)$row->{Adherent::PK}] = $key;
            }
        }

        foreach ($keys as $id => $key) {
            $update = $this->zdb->update(Adherent::TABLE);
            $update
                ->set([Adherent::NAME_KEY => $key])
                ->where([Adherent::PK => $id]);
            $this->zdb->execute($update);
        }
    }
}
