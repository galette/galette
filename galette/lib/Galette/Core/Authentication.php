<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Entity\Group;

/**
 * Abstract authentication class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @property ?string               $login
 * @property ?string               $name
 * @property ?string               $surname
 * @property ?int                  $id
 * @property string                $lang
 * @property array<int, Group|int> $managed_groups
 */

abstract class Authentication
{
    public const int ACCESS_PUBLIC = -1;
    public const int ACCESS_USER = 0;
    public const int ACCESS_MANAGER = 1;
    public const int ACCESS_STAFF = 2;
    public const int ACCESS_ADMIN = 3;
    public const int ACCESS_SUPERADMIN = 4;

    protected string $login;
    protected string $name;
    protected ?string $surname = null;
    protected bool $admin = false;
    protected int $id;
    protected string $lang;
    protected bool $logged = false;
    protected bool $active = false;
    protected bool $superadmin = false;
    protected bool $staff = false;
    protected bool $uptodate = false;
    /** @var array<int, Group|int> */
    protected array $managed_groups = [];
    protected bool $cron = false;
    //a default value is required: this object is serialized into the session
    //without __sleep, so a session written before this property existed must
    //still unserialize
    protected bool $tfa_pending = false;
    /** When credentials were accepted, as a timestamp; unknown for older sessions */
    protected ?int $auth_time = null;

    /**
     * Logs in user.
     *
     * @param string $user  user's login
     * @param string $passe user's password
     */
    abstract public function logIn(string $user, string $passe): bool;

    /**
     * Does this login already exist?
     *
     * @param string $user the username
     */
    abstract public function loginExists(string $user): bool;

    /**
     * Login for the superuser
     *
     * @param string      $login       name
     * @param Preferences $preferences Preferences instance
     */
    public function logAdmin(string $login, Preferences $preferences): bool
    {
        $this->resetState();
        $this->logged = true;
        $this->auth_time = time();
        $this->name = 'Admin';
        $this->login = $login;
        $this->admin = true;
        $this->active = true;
        $this->staff = false;
        $this->uptodate = false;
        $this->id = 0;
        $this->lang = $preferences->pref_lang;
        //a flag for super admin only, since it's not a regular user
        $this->superadmin = true;
        return true;
    }

    /**
     * Authenticate from cron
     *
     * @param string      $name        Service name
     * @param Preferences $preferences Preferences instance
     */
    abstract public function logCron(string $name, Preferences $preferences): bool;

    /**
     * Log out user and unset variables
     */
    public function logOut(): bool
    {
        $this->resetState();
        return true;
    }

    /**
     * Forget everything about the authenticated user
     *
     * Every way in starts here: logging in again from a logged in session
     * would otherwise keep the rights of the previous user that the new one
     * does not set, such as the super administrator or staff flags.
     */
    protected function resetState(): void
    {
        unset($this->id);
        $this->logged = false;
        $this->tfa_pending = false;
        $this->auth_time = null;
        unset($this->name);
        $this->surname = null;
        unset($this->login);
        $this->admin = false;
        $this->active = false;
        $this->superadmin = false;
        $this->staff = false;
        $this->uptodate = false;
        //staff members and admins do not load managed groups at login,
        //they must not get the ones of a previous login
        $this->managed_groups = [];
        $this->cron = false;
        unset($this->lang);
    }

    /**
     * Is user logged in?
     *
     * Credentials alone are not enough while a second factor is owed: every
     * middleware and template goes through here, so code that logs a user in
     * and then trusts isLogged() -- including code outside the core -- fails
     * closed without having to know about the second factor.
     */
    public function isLogged(): bool
    {
        return $this->logged && !$this->tfa_pending;
    }

    /**
     * Are credentials accepted, but a second factor still owed?
     */
    public function isTwoFactorPending(): bool
    {
        return $this->logged && $this->tfa_pending;
    }

    /**
     * Hold the session back until a second factor is produced
     */
    public function requireTwoFactor(): void
    {
        $this->tfa_pending = true;
    }

    /**
     * Release the session, a second factor having been produced
     */
    public function validateTwoFactor(): void
    {
        $this->tfa_pending = false;
        $this->auth_time = time();
    }

    /**
     * When did the user sign in?
     *
     * @return ?int Timestamp, null if unknown
     */
    public function getAuthTime(): ?int
    {
        return $this->auth_time;
    }

    /**
     * Is user admin?
     *
     * A session owing a second factor holds none of its privileges: several
     * routes carry no middleware and are gated on this predicate alone.
     */
    public function isAdmin(): bool
    {
        return $this->admin && !$this->tfa_pending;
    }

    /**
     * Is user super admin?
     */
    public function isSuperAdmin(): bool
    {
        return $this->superadmin && !$this->tfa_pending;
    }

