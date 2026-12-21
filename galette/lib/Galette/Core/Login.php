<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use ArrayObject;
use Safe\DateTime;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Throwable;
use Galette\Repository\Groups;
use Galette\Repository\Members;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Entity\Status;
use Analog\Analog;
use RKA\Session;

/**
 * Default authentication class for galette
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Login extends Authentication
{
    public const string TABLE = Adherent::TABLE;
    public const string PK = 'login_adh';

    /** Preference holding the moment every session opened before has been closed */
    private const string SESSIONS_VALID_FROM = 'pref_sessions_valid_from';

    private bool $impersonated = false;

    /**
     * Fingerprint of the credentials this session was opened with; the super
     * administrator's ones while impersonating.
     *
     * A default value is required, see $tfa_pending.
     */
    private ?string $credentials = null;

    /**
     * When this session was opened; sessions from before an update have none.
     *
     * Impersonating does not change it: the session stays the one the super
     * administrator opened.
     */
    private int $opened_at = 0;

    /**
     * Instanciate object
     *
     * @param Db   $zdb  Database instance
     * @param I18n $i18n I18n instance
     */
    public function __construct(private readonly Db $zdb, private readonly I18n $i18n)
    {
    }

    /**
     * Get the login kept in session, in step with the account it belongs to
     *
     * When that account can no longer use it, the session is emptied (but the
     * language) and a login nobody is authenticated with is returned.
     *
     * @param Session $session Session
     * @param Db      $zdb     Database instance
     * @param I18n    $i18n    I18n instance
     */
    public static function fromSession(Session $session, Db $zdb, I18n $i18n): self
    {
        $login = $session->login;
        if ($login instanceof self) {
            if ($login->refresh()) {
                return $login;
            }
            Analog::log('Session of `' . $login->login . '` closed: account has changed, or sessions have been closed.', Analog::INFO);
            $session->clearAll();
            $session->i18n = $i18n;
        }

        return new self($zdb, $i18n);
    }

    /**
     * Login for the superuser
     *
     * @param string      $login       name
     * @param Preferences $preferences Preferences instance
     * @param bool        $challenge   Ask for a second factor, when one is set
     */
    public function logAdmin(string $login, Preferences $preferences, bool $challenge = true): bool
    {
        $back_from_impersonation = $this->impersonated;
        parent::logAdmin($login, $preferences);
        $this->impersonated = false;
        if (!$back_from_impersonation) {
            $this->opened_at = time();
        }
        $this->credentials = self::fingerprint(
            (string)$preferences->pref_admin_login,
            (string)$preferences->pref_admin_pass
        );

        //logAdmin does not go through logUser(), so the gate has to be applied
        //here too. Preferences are at hand, which is where this account keeps
        //its second factor. Returning from impersonation is the exception: that
        //session produced a code already, and it never stopped being the super
        //administrator's.
        if (
            $challenge
            && TwoFactorAuth::suspendedUntil($preferences) === null
            && (new TwoFactorSuperAdmin($preferences))->isEnabled()
        ) {
            $this->requireTwoFactor();
        }

        return true;
    }

    /**
     * Authenticate from cron
     *
     * @param string      $name        Service name
     * @param Preferences $preferences Preferences instance
     */
    public function logCron(string $name, Preferences $preferences): bool
    {
        //known cronable files
        $ok = ['reminder', 'mailing_queue', 'webhooks'];

        if (in_array($name, $ok)) {
            $this->resetState();
            $this->logged = true;
            $this->cron = true;
            $this->login = 'cron';
            $this->name = 'cron';
            $this->lang = $preferences->pref_lang;
            $this->i18n->changeLanguage($this->lang);
            return true;
        } else {
            throw new \RuntimeException('Not authorized!');
        }
    }

    /**
     * Log out user and unset variables
     */
    public function logOut(): bool
    {
        parent::logOut();
        $this->impersonated = false;
        $this->credentials = null;
        return true;
    }

    /**
     * Logs in user.
     *
     * @param string $user  user's login
     * @param string $passe user's password
     */
    public function logIn(string $user, string $passe): bool
    {
        try {
            $select = $this->select();
            $select->where(
                [
                    self::PK => $user,
                    'email_adh' => $user
                ],
                \Laminas\Db\Sql\Predicate\PredicateSet::OP_OR
            );

            $results = $this->zdb->execute($select);
            $log_suffix = '';
            if (isset($_SERVER['REMOTE_ADDR'])) {
                $log_suffix .= ' Client ' . $_SERVER['REMOTE_ADDR'];
            }
            if (isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $log_suffix .= ' X-Forwarded-For ' . $_SERVER['HTTP_X_FORWARDED_FOR'];
            }

            $row = $results->current();
            if ($row === null) {
                Analog::log(
                    'No entry found for login `' . $user . '`' . $log_suffix,
                    Analog::WARNING
                );
                return false;
            } else {
                //check if member is active
                if (!$row->activite_adh) {
                    Analog::log(
                        'Member `' . $user . ' is inactive!`' . $log_suffix,
                        Analog::WARNING
                    );
                    return false;
                }

                //check if passwords match
                $pw_checked = password_verify($passe, (string)$row->mdp_adh);

                if ($pw_checked === false) {
                    //Passwords mismatch. Log and return.
                    Analog::log(
                        'Passwords mismatch for login `' . $user . '`' . $log_suffix,
                        Analog::WARNING
                    );
                    return false;
                }

                //a real login ends any impersonation going on in this session
                $this->impersonated = false;
                $this->logUser($row);
                $this->credentials = self::fingerprint((string)$row->mdp_adh);
                return true;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred logging in `' . $user . '`', Analog::WARNING);
            throw $e;
        }
    }

    /**
     * Get select query without where clause
     */
    private function select(): Select
    {
        $select = $this->zdb->select(self::TABLE, 'a');
        $select->columns(
            [
                'id_adh',
                'login_adh',
                'bool_admin_adh',
                'nom_adh',
                'prenom_adh',
                'mdp_adh',
                'pref_lang',
                'activite_adh',
                'bool_exempt_adh',
                'date_echeance'
            ]
        )->join(
            ['b' => PREFIX_DB . Status::TABLE],
            'a.' . Status::PK . '=b.' . Status::PK,
            ['priorite_statut']
        );
        return $select;
    }

    /**
     * Log in the member an API token belongs to
     *
     * The token stands for the credentials: no password is checked, and no
     * second factor is asked for, since the token was handed out to a member
     * already fully logged in. An inactive member is refused, as on login.
     *
     * @param int $id Member id
     */
    public function logFromApiToken(int $id): bool
    {
        try {
            $select = $this->select();
            $select->where([Adherent::PK => $id]);
            $row = $this->zdb->execute($select)->current();
            if ($row === null) {
                Analog::log('No member found for API token owner #' . $id, Analog::WARNING);
                return false;
            }
            if (!$row->activite_adh) {
                Analog::log('API token owner #' . $id . ' is inactive', Analog::WARNING);
                return false;
            }

            $this->logUser($row, challenge: false);
            return true;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred logging in API token owner #' . $id, Analog::WARNING);
            //may have failed halfway
            $this->resetState();
            return false;
        }
    }

    /**
     * Populate object after successful login
     *
     * @param ArrayObject<string, int|string> $row       User information
     * @param bool                            $challenge Whether a second factor may be asked for
     */
    private function logUser(ArrayObject $row, bool $challenge = true): void
    {
        $this->resetState();
        Analog::log('User `' . $row->login_adh . '` logged in.', Analog::INFO);
        $this->id = (int)$row->id_adh;
        if (!$this->impersonated) {
            $this->opened_at = time();
        }
        $this->lang = $row->pref_lang;
        $this->i18n->changeLanguage($this->lang);
        $this->logged = true;
        $this->auth_time = time();
        $this->setAccountState($row);
        //Staff members and admins are de facto groups managers. For all
        //others, get managed groups
        if (
            !$this->isSuperAdmin()
            && !$this->isAdmin()
            && !$this->isStaff()
        ) {
            $this->managed_groups = Groups::getMemberGroupIds(
                $this->zdb,
                $this->id,
                managed: true
            );
        }

        if ($challenge && $this->needsTwoFactor()) {
            $this->requireTwoFactor();
        }
    }

    /**
     * Set what depends on the current state of the account
     *
     * @param ArrayObject<string, int|string> $row User information
     */
    private function setAccountState(ArrayObject $row): void
    {
        $this->login = $row->login_adh;
        $this->name = $row->nom_adh;
        $this->surname = $row->prenom_adh;
        $this->admin = (bool)$row->bool_admin_adh;
        $this->active = (bool)$row->activite_adh;
        $this->staff = (int)$row->priorite_statut < Members::NON_STAFF_MEMBERS;
        //check if member is up to date
        if ($row->bool_exempt_adh) {
            //member is due free, he's up to date.
            $this->uptodate = true;
        } elseif ($row->date_echeance == null) {
            //let's check from end date, if present
            $this->uptodate = false;
        } else {
            $ech = new DateTime($row->date_echeance);
            $now = new DateTime();
            $now->setTime(0, 0, 0);
            $this->uptodate = $ech >= $now;
        }
    }

    /**
     * Read the account again
     *
     * Language is left alone: it may have been changed since login.
     *
     * @return bool False if the account can no longer use this session
     */
    private function refresh(): bool
    {
        if (!$this->logged) {
            return true;
        }

        if ($this->superadmin) {
            $values = $this->readSuperAdminPreferences();
            return $this->opened_at >= (int)($values[self::SESSIONS_VALID_FROM] ?? 0)
                && $this->checkCredentials(self::fingerprintSuperAdmin($values));
        }

        if (!isset($this->id)) {
            return false;
        }

        //one row per managed group, to get everything from a single query
        $select = $this->select();
        $select->join(
            name: ['gm' => PREFIX_DB . Group::GROUPSMANAGERS_TABLE],
            on: 'a.' . Adherent::PK . '=gm.' . Adherent::PK,
            columns: [Group::PK],
            type: Select::JOIN_LEFT
        )->where(['a.' . Adherent::PK => $this->id]);
        //read along, to keep a single query
        $select->columns(
            [
                ...$select->getRawState(Select::COLUMNS),
                'sessions_valid_from' => new Expression(
                    '(SELECT val_pref FROM ' . PREFIX_DB . Preferences::TABLE
                    . " WHERE nom_pref = '" . self::SESSIONS_VALID_FROM . "')"
                ),
            ]
        );

        $row = null;
        $managed_groups = [];
        foreach ($this->zdb->execute($select) as $row) {
            $id_group = (int)$row->{Group::PK};
            if ($id_group > 0) {
                $managed_groups[$id_group] = $id_group;
            }
        }

        //same policy as on login: an inactive member can only be impersonated
        if ($row === null || !$row->activite_adh && !$this->impersonated) {
            return false;
        }

        //every session opened until then has been closed
        if ($this->opened_at < (int)$row->sessions_valid_from) {
            return false;
        }

        $credentials = $this->impersonated
            ? $this->getSuperAdminFingerprint()
            : self::fingerprint((string)$row->mdp_adh);
        if (!$this->checkCredentials($credentials)) {
            return false;
        }

        $this->setAccountState($row);
        //as on login, staff members and admins do not need them
        $this->managed_groups = $this->admin || $this->staff ? [] : $managed_groups;
        return true;
    }

    /**
     * Keep this session open once every session opened until a moment has been closed from it
     *
     * @param int $since Timestamp sessions must have been opened from
     */
    public function keepOpenSince(int $since): void
    {
        if ($this->logged) {
            $this->opened_at = max($this->opened_at, $since);
        }
    }

    /**
     * Keep this session open once the password of a member has been changed from it
     *
     * @param int $id Member the password has been changed for
     */
    public function passwordChanged(int $id): void
    {
        if (!$this->logged || $this->superadmin || $this->impersonated || $this->id !== $id) {
            return;
        }

        $select = $this->zdb->select(self::TABLE);
        $select->columns(['mdp_adh'])->where([Adherent::PK => $id]);
        $row = $this->zdb->execute($select)->current();
        if ($row) {
            $this->credentials = self::fingerprint((string)$row->mdp_adh);
        }
    }

    /**
     * Are credentials still the ones this session was opened with?
     *
     * @param string $current Fingerprint of current credentials
     */
    private function checkCredentials(string $current): bool
    {
        //session written before fingerprints existed: hold it to the current one
        $this->credentials ??= $current;
        return hash_equals($this->credentials, $current);
    }

    /**
     * Fingerprint of current super administrator credentials
     *
     * Read from database: preferences need a login to be loaded.
     */
    private function getSuperAdminFingerprint(): string
    {
        return self::fingerprintSuperAdmin($this->readSuperAdminPreferences());
    }

    /**
     * Read super administrator credentials, and when sessions have been closed
     *
     * @return array<string, string>
     */
    private function readSuperAdminPreferences(): array
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->columns(['nom_pref', 'val_pref'])
            ->where(['nom_pref' => ['pref_admin_login', 'pref_admin_pass', self::SESSIONS_VALID_FROM]]);
        $values = [];
        foreach ($this->zdb->execute($select) as $row) {
            $values[$row->nom_pref] = (string)$row->val_pref;
        }
        return $values;
    }

    /**
     * Fingerprint super administrator credentials
     *
     * @param array<string, string> $values Preferences, as readSuperAdminPreferences() gives them
     */
    private static function fingerprintSuperAdmin(array $values): string
    {
        return self::fingerprint($values['pref_admin_login'] ?? '', $values['pref_admin_pass'] ?? '');
    }

    /**
     * Fingerprint credentials, so that password hashes do not end in session files
     *
     * @param string ...$credentials Stored credentials
     */
    private static function fingerprint(string ...$credentials): string
    {
        return hash('sha256', implode("\0", $credentials));
    }

    /**
     * Does the member owe a second factor?
     *
     * Asked here rather than from the controller so that every caller is
     * covered, including the ones outside the core that call logIn() then
     * isLogged() on their own.
     */
    private function needsTwoFactor(): bool
    {
        //impersonating does not change who is at the keyboard: the operator has
        //already produced their own second factor, and asking for the target's
        //would hold the session at a challenge nobody can answer -- the way
        //back sits behind the authentication middleware
        if ($this->impersonated) {
            return false;
        }

        if (!isset($this->id)) {
            return false;
        }

        $secret = new TwoFactorSecret($this->zdb);
        return $secret->load($this->id) && $secret->isEnabled() && !$this->isTwoFactorSuspended();
    }

    /**
     * Has galette:twofactor:suspend stopped asking for codes?
     *
     * Preferences are not injected: this object is serialized into the session,
     * and carrying the whole preference set in there would both bloat it and
     * serve stale values.
     */
    private function isTwoFactorSuspended(): bool
    {
        try {
            $select = $this->zdb->select(Preferences::TABLE);
            $select->columns(['val_pref'])->where(['nom_pref' => 'pref_2fa_suspended_until'])->limit(1);
            $result = $this->zdb->execute($select)->current();
            if ($result !== null) {
                return (int)$result->val_pref > time();
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot read second factor suspension', Analog::WARNING);
        }

        //a suspension that cannot be read is not one: members holding a second
        //factor keep being asked for it
        return false;
    }

    /**
     * Impersonate user
     *
     * @param int $id Member ID
     */
    public function impersonate(int $id): bool
    {
        if (!$this->isSuperAdmin()) {
            throw new \RuntimeException(
                'Only superadmin can impersonate!'
            );
        }

        Analog::log('Impersonating `' . $id . '`...', Analog::INFO);
        try {
            $select = $this->select();
            $select->where([Adherent::PK => $id]);

            $results = $this->zdb->execute($select);
            $row = $results->current();
            if ($row === null) {
                Analog::log(
                    'No entry found for id `' . $id . '`',
                    Analog::WARNING
                );
                return false;
            } else {
                $this->impersonated = true;
                $this->superadmin = false;
                $this->logUser($row);
                return true;
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred impersonating member `' . $id . '`', Analog::WARNING);
            return false;
        }
    }

    /**
     * Does this login already exist?
     *
     * @param string $user the username
     */
    public function loginExists(string $user): bool
    {
        try {
            $select = $this->zdb->select(self::TABLE);
            $select->where([self::PK => $user]);
            $results = $this->zdb->execute($select);
            /* We got results: user already exists */
            return $results->count() > 0;
        } catch (Throwable $e) {
            Logs::exception($e, 'Cannot check if login exists', Analog::WARNING);
            /* If an error occurs, we consider that username already exists */
            return true;
        }
    }

    /**
     * Is impersonated
     */
    public function isImpersonated(): bool
    {
        return $this->impersonated;
    }

    /**
     * Set id
     *
     * @param int $id ID to set
     *
     * @return $this
     */
    public function setId(int $id): self
    {
        $this->id = $id;
        return $this;
    }
}
