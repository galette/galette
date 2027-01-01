<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Core\Preferences;
use Galette\Maps\Coordinates;
use Galette\Maps\Positions;
use Galette\Migrations\Version202612281020;
use Galette\Tests\GaletteTestCase;
use Galette\Tests\MigrationHelper;
use Laminas\Db\Adapter\Adapter;

/**
 * Maps plugin positions are taken over (2.0 migration)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MapsPositionsTakeOver extends GaletteTestCase
{
    use MigrationHelper;

    //the plugin table is created and dropped, which implicitly commits transactions on MySQL
    protected bool $db_transactions = false;

    /** Members positions table of the maps plugin */
    private const string PLUGIN_TABLE = 'maps_coordinates';

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->seed = 20261015;
        $this->zdb->execute($this->zdb->delete(Positions::TABLE));
        $this->deleteEnabledPreference();
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        if (isset($this->zdb)) {
            //even if test has failed
            $this->zdb->drop(self::PLUGIN_TABLE, maymiss: true);
            $this->zdb->execute($this->zdb->delete(Positions::TABLE));
            $this->deleteEnabledPreference();
            $this->cleanMembers();
        }
        parent::tearDown();
    }

    /**
     * Remove maps enabled preference row
     */
    private function deleteEnabledPreference(): void
    {
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_maps_enabled']);
        $this->zdb->execute($delete);
    }

    /**
     * Get maps enabled preference stored value, null when absent
     */
    private function getEnabledPreference(): ?string
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => 'pref_maps_enabled']);
        $row = $this->zdb->execute($select)->current();
        return $row === null ? null : (string)$row['val_pref'];
    }

    /**
     * Create a plugin table, as old plugin versions did: other column types, and no foreign key to keep orphans
     *
     * @param array<int, array{string, string}> $positions Latitude and longitude, by member id
     */
    private function createPluginTable(array $positions): void
    {
        $table = PREFIX_DB . self::PLUGIN_TABLE;
        $this->zdb->db->query(
            $this->zdb->isPostgres()
                ? 'CREATE TABLE ' . $table . ' (id_adh integer NOT NULL, latitude decimal(10,8) NOT NULL,'
                    . ' longitude decimal(11,8) NOT NULL, PRIMARY KEY (id_adh))'
                : 'CREATE TABLE ' . $table . ' (id_adh int(10) unsigned NOT NULL, latitude varchar(20) NOT NULL,'
                    . ' longitude varchar(20) NOT NULL, PRIMARY KEY (id_adh))',
            Adapter::QUERY_MODE_EXECUTE
        );
        foreach ($positions as $id => $coords) {
            $insert = $this->zdb->insert(self::PLUGIN_TABLE);
            $insert->values(['id_adh' => $id, 'latitude' => $coords[0], 'longitude' => $coords[1]]);
            $this->zdb->execute($insert);
        }
    }

    /**
     * Get stored positions
     *
     * @return array<int, array<string, mixed>>
     */
    private function getPositions(): array
    {
        return $this->zdb->execute($this->zdb->select(Positions::TABLE))->toArray();
    }

    /**
     * Test positions stored by the plugin are taken over, and maps kept enabled
     */
    public function testTakeOverPluginPositions(): void
    {
        $member = $this->getMemberOne();
        $this->createPluginTable([self::notNull($member->id) => ['48.856614', '2.352222'], 999999 => ['45.764043', '4.835659']]);

        $report = $this->migrate(Version202612281020::class, 'createPositions')->getEntries();

        //positions of members that no longer exist are left behind
        $rows = $this->getPositions();
        $this->assertCount(1, $rows);
        $this->assertSame(Coordinates::TYPE, $rows[0][Positions::TYPE]);
        $this->assertSame($member->id, (int)$rows[0][Positions::ID]);
        $this->assertSame(48.856614, (float)$rows[0]['latitude']);
        $this->assertSame(2.352222, (float)$rows[0]['longitude']);

        $this->assertFalse($this->zdb->tableExists(self::PLUGIN_TABLE));
        $this->assertSame('1', $this->getEnabledPreference());
        $this->assertSame(
            'Members positions from the maps plugin have been taken over, the plugin can be removed.',
            $report[0]['message']
        );
    }

    /**
     * Test positions are taken over again when an interrupted upgrade is run again
     */
    public function testRetryAfterInterruptedUpgrade(): void
    {
        $member = $this->getMemberOne();
        $this->createPluginTable([self::notNull($member->id) => ['48.856614', '2.352222']]);
        //what an upgrade stopped before removing the plugin table leaves
        (new Positions($this->zdb))->set(
            type: Coordinates::TYPE,
            id: self::notNull($member->id),
            latitude: 48.856614,
            longitude: 2.352222
        );
        //positions of other objects are not concerned
        (new Positions($this->zdb))->set(
            type: 'plugin_object',
            id: self::notNull($member->id),
            latitude: 1.0,
            longitude: 2.0
        );

        $this->migrate(Version202612281020::class, 'createPositions');

        $rows = $this->getPositions();
        $this->assertCount(2, $rows);
        $this->assertSame(['48.856614', '2.352222'], array_values(self::notNull((new Positions($this->zdb))->get(Coordinates::TYPE, self::notNull($member->id)))));
        $this->assertNotNull((new Positions($this->zdb))->get('plugin_object', self::notNull($member->id)));
        $this->assertFalse($this->zdb->tableExists(self::PLUGIN_TABLE));
        $this->assertSame('1', $this->getEnabledPreference());
    }

    /**
     * Test nothing happens when the plugin was not installed, maps staying disabled
     */
    public function testWithoutPlugin(): void
    {
        $report = $this->migrate(Version202612281020::class, 'createPositions')->getEntries();

        $this->assertSame([], $this->getPositions());
        $this->assertNull($this->getEnabledPreference());
        $this->assertSame([], $report);
    }
}