    /**
     * Is this session the super administrator account, second factor owed or not?
     *
     * The super administrator is not a member and keeps its own second factor
     * in the preferences: telling which store to read cannot depend on
     * privileges the session does not hold yet.
     */
    public function isSuperAdminAccount(): bool
    {
        return $this->superadmin;
    }

    /**
     * Is user active?
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Is user member of staff?
     */
    public function isStaff(): bool
    {
        return $this->staff && !$this->tfa_pending;
    }

    /**
     * is user a crontab?
     */
    public function isCron(): bool
    {
        return $this->cron;
    }

    /**
     * Is user a group manager?
     * If no group id is specified, check if user is manager for at
     * least one group.
     *
     * @param array<int>|int $id_group Group(s) identifier(s)
     */
    public function isGroupManager(array|int|null $id_group = null): bool
    {
        $manager = false;
        if ($this->tfa_pending) {
            return false;
        }

        if ($this->isAdmin() || $this->isStaff()) {
            return true;
        }

        if ($id_group === null) {
            $manager = count($this->managed_groups) > 0;
        } else {
            $groups = is_array($id_group) ? $id_group : (array)$id_group;

            foreach ($groups as $group) {
                if (in_array($group, $this->managed_groups)) {
                    $manager = true;
                    break;
                }
            }
        }
        return $manager;
    }

    /**
     * Get managed groups
     *
     * @return array<int, Group|int>
     */
    public function getManagedGroups(): array
    {
        return $this->managed_groups;
    }

    /**
     * Get compact menu mode
     */
    public function getCompactMenu(): bool
    {
        return $this->logged && isset($_COOKIE['galette_compact_menu']) && $_COOKIE['galette_compact_menu'];
    }

    /**
     * Has dark mode been chosen? False as well when the page follows the
     * device, which may be dark: see getColorScheme()
     */
    public function isDarkModeEnabled(): bool
    {
        return isset($_COOKIE['galette_dark_mode']) && $_COOKIE['galette_dark_mode'];
    }

    /**
     * Get chosen color scheme
     *
     * @return 'auto'|'light'|'dark' auto to follow the device, as long as nothing has been chosen
     */
    public function getColorScheme(): string
    {
        if (!isset($_COOKIE['galette_dark_mode'])) {
            return 'auto';
        }
        return $this->isDarkModeEnabled() ? 'dark' : 'light';
    }

    /**
     * Is user currently up to date?
     * An up-to-date member is active and either due free, or with up-to-date
     * subscription
     */
    public function isUp2Date(): bool
    {
        return $this->uptodate && !$this->tfa_pending;
    }

    /**
     * Display logged in member name
     *
     * The full text is HTML, the name is escaped. The name alone is plain text.
     *
     * @param bool $only_name If we want only the name without any additional text
     */
    public function loggedInAs(bool $only_name = false): string
    {
        $n = $this->name . ' ' . ($this->surname ?? '') . ' (' . $this->login . ')';
        if ($only_name === false) {
            return sprintf(
                //TRANS: parameter is the logged in user name
                _T('Logged in as:<br/>%1$s'),
                htmlspecialchars($n, ENT_QUOTES)
            );
        } else {
            return $n;
        }
    }

    /**
     * Global getter method
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __get(string $name): mixed
    {
        $forbidden = ['logged', 'admin', 'active', 'superadmin', 'staff', 'cron', 'uptodate', 'tfa_pending'];
        if (in_array($name, $forbidden)) {
            throw new \RuntimeException('Property ' . $name . ' is forbidden!');
        }

        switch ($name) {
            case 'id':
                if (isset($this->$name)) {
                    return (int)$this->$name;
                }
                return null;
            case 'login':
            case 'lang':
                return $this->$name ?? null;
            default:
                if (!isset($this->$name)) {
                    throw new \RuntimeException('Property ' . $name . ' is not set!');
                }
                return $this->$name;
        }
    }

    /**
     * Global isset method
     * Required for twig to access properties via __get
     *
     * @param string $name name of the property we want to retrieve
     */
    public function __isset(string $name): bool
    {
        $forbidden = ['logged', 'admin', 'active', 'superadmin', 'staff', 'cron', 'uptodate', 'tfa_pending'];
        return isset($this->$name) && !in_array($name, $forbidden);
    }


    /**
     * get user access level
     */
    public function getAccessLevel(): int
    {

        if ($this->isSuperAdmin()) {
            return self::ACCESS_SUPERADMIN;
        } elseif ($this->isAdmin()) {
            return self::ACCESS_ADMIN;
        } elseif ($this->isStaff()) {
            return self::ACCESS_STAFF;
        } elseif ($this->isGroupManager()) {
            return self::ACCESS_MANAGER;
        } elseif ($this->isLogged()) {
            return self::ACCESS_USER;
        } else {
            return self::ACCESS_PUBLIC;
        }
    }
}
