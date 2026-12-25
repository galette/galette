<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\Login;
use Galette\Core\TwoFactorAuth;
use Galette\Core\TwoFactorSecret;
use Galette\Entity\Adherent;
use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Login kept in session tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class SessionLoginTest extends GaletteRoutingTestCase
{
    protected int $seed = 20261220130000;

    /**
     * Open a session as member one
     */
    private function openSession(): Login
    {
        $data = $this->dataAdherentOne();
        $login = new Login($this->zdb, $this->i18n);
        $this->assertTrue($login->logIn($data['login_adh'], $data['mdp_adh']));
        $this->session->login = $login;
        return $login;
    }

    /**
     * Open a session as super administrator
     */
    private function openSuperAdminSession(): Login
    {
        $login = new Login($this->zdb, $this->i18n);
        $login->logAdmin($this->preferences->pref_admin_login, $this->preferences);
        $this->session->login = $login;
        return $login;
    }

    /**
     * Get login from session, as each request does
     */
    private function nextRequest(): Login
    {
        return Login::fromSession($this->session, $this->zdb, $this->i18n);
    }

    /**
     * Change member one directly in database
     *
     * @param array<string, mixed> $values Values to set
     */
    private function updateMember(array $values): void
    {
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set($values)->where([Adherent::PK => $this->adh->id]);
        $this->zdb->execute($update);
    }

    /**
     * Change a preference directly in database
     *
     * @param string $name  Preference name
     * @param string $value Preference value
     */
    private function updatePreference(string $name, string $value): void
    {
        $update = $this->zdb->update(\Galette\Core\Preferences::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
    }

    /**
     * Get stored password of member one
     */
    private function getStoredPassword(): string
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns(['mdp_adh'])->where([Adherent::PK => $this->adh->id]);
        return (string)self::notNull($this->zdb->execute($select)->current())->mdp_adh;
    }

    /**
     * Assert session has been closed
     */
    private function assertClosed(): void
    {
        $this->session->leftover = 'anything';
        $login = $this->nextRequest();
        $this->assertFalse($login->isLogged());
        $this->assertFalse($login->isTwoFactorPending());
        $this->assertNull($login->id);
        $this->assertNull($this->session->login);
        $this->assertNull($this->session->leftover);
        //language remains
        $this->assertSame($this->i18n, $this->session->i18n);
        $this->assertFalse($this->nextRequest()->isLogged());
    }

    /**
     * Nothing to read for a visitor, whose session is left alone
     */
    public function testVisitor(): void
    {
        $this->session->leftover = 'anything';
        $this->assertSame(
            0,
            $this->countQueries(fn(): Login => $this->nextRequest(), 'SELECT')
        );
        $login = $this->nextRequest();
        $this->assertFalse($login->isLogged());
        $this->assertSame('anything', $this->session->leftover);

        //same when nobody is authenticated with the login in session
        $this->session->login = $login;
        $this->assertSame($login, $this->nextRequest());
        $this->assertSame('anything', $this->session->leftover);
    }

    /**
     * An unchanged account keeps its session, for a single query
     */
    public function testUnchanged(): void
    {
        $this->getMemberOne();
        $login = $this->openSession();
        $this->i18n->changeLanguage('fr_FR');

        $this->assertSame(
            1,
            $this->countQueries(fn(): Login => $this->nextRequest(), 'SELECT')
        );
        $this->assertSame($login, $this->nextRequest());
        $this->assertTrue($login->isLogged());
        $this->assertFalse($login->isGroupManager());
        $this->assertSame($this->adh->id, $login->id);
        //language chosen since login remains
        $this->assertSame('fr_FR', $this->i18n->getID());
        $this->i18n->changeLanguage('en_US');
    }

    /**
     * Inactive members cannot log in, nor keep a session
     */
    public function testInactive(): void
    {
        $this->getMemberOne();
        $this->openSession();
        $this->updateMember(['activite_adh' => $this->zdb->isPostgres() ? 'false' : 0]);
        $this->assertClosed();
    }

    /**
     * Removed members
     */
    public function testRemoved(): void
    {
        $this->getMemberOne();
        $this->openSession();
        $delete = $this->zdb->delete(Adherent::TABLE);
        $delete->where([Adherent::PK => $this->adh->id]);
        $this->zdb->execute($delete);
        $this->assertClosed();
    }

    /**
     * Flags follow the account, both ways
     */
    public function testFlags(): void
    {
        $this->getMemberOne();
        $login = $this->openSession();
        $this->assertFalse($login->isAdmin());
        $this->assertFalse($login->isStaff());
        $this->assertFalse($login->isUp2Date());

        $this->updateMember([
            'bool_admin_adh' => $this->zdb->isPostgres() ? 'true' : 1,
            'bool_exempt_adh' => $this->zdb->isPostgres() ? 'true' : 1,
            'nom_adh' => 'Renamed'
        ]);
        $this->assertTrue($this->nextRequest()->isAdmin());
        $this->assertTrue($login->isUp2Date());
        $this->assertSame('Renamed', $login->name);

        $this->updateMember([
            'bool_admin_adh' => $this->zdb->isPostgres() ? 'false' : 0,
            'id_statut' => 1
        ]);
        $this->assertFalse($this->nextRequest()->isAdmin());
        $this->assertTrue($login->isStaff());

        $this->updateMember(['id_statut' => 9]);
        $this->assertFalse($this->nextRequest()->isStaff());
        $this->assertTrue($login->isLogged());
    }

    /**
     * Managed groups follow the account
     */
    public function testManagedGroups(): void
    {
        $first = $this->logGroupManager();
        $second = $this->container->make(\Galette\Entity\Group::class);
        $second->setName('Another one');
        $this->assertTrue($second->store());
        $this->getMemberOne();

        $login = $this->openSession();
        $this->assertTrue($login->isGroupManager($first->getId()));
        $this->assertFalse($login->isGroupManager($second->getId()));

        $this->logSuperAdmin();
        $this->assertTrue($second->setManagers([$this->adh]));
        $this->assertSame(
            1,
            $this->countQueries(fn(): Login => $this->nextRequest(), 'SELECT')
        );
        $this->assertTrue($login->isGroupManager($first->getId()));
        $this->assertTrue($login->isGroupManager($second->getId()));
        $this->assertCount(2, $login->getManagedGroups());

        $this->assertTrue($first->setManagers([]));
        $this->assertTrue($second->setManagers([]));
        $this->assertFalse($this->nextRequest()->isGroupManager());
        $this->assertTrue($login->isLogged());
    }

    /**
     * A password changed from elsewhere
     */
    public function testPasswordChanged(): void
    {
        $this->getMemberOne();
        $this->openSession();
        Adherent::updatePassword($this->zdb, self::notNull($this->adh->id), 'An0th3r-p4ss');
        $this->assertClosed();
    }

    /**
     * A password changed from the recovery page, then from the member form
     */
    public function testOwnPasswordChanged(): void
    {
        $this->getMemberOne();
        $data = $this->dataAdherentOne();
        //used by controllers
        $this->assertTrue($this->login->logIn($data['login_adh'], $data['mdp_adh']));
        $this->session->login = $this->login;

        $password = new \Galette\Core\Password($this->zdb);
        $this->assertTrue($password->generateNewPassword(self::notNull($this->adh->id)));
        $newpass = 'An0th3r-p4ss';
        $test_response = $this->app->handle(
            $this->createRequest('do-password-recovery', [], 'POST')->withParsedBody([
                'hash' => $password->getToken(),
                'mdp_adh' => $newpass,
                'mdp_adh2' => $newpass
            ])
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Your password has been changed!']]);
        $this->assertTrue($this->nextRequest()->isLogged());

        $newpass = 'yet another biscuit';
        $stored = $this->getStoredPassword();
        $test_response = $this->app->handle(
            $this->createRequest('doEditMember', ['id' => (string)$this->adh->id], 'POST')->withParsedBody(
                ['mdp_adh' => $newpass, 'mdp_adh2' => $newpass, 'id_adh' => (string)$this->adh->id] + $data
            )
        );
        $this->assertSame(301, $test_response->getStatusCode());
        $this->expectFlashData(['success_detected' => ['Member account has been modified.']]);
        $this->assertNotSame($stored, $this->getStoredPassword());
        $this->assertTrue($this->nextRequest()->isLogged());

        //another member's password is not this session's concern
        $this->login->passwordChanged($this->adh->id + 1);
        $this->assertTrue($this->nextRequest()->isLogged());
    }

    /**
     * Super administrator credentials
     *
     * @return array<string, array{0: string}>
     */
    public static function credentialsProvider(): array
    {
        return [
            'login' => ['pref_admin_login'],
            'password' => ['pref_admin_pass'],
        ];
    }

    /**
     * Super administrator credentials changed from elsewhere
     *
     * @param string $name Preference name
     */
    #[DataProvider('credentialsProvider')]
    public function testSuperAdmin(string $name): void
    {
        $login = $this->openSuperAdminSession();
        $this->assertSame($login, $this->nextRequest());
        $this->assertTrue($login->isSuperAdmin());

        $this->updatePreference($name, 'changed');
        $this->assertClosed();
    }

    /**
     * Super administrator changing their own credentials
     */
    public function testOwnSuperAdminCredentialsChanged(): void
    {
        $login = $this->openSuperAdminSession();
        $this->assertTrue(
            $this->preferences->storeAdminCredentials('GSuperUser', 'an0th3r_s3cr3t', $login),
            print_r($this->preferences->getErrors(), return: true)
        );
        $login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        $this->assertTrue($this->nextRequest()->isSuperAdmin());
    }

    /**
     * An impersonated session follows the member, but belongs to the super administrator
     */
    public function testImpersonated(): void
    {
        $this->getMemberOne();
        $login = $this->openSuperAdminSession();
        $this->assertTrue($login->impersonate(self::notNull($this->adh->id)));

        Adherent::updatePassword($this->zdb, self::notNull($this->adh->id), 'An0th3r-p4ss');
        $this->updateMember([
            'activite_adh' => $this->zdb->isPostgres() ? 'false' : 0,
            'id_statut' => 1
        ]);
        $this->assertSame($login, $this->nextRequest());
        $this->assertTrue($login->isLogged());
        $this->assertTrue($login->isImpersonated());
        $this->assertTrue($login->isStaff());
        $this->assertFalse($login->isSuperAdmin());

        $this->updatePreference('pref_admin_pass', 'changed');
        $this->assertClosed();
    }

    /**
     * Sessions opened before every session has been closed
     */
    public function testSessionsClosed(): void
    {
        $this->getMemberOne();
        $login = $this->openSession();
        $this->updatePreference('pref_sessions_valid_from', (string)(time() - 10));
        $this->assertSame($login, $this->nextRequest());

        $this->updatePreference('pref_sessions_valid_from', (string)(time() + 10));
        $this->assertClosed();

        //signing in again opens a new session
        $since = time();
        $login = $this->openSession();
        $this->updatePreference('pref_sessions_valid_from', (string)$since);
        $this->assertSame($login, $this->nextRequest());
    }

    /**
     * The session every other one has been closed from stays open
     */
    public function testSessionsClosedButOne(): void
    {
        $login = $this->openSuperAdminSession();
        $since = time() + 10;
        $this->updatePreference('pref_sessions_valid_from', (string)$since);
        $login->keepOpenSince($since);
        $this->assertSame($login, $this->nextRequest());
        $this->assertTrue($login->isSuperAdmin());

        $this->updatePreference('pref_sessions_valid_from', (string)($since + 10));
        $this->assertClosed();

        //nobody is logged in: nothing to keep open
        $login = new Login($this->zdb, $this->i18n);
        $login->keepOpenSince($since);
        $this->session->login = $login;
        $this->assertFalse($this->nextRequest()->isLogged());
    }

    /**
     * Sessions written before closing them was possible have no opening time
     */
    public function testSessionsClosedFormerSession(): void
    {
        $this->getMemberOne();
        $login = $this->openSession();
        $opened_at = new \ReflectionProperty(Login::class, 'opened_at');
        $opened_at->setValue($login, 0);
        $this->assertSame($login, $this->nextRequest());

        $this->updatePreference('pref_sessions_valid_from', '1');
        $this->assertClosed();
    }

    /**
     * Impersonating keeps the session of the super administrator
     */
    public function testSessionsClosedWhileImpersonating(): void
    {
        $this->getMemberOne();
        $login = $this->openSuperAdminSession();
        $since = time() + 10;
        $this->updatePreference('pref_sessions_valid_from', (string)$since);
        //impersonating does not open a new session
        $this->assertTrue($login->impersonate(self::notNull($this->adh->id)));
        $this->assertClosed();

        $login = $this->openSuperAdminSession();
        $login->keepOpenSince($since);
        $this->assertTrue($login->impersonate(self::notNull($this->adh->id)));
        $this->assertSame($login, $this->nextRequest());
        //back from impersonation neither
        $login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        $this->assertSame($login, $this->nextRequest());
        $this->updatePreference('pref_sessions_valid_from', (string)($since + 10));
        $this->assertClosed();
    }

    /**
     * Impersonated member has been removed
     */
    public function testImpersonatedRemoved(): void
    {
        $this->getMemberOne();
        $login = $this->openSuperAdminSession();
        $this->assertTrue($login->impersonate(self::notNull($this->adh->id)));
        $delete = $this->zdb->delete(Adherent::TABLE);
        $delete->where([Adherent::PK => $this->adh->id]);
        $this->zdb->execute($delete);
        $this->assertClosed();
    }

    /**
     * A session owing a second factor still does
     */
    public function testSecondFactorPending(): void
    {
        $this->getMemberOne();
        $this->preferences->pref_2fa_mode = TwoFactorAuth::MODE_OPTIONAL;
        $secret = new TwoFactorSecret($this->zdb);
        $secret->create(self::notNull($this->adh->id), 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');
        $secret->enable();

        $login = $this->openSession();
        $this->updateMember(['id_statut' => 1]);
        $this->assertSame($login, $this->nextRequest());
        $this->assertTrue($login->isTwoFactorPending());
        $this->assertFalse($login->isLogged());
        $this->assertFalse($login->isStaff());

        $login->validateTwoFactor();
        $this->assertTrue($this->nextRequest()->isStaff());

        $login->requireTwoFactor();
        Adherent::updatePassword($this->zdb, self::notNull($this->adh->id), 'An0th3r-p4ss');
        $this->assertClosed();
    }

    /**
     * A session written by a previous version is kept, and held to current credentials
     */
    public function testSessionFromPreviousVersion(): void
    {
        $this->getMemberOne();
        $login = $this->openSession();
        $credentials = new \ReflectionProperty(Login::class, 'credentials');
        $credentials->setValue($login, value: null);

        $this->assertTrue($this->nextRequest()->isLogged());
        $this->assertNotNull($credentials->getValue($login));

        Adherent::updatePassword($this->zdb, self::notNull($this->adh->id), 'An0th3r-p4ss');
        $this->assertClosed();
    }

    /**
     * Stored password does not end in session
     */
    public function testStoredPasswordIsNotInSession(): void
    {
        $this->getMemberOne();
        $login = $this->openSession();
        $stored = $this->getStoredPassword();
        $this->assertStringStartsWith('$2y$', $stored);
        $this->assertStringNotContainsString($stored, print_r((array)$login, return: true));
    }

    /**
     * Going on with the session does not look like logging in
     */
    public function testNoLoginLogged(): void
    {
        global $galette_log_var;

        $this->getMemberOne();
        $this->openSession();
        $this->assertSame(1, substr_count((string)$galette_log_var, '` logged in.'));
        $this->assertTrue($this->nextRequest()->isLogged());
        $this->assertSame(1, substr_count((string)$galette_log_var, '` logged in.'));
    }
}
