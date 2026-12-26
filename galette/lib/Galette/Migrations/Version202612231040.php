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
use Galette\Core\Preferences;
use Galette\Maps\Coordinates;
use Galette\Maps\Positions;

/**
 * Create geographic positions of members and plugins objects, take over those of the maps plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231040 extends AbstractMigration
{
    /** Members positions, created by the maps plugin before it became part of Galette */
    private const string MAPS_TABLE = 'maps_coordinates';

    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Geographic positions');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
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
}
