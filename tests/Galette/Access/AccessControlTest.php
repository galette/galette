<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Access\test\units;

use Galette\Access\AccessControl;
use Galette\Access\Permission;
use Galette\Access\Permissions;
use Galette\Access\RoleResolver;
use Galette\Access\Roles;
use Galette\Core\Authentication;
use Galette\Core\Login;
use Galette\Interfaces\PermissionResolverInterface;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;

/**
 * AccessControl tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AllowMockObjectsWithoutExpectations]
class AccessControlTest extends GaletteTestCase
{
    protected int $seed = 420322;

    /**
     * Get a catalog with test permissions
     */
    private function getPermissions(): Permissions
    {
        return new class extends Permissions {
            /**
             * Test permissions
             *
             * @return array<Permission>
             */
            protected function getCorePermissions(): array
            {
                return [
                    new Permission('test:staff', 'Staff only', Authentication::ACCESS_STAFF),
                    new Permission(
                        name: 'test:managers',
                        label: 'Managers',
                        level: Authentication::ACCESS_STAFF,
                        managers: true
                    ),
                    new Permission('test:admin', 'Admin', Authentication::ACCESS_ADMIN),
                ];
            }
        };
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->cleanMembers();
        parent::tearDown();
    }

    /**
     * Get access control instance, with system roles from test permissions
     *
     * @param ?Login $login Current login
     */
    private function getAccessControl(?Login $login = null): AccessControl
    {
        $permissions = $this->getPermissions();
        (new Roles($this->zdb, $permissions))->installInit();
        return new AccessControl($permissions, new RoleResolver($this->zdb), $login ?? $this->login);
    }

    /**
     * Get a login mock
     *
     * @param int  $level   Access level, one of Authentication::ACCESS_*
     * @param bool $manager Whether login manages groups
     */
    private function getLogin(int $level, bool $manager = false): Login
    {
        $login = $this->getMockBuilder(Login::class)
            ->setConstructorArgs([$this->zdb, $this->i18n])
            ->onlyMethods(['isLogged', 'isSuperAdmin', 'isAdmin', 'isStaff', 'getManagedGroups'])
            ->getMock();
        $login->method('isLogged')->willReturn($level > Authentication::ACCESS_PUBLIC);
        $login->method('isSuperAdmin')->willReturn($level === Authentication::ACCESS_SUPERADMIN);
        $login->method('isAdmin')->willReturn($level >= Authentication::ACCESS_ADMIN);
        $login->method('isStaff')->willReturn($level === Authentication::ACCESS_STAFF);
        $login->method('getManagedGroups')->willReturn($manager ? [3, 7] : []);
        return $login;
    }

    /**
     * Test permission names
     */
    public function testPermissionName(): void
    {
        $permission = new Permission('member:edit', 'Edit members');
        $this->assertSame('member', $permission->getDomain());
        $this->assertSame(Authentication::ACCESS_ADMIN, $permission->level);
        $this->assertNull($permission->managers);
        $this->assertNull($permission->members);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid permission name "member"');
        $invalid = new Permission('member', 'No action');
        $this->fail(sprintf('Permission "%s" should have been refused', $invalid->name));
    }

    /**
     * Test routes ACLs only name known permissions
     */
    public function testRoutesPermissionsExist(): void
    {
        $permissions = new Permissions();
        $levels = ['superadmin', 'admin', 'staff', 'groupmanager', 'member'];
        $found = 0;
        foreach ($this->container->get('acls') as $route => $acl) {
            if (in_array($acl, $levels, strict: true)) {
                continue;
            }
            foreach (explode('|', $acl) as $permission) {
                $this->assertTrue(
                    $permissions->has($permission),
                    sprintf('Unknown permission "%s" for route %s', $permission, $route)
                );
                ++$found;
            }
        }
        $this->assertGreaterThan(0, $found);
    }

    /**
     * Test contributions related routes permissions
     */
    public function testContributionsRoutes(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);
        $expected = [
            'addContribution' => 'contribution:create',
            'doAddContribution' => 'contribution:create',
            'editContribution' => 'contribution:edit',
            'doEditContribution' => 'contribution:edit',
            'massAddContributions' => 'contribution:mass-create',
            'removeContribution' => 'contribution:delete|transaction:delete',
            'csv-contributionslist' => 'contribution:export',
            'addTransaction' => 'transaction:create',
            'doAddTransaction' => 'transaction:create',
            'editTransaction' => 'transaction:create|transaction:edit|transaction:attach',
            'doEditTransaction' => 'transaction:edit',
            'attach_contribution' => 'transaction:attach',
            'scheduledPayments' => 'contribution:schedule',
            'myScheduledPayments' => 'member',
            'reminders' => 'contribution:remind',
            'doReminders' => 'contribution:remind',
            'reminders-filter' => 'contribution:remind',
            'remindersQueue' => 'contribution:remind',
            'remindersProcessQueue' => 'contribution:remind',
        ];
        foreach ($expected as $route => $acl) {
            $this->assertSame($acl, $authenticate->getAclFor($route), $route);
        }
    }

    /**
     * Test groups related routes permissions
     */
    public function testGroupsRoutes(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);
        $expected = [
            'groups' => 'group:read',
            'editGroup' => 'group:read',
            'doEditGroup' => 'group:read',
            'ajax_groups' => 'group:read',
            'doAddGroup' => 'group:create',
            'removeGroup' => 'group:delete',
            'doRemoveGroup' => 'group:delete',
            'pdf_groups' => 'group:export',
            'ajaxGroupMembers' => 'group:edit',
        ];
        foreach ($expected as $route => $acl) {
            $this->assertSame($acl, $authenticate->getAclFor($route), $route);
        }
    }

    /**
     * Test mailings history and documents routes permissions
     */
    public function testMailingsAndDocumentsRoutes(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);
        $expected = [
            'mailings' => 'mailing:history',
            'mailings_filter' => 'mailing:history',
            'removeMailing' => 'mailing:history',
            'doRemoveMailing' => 'mailing:history',
            'setMailingPublic' => 'mailing:history',
            'mailing' => 'mailing:send',
            'mailingPreview' => 'mailing:send|mailing:history',
            'previewAttachment' => 'mailing:send|mailing:history',
            'documentsList' => 'document:manage',
            'documentsFilter' => 'document:manage',
            'addDocument' => 'document:manage',
            'doAddDocument' => 'document:manage',
            'editDocument' => 'document:manage',
            'doEditDocument' => 'document:manage',
            'removeDocument' => 'document:manage',
            'doRemoveDocument' => 'document:manage',
        ];
        foreach ($expected as $route => $acl) {
            $this->assertSame($acl, $authenticate->getAclFor($route), $route);
        }

        $defaults = (new Roles($this->zdb, new Permissions()))->getDefaultPermissions();
        foreach (['mailing:history', 'document:manage'] as $permission) {
            $this->assertContains($permission, $defaults[Roles::STAFF]);
            $this->assertNotContains($permission, $defaults[Roles::MANAGER]);
        }
    }

    /**
     * Test members removal routes are checked from their own permission
     */
    public function testMembersRemovalRoutes(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);
        foreach (['removeMember', 'removeMembers', 'doRemoveMember'] as $route) {
            $this->assertSame('member:delete', $authenticate->getAclFor($route), $route);
        }
        //saved searches are removed by their owners
        $this->assertSame('member', $authenticate->getAclFor('removeSearch'));
    }

    /**
     * Test administration routes permissions
     */
    public function testAdministrationRoutes(): void
    {
        $authenticate = $this->container->get(\Galette\Middleware\Authenticate::class);
        $expected = [
            'contributionsTypes' => 'config:references',
            'addContributionType' => 'config:references',
            'doAddContributionType' => 'config:references',
            'editContributionType' => 'config:references',
            'doEditContributionType' => 'config:references',
            'removeContributionType' => 'config:references',
            'doRemoveContributionType' => 'config:references',
            'status' => 'config:references',
            'doRemoveStatus' => 'config:references',
            'titles' => 'config:references',
            'removeTitle' => 'config:references',
            'paymentTypes' => 'config:references',
            'doRemovePaymentType' => 'config:references',
            'dynamicTranslations' => 'config:references',
            'texts' => 'config:templates',
            'editText' => 'config:templates',
            'confirmResetText' => 'config:templates',
            'resetText' => 'config:templates',
            'storePdfModels' => 'config:templates',
            'export' => 'data:export',
            'getCsv' => 'data:export|member:import|contribution:import',
            'doRemoveCsv' => 'data:export|member:import|contribution:import',
            'import' => 'member:import|contribution:import',
            'uploadImportFile' => 'member:import|contribution:import',
            'doImport' => 'member:import',
            'importModel' => 'member:import',
            'doImportContributions' => 'contribution:import',
            'getContributionsImportModel' => 'contribution:import',
            'history' => 'history:manage',
            'doFlushHistory' => 'history:manage',
            'sysinfos' => 'system:info',
            'charts' => 'system:info',
            'preferences' => 'config:preferences',
            'store-preferences' => 'config:preferences',
            'testEmail' => 'config:preferences',
            'telemetrySend' => 'config:preferences',
            'telemetryRefuse' => 'config:preferences',
            'configureDynamicFields' => 'config:fields',
            'storeListFields' => 'config:fields',
            'doRemoveDynamicField' => 'config:fields',
            'authAttempts' => 'security:manage',
            'plugins' => 'plugin:manage',
            'pluginInitDb' => 'plugin:manage',
            'pluginsUpdateAllDb' => 'plugin:manage',
            'roles' => 'role:manage',
            'giveRole' => 'role:manage',
            'removeScheduledPayment' => 'contribution:schedule',
            'doRemoveScheduledPayment' => 'contribution:schedule',
            'adminTools' => 'superadmin',
            'advancedConfig' => 'superadmin',
            'impersonate' => 'superadmin',
        ];
        foreach ($expected as $route => $acl) {
            $this->assertSame($acl, $authenticate->getAclFor($route), $route);
        }

        $defaults = (new Roles($this->zdb, new Permissions()))->getDefaultPermissions();
        foreach (['config:references', 'config:templates', 'data:export', 'history:manage', 'system:info'] as $permission) {
            $this->assertContains($permission, $defaults[Roles::STAFF], $permission);
            $this->assertNotContains($permission, $defaults[Roles::MANAGER], $permission);
        }
        foreach (['config:preferences', 'config:fields', 'security:manage', 'plugin:manage', 'role:manage'] as $permission) {
            $this->assertContains($permission, $defaults[Roles::ADMIN], $permission);
            $this->assertNotContains($permission, $defaults[Roles::STAFF], $permission);
            $this->assertNotContains($permission, $defaults[Roles::MANAGER], $permission);
        }
    }

    /**
     * Test unknown permission
     */
    public function testUnknownPermission(): void
    {
        $access = $this->getAccessControl();
        $this->assertFalse($this->getPermissions()->has('test:unknown'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown permission "test:unknown"');
        $access->can('test:unknown');
    }

    /**
     * Test permissions granted from access levels, through system roles
     */
    public function testLevels(): void
    {
        $access = $this->getAccessControl();
        $expected = [
            Authentication::ACCESS_PUBLIC => false,
            Authentication::ACCESS_USER => false,
            Authentication::ACCESS_STAFF => true,
            Authentication::ACCESS_ADMIN => true,
            Authentication::ACCESS_SUPERADMIN => true,
        ];

        foreach ($expected as $level => $granted) {
            $this->assertSame($granted, $access->can('test:staff', login: $this->getLogin($level)), "Level $level");
        }

        $this->assertFalse($access->can('test:admin', login: $this->getLogin(Authentication::ACCESS_STAFF)));
        $this->assertTrue($access->can('test:admin', login: $this->getLogin(Authentication::ACCESS_ADMIN)));
    }

    /**
     * Test permissions granted to groups managers
     */
    public function testManagers(): void
    {
        $access = $this->getAccessControl();
        $manager = $this->getLogin(Authentication::ACCESS_USER, manager: true);
        $member = $this->getLogin(Authentication::ACCESS_USER);

        $this->assertFalse($access->can('test:staff', login: $manager));
        $this->assertTrue($access->can('test:managers', login: $manager));
        $this->assertFalse($access->can('test:managers', login: $member));
    }

    /**
     * Test groups scope
     */
    public function testGroupScope(): void
    {
        $access = $this->getAccessControl();
        $manager = $this->getLogin(Authentication::ACCESS_USER, manager: true);
        $member = $this->getLogin(Authentication::ACCESS_USER);

        $this->assertNull($access->getGroupScope('test:staff', $this->getLogin(Authentication::ACCESS_STAFF)));
        $this->assertSame([], $access->getGroupScope('test:staff', $manager));
        $this->assertSame([3, 7], $access->getGroupScope('test:managers', $manager));
        $this->assertSame([], $access->getGroupScope('test:managers', $member));

        //several permissions: groups all of them are granted on
        $staff = $this->getLogin(Authentication::ACCESS_STAFF);
        $this->assertNull($access->getGroupScope(['test:staff', 'test:managers'], $staff));
        $this->assertSame([3, 7], $access->getGroupScope(['test:managers', 'test:managers'], $manager));
        $this->assertSame([], $access->getGroupScope(['test:managers', 'test:staff'], $manager));
    }

    /**
     * Test current login is checked unless another one is given
     */
    public function testCurrentLogin(): void
    {
        $access = $this->getAccessControl($this->getLogin(Authentication::ACCESS_STAFF));
        $this->assertTrue($access->can('test:staff'));
        $this->assertFalse($access->can('test:staff', login: $this->getLogin(Authentication::ACCESS_USER)));

        $access = $this->getAccessControl();
        $this->assertFalse($access->can('test:staff'));
        $this->logSuperAdmin();
        $this->assertTrue($access->can('test:staff'));
    }

    /**
     * Test container provides access control, resolving from roles
     */
    public function testContainer(): void
    {
        //resolving must not fail
        $this->container->get(AccessControl::class);
        $this->assertInstanceOf(
            RoleResolver::class,
            $this->container->get(PermissionResolverInterface::class)
        );
    }
}
