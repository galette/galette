<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Galette\Access\Permissions;
use Galette\Access\Roles;
use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Core\Preferences;
use Throwable;

/**
 * Create roles, from what rights settings allowed
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231030 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Roles and permissions');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->createTable('roles', static fn(TableBuilder $table) => $table
            ->id('id_role')
            ->string('role_key', 50, nullable: true)
            ->string('name', 100)
            ->reference(
                name: 'id_parent',
                table: 'roles',
                column: 'id_role',
                on_delete: ReferentialAction::SET_NULL,
                nullable: true
            )
            ->unique(['role_key'])
            ->unique(['name']));
        $this->createTable('roles_permissions', static fn(TableBuilder $table) => $table
            ->reference(
                name: 'id_role',
                table: 'roles',
                column: 'id_role',
                on_delete: ReferentialAction::CASCADE
            )
            ->string('permission', 100)
            ->primary('id_role', 'permission'));
        $this->createTable('members_roles', static fn(TableBuilder $table) => $table
            ->id('id_member_role')
            ->reference(
                name: 'id_adh',
                table: 'adherents',
                column: 'id_adh',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_role',
                table: 'roles',
                column: 'id_role',
                on_delete: ReferentialAction::CASCADE
            )
            ->reference(
                name: 'id_group',
                table: 'groups',
                column: 'id_group',
                on_delete: ReferentialAction::CASCADE,
                nullable: true
            )
            ->unique(['id_adh', 'id_role', 'id_group']));
        $this->createTable('known_permissions', static fn(TableBuilder $table) => $table
            ->string('permission', 100)
            ->primary('permission'));

        //system roles get what rights settings allowed; settings are then removed
        $rights = Roles::LEGACY_RIGHTS;
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => array_keys($rights)]);
        $settings = $this->zdb->execute($select)->toArray();
        if ($settings === [] && $this->hasRoles()) {
            //interrupted once settings have been removed: roles must not go back to default rights
            return;
        }
        foreach ($settings as $row) {
            //PostgreSQL stored false booleans as 'f'
            $rights[$row['nom_pref']] = !in_array((string)$row['val_pref'], ['', '0', 'f'], strict: true);
        }
        //all roles or none: once there, they are not created again
        $this->zdb->beginTransaction();
        try {
            (new Roles($this->zdb, new Permissions()))->installInit($rights);
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }

        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => array_keys($rights)]);
        $this->zdb->execute($delete);
    }

    /**
     * Have roles already been created?
     */
    private function hasRoles(): bool
    {
        return $this->zdb->execute($this->zdb->select(Roles::TABLE)->limit(1))->count() > 0;
    }
}
