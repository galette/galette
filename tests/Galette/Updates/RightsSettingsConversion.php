<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Access\Roles;
use Galette\Core\Preferences;
use Galette\Migrations\Version202612231030;
use Galette\Tests\GaletteTestCase;
use Galette\Tests\MigrationHelper;

/**
 * Rights settings conversion into system roles permissions (2.0 migration)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class RightsSettingsConversion extends GaletteTestCase
{
    use MigrationHelper;

    /**
     * Get permissions of a system role
     *
     * @param string $role System role key
     *
     * @return array<string>
     */
    private function getRolePermissions(string $role): array
    {
        $select = $this->zdb->select(Roles::PERMISSIONS_TABLE, 'p');
        $select->join(['r' => PREFIX_DB . Roles::TABLE], 'r.' . Roles::PK . ' = p.' . Roles::PK, [])
            ->where(['r.role_key' => $role]);
        $permissions = [];
        foreach ($this->zdb->execute($select) as $row) {
            $permissions[] = $row->permission;
        }
        sort($permissions);
        return $permissions;
    }

    /**
     * Test system roles get what rights settings allowed, and settings are removed
     */
    public function testConversion(): void
    {
        $settings = [
            'pref_bool_create_member' => '1',
            'pref_bool_groupsmanagers_edit_member' => '1',
            'pref_bool_groupsmanagers_exports' => '0',
        ];
        foreach ($settings as $name => $value) {
            $insert = $this->zdb->insert(Preferences::TABLE);
            $insert->values(['nom_pref' => $name, 'val_pref' => $value]);
            $this->zdb->execute($insert);
        }

        $this->migrate(Version202612231030::class);

        $this->assertSame(['member:create-child'], $this->getRolePermissions(Roles::MEMBER));
        //exports were disabled, editing members enabled; other settings were missing, defaults apply
        $this->assertSame(['group:read', 'member:edit', 'member:read'], $this->getRolePermissions(Roles::MANAGER));

        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => array_keys(Roles::LEGACY_RIGHTS)]);
        $this->assertCount(0, $this->zdb->execute($select));

        //interrupted before it was recorded: settings are gone, roles do not go back to default rights
        $this->migrate(Version202612231030::class);
        $this->assertSame(['member:create-child'], $this->getRolePermissions(Roles::MEMBER));
    }
}
