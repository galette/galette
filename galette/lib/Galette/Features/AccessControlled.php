<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Features;

use Galette\Access\AccessControl;
use Galette\Core\Login;
use Galette\Entity\Adherent;

/**
 * Objects whose access is checked against permissions, and lists restricted by them
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
trait AccessControlled
{
    /**
     * Is permission granted on current object?
     *
     * @param string $permission Permission name, "domain:action"
     * @param Login  $login      Login to check
     */
    protected function isGranted(string $permission, Login $login): bool
    {
        return $this->getAccessControl()->can($permission, $this, $login);
    }

    /**
     * Get the groups a permission is granted on, to restrict lists
     *
     * @param string|non-empty-array<string> $permission Permission name, "domain:action"; or several
     *                                                   permissions, to get the groups all of them
     *                                                   are granted on
     * @param Login                          $login      Login to check
     *
     * @return ?array<int> Null when granted on every group, groups identifiers otherwise
     */
    protected function getGroupScope(string|array $permission, Login $login): ?array
    {
        return $this->getAccessControl()->getGroupScope($permission, $login);
    }

    /**
     * Get access control service
     *
     * Classes that receive it from their constructor override this method.
     */
    protected function getAccessControl(): AccessControl
    {
        //transitional, until every class using this trait gets the service injected
        global $container;

        /** @var AccessControl $access */
        $access = $container->get(AccessControl::class);
        return $access;
    }

    /**
     * Is permission granted on every group, or on one of the groups of a member?
     *
     * @param string   $permission Permission name
     * @param Login    $login      Login instance
     * @param Adherent $member     Member
     */
    protected function isGrantedOnMemberGroups(string $permission, Login $login, Adherent $member): bool
    {
        $groups = $this->getGroupScope($permission, $login);
        return $groups === null
            || count(array_intersect($groups, array_keys($member->getGroups()))) > 0;
    }
}
