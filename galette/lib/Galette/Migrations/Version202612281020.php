<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Core\Preferences;
use Galette\Entity\Adherent;
use Galette\Maps\Coordinates;
use Galette\Maps\Positions;
use Galette\Updater\StoredPictures;
use Galette\Util\Text;

/**
 * Change what is known about members: pictures, positions, names and addresses
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612281020 extends AbstractMigration
{
    /** Id the custom logo was stored under in the pictures table */
    private const int LOGO_ID = 0;
    /** Id the custom print logo was stored under in the pictures table */
    private const int PRINT_LOGO_ID = 999999;
    /** Members positions, created by the maps plugin before it became part of Galette */
    private const string MAPS_TABLE = 'maps_coordinates';

    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Members');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->dropPictures();
        $this->createPositions();
        $this->addNameKeys();
        $this->addVerifiedEmails();
    }

    /**
     * Drop pictures from the database, they are stored on disk only
     */
    private function dropPictures(): void
    {
        //write those missing on disk first; on failure, the table is kept and the update can be run again
        $restored = (new StoredPictures($this->zdb, $this->report))->restore(
            table: 'pictures',
            pk: 'id_adh',
            store_path: GALETTE_PHOTOS_PATH,
            filename: static fn(int|string $id): string => match ((int)$id) {
                self::LOGO_ID => 'custom_logo',
                self::PRINT_LOGO_ID => 'custom_print_logo',
                default => (string)$id
            }
        );
        if (!$restored) {
            throw new \RuntimeException('Some pictures cannot be written');
        }
        $this->dropTable('pictures');
    }

    /**
     * Create geographic positions of members and plugins objects, take over those of the maps plugin
     */
    private function createPositions(): void
    {
        $this->createTable('positions', static fn(TableBuilder $table) => $table
            ->string('object_type', 50, binary: true)
            ->unsigned('object_id')
            ->decimal('latitude', 9, 6)
            ->decimal('longitude', 9, 6)
            ->primary('object_type', 'object_id'));
        $this->takeOverPluginPositions();
    }

    /**
     * Take over positions the maps plugin stored
     *
     * The plugin table is removed only once its rows are taken over: an
     * interrupted update takes them over again.
     */
    private function takeOverPluginPositions(): void
    {
        if (!$this->tableExists(self::MAPS_TABLE)) {
            return;
        }

        $delete = $this->zdb->delete(Positions::TABLE);
        $delete->where([Positions::TYPE => Coordinates::TYPE]);
        $this->zdb->execute($delete);

        //positions of members that no longer exist are not taken over
        $this->execute(sprintf(
            'INSERT INTO %1$s (%2$s, %3$s, latitude, longitude)'
            . ' SELECT \'%4$s\', o.id_adh, o.latitude, o.longitude FROM %5$s o'
            . ' INNER JOIN %6$s a ON a.id_adh = o.id_adh',
            PREFIX_DB . Positions::TABLE,
            Positions::TYPE,
            Positions::ID,
            Coordinates::TYPE,
            PREFIX_DB . self::MAPS_TABLE,
            PREFIX_DB . 'adherents'
        ));

        //maps were in use: keep them displayed
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_maps_enabled']);
        $this->zdb->execute($delete);
        $insert = $this->zdb->insert(Preferences::TABLE);
        $insert->values([
            'nom_pref' => 'pref_maps_enabled',
            'val_pref' => '1'
        ]);
        $this->zdb->execute($insert);

        //last: an interrupted update takes positions over again
        $this->dropTable(self::MAPS_TABLE);

        $this->report->success(_T('Members positions from the maps plugin have been taken over, the plugin can be removed.'));
    }

    /**
     * Store the key members with the same name share, whatever accents or case
     */
    private function addNameKeys(): void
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

    /**
     * Store the address members have proved to own, and codes sent to check them
     */
    private function addVerifiedEmails(): void
    {
        $this->addColumn('adherents', static fn(TableBuilder $table) => $table
            ->string('email_verified', 255, nullable: true)
            ->datetime('date_email_verified', nullable: true));
        $this->createTable('email_checks', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('email', 255)
            ->string('code', 255)
            ->small('attempts', default: 0)
            ->datetime('creation_date')
            ->primary('id_adh'));
    }
}
