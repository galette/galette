<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Core\Logs;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Controllers\Attributes\Route;
use Galette\Core\AuthThrottle;
use Galette\Core\Galette;
use Galette\Core\Login;
use Galette\Core\TwoFactorAuth;
use Galette\Core\Password;
use Galette\Core\GaletteMail;
use Galette\Entity\Adherent;
use Galette\Entity\Texts;
use Galette\OAuth\PendingAuthorization;
use Galette\Util\Release;

/**
 * Galette authentication controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class AuthController extends AbstractController
{
    /**
     * Prefix of the cookie silencing the invitation to hold a second factor.
     *
     * The account identifier is appended to it: one cookie per account and not
     * one per browser, or the first member to decline on a shared computer
     * would answer for everybody logging in after them.
     */
    public const string TFA_SUGGESTION_COOKIE = 'hide_galette_2fa_suggestion';

    /**
     * Application mode, read from the container rather than from GALETTE_MODE
     * so that the maintenance mode can be tested
     */
    #[Inject("galette.mode")]
    protected string $galette_mode;

    /**
     * Whether Galette is under maintenance, when only the super administrator
     * can log in
     */
    private function isUnderMaintenance(): bool
    {
        return $this->galette_mode === Galette::MODE_MAINT;
    }

    /**
     * Why a login attempt is refused before its credentials are checked
     *
     * Under maintenance, only the super administrator logs in. Other accounts
     * are refused before their credentials are checked: nothing tells whether
     * the account exists, and nothing counts as a failure.
     *
     * @param string $nick     Login
     * @param string $password Password
     *
     * @return ?string Message to display, null when the attempt goes on
     */
    private function loginFault(string $nick, string $password): ?string
    {
        if (trim($nick) === '' || trim($password) === '') {
            return _T("You must provide both login and password.");
        }

        if ($this->isUnderMaintenance() && $nick !== $this->preferences->pref_admin_login) {
            return _T("Galette is currently under maintenance, only the super administrator can log in.");
        }

        return null;
    }

    /**
     * Log in
     *
     * @param ?string $r Redirect after login
     */
    #[Route(
        name: 'login',
        pattern: '/login[/{r:.+}]',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function login(
        Request $request,
        Response $response,
        PendingAuthorization $pending,
        ?string $r = null
    ): Response {
        //store redirect path if any
        if (
            $r !== null
            && $r != '/logout'
            && $r != '/login'
        ) {
            $this->session->urlRedirect = $r;
        }

        if (!$this->login->isLogged()) {
            // display page
            $this->view->render(
                $response,
                'pages/index.html.twig',
                [
                    'page_title'    => _T("Login"),
                    'application'   => $pending->prepareForm(),
                    'maintenance'   => $this->isUnderMaintenance(),
                ]
            );
            return $response;
        } else {
            return $this->galetteRedirect($request, $response);
        }
    }

    /**
     * Do login
     */
    #[Route(
        name: 'dologin',
        pattern: '/login',
        methods: ['POST'],
        requiresAuth: false
    )]
    public function doLogin(
        Request $request,
        Response $response,
        \Galette\Util\Password $checkpass,
        Release $release,
        AuthThrottle $throttle,
        TwoFactorAuth $tfa,
        PendingAuthorization $pending
    ): Response {
        $post =  $this->getPostedData($request);
        $nick = $post['login'] ?? '';
        $password = $post['password'] ?? '';

        $fault = $this->loginFault((string)$nick, (string)$password);
        if ($fault !== null) {
            $this->flash->addMessage('loginfault', $fault);
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('login'));
        }

        //evaluated before any credential check, so that a locked out caller
        //costs nothing but a lookup
        $delay = $throttle->getRetryDelay((string)$nick);
        if ($delay > 0) {
            //no countdown on the page: how long is left is a measure of what
            //has been tried on this account, and whoever is refused has no
            //business learning it. It is in the history and in the log.
            $this->flash->addMessage(
                'loginfault',
                _T("Too many failed attempts. Please try again later.")
            );
            $this->history->add(_T("Authentication throttled"), (string)$nick);
            Analog::log(
                'Authentication throttled for `' . $nick . '`, ' . $delay . ' seconds left.',
                Analog::INFO
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('login'));
        }

        //the session may already be open: what matters is the outcome of this
        //attempt, not the state the session was in before it
        $authenticated = $this->authenticate((string)$nick, (string)$password);

        if ($authenticated && $this->login->isTwoFactorPending()) {
            //credentials are accepted, the session is not logged in yet. Storing
            //it is safe and avoids carrying the password over to the next
            //request: isLogged() stays false, so Authenticate keeps refusing.
            $this->session->login = $this->login;
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('two-factor'));
        }

        if ($authenticated && $this->login->isLogged()) {
            $throttle->recordSuccess((string)$nick);

            //privileges just changed: rotate the session id so that an
            //identifier known before authentication cannot be reused
            \RKA\Session::regenerate();

            if (
                $this->login->isSuperAdmin()
                || $this->login->isAdmin()
                || $this->login->isStaff()
            ) {
                $this->flashDeprecatedConstants();

                $this->flashNewReleases($release);
            }

            $this->suggestSecondFactor($tfa, $pending);

            if (!$checkpass->isValid($password)) {
                //password is no longer valid with current rules, must be changed
                $this->flash->addMessage(
                    'warning_detected',
                    _T("Your password is too weak! Please consider updating it.")
                    . '<br/> -' . implode('<br/>', $checkpass->getErrors())
                );
            }
            $this->session->login = $this->login;
            $this->history->add(_T("Login"));
            return $this->galetteRedirect($request, $response);
        } else {
            $throttle->recordFailure((string)$nick);
            //the message stays the same whether the account exists or not
            $this->flash->addMessage('error_detected', _T("Login failed."));
            $this->history->add(_T("Authentication failed"), $nick);
            return $response->withStatus(301)->withHeader('Location', $this->routeparser->urlFor('login'));
        }
    }

    /**
     * Check credentials, and log in when they are right
     *
     * @param string $nick     Login
     * @param string $password Password
     *
     * @return bool Whether this attempt succeeded, a second factor may still be required
     */
    private function authenticate(string $nick, string $password): bool
    {
        if ($nick !== $this->preferences->pref_admin_login) {
            return $this->login->logIn($nick, $password);
        }

        return password_verify($password, $this->preferences->pref_admin_pass)
            && $this->login->logAdmin($nick, $this->preferences);
    }

    /**
     * Warn about removed constants still defined
     */
    private function flashDeprecatedConstants(): void
    {
        $deprecated_constants = [
            'NON_UTF_DBCONNECT',
            'GALETTE_CARD_WIDTH',
            'GALETTE_CARD_HEIGHT',
            'GALETTE_CARD_COLS',
            'GALETTE_CARD_ROWS'
        ];

        foreach ($deprecated_constants as $deprecated_constant) {
            if (defined($deprecated_constant)) {
                $this->flash->addMessage(
                    'warning',
                    sprintf(
                        'It appears you are using %1$s constant, that has been removed in current release.',
                        $deprecated_constant
                    )
                );
            }
        }
    }

    /**
     * Inform about new Galette and plugins releases
     *
     * @param Release $release Release
     */
    private function flashNewReleases(Release $release): void
    {
        //check for new release
        try {
            if ($release->checkNewRelease()) {
                Analog::log(
                    sprintf(
                        'A new Galette release is available: %s (current %s)',
                        $release->getLatestRelease(),
                        GALETTE_VERSION
                    ),
                    Analog::INFO
                );
                $this->flash->addMessage(
                    'info',
                    [
                        'title' => _T('A new Galette release is available.'),
                        'message' => sprintf(
                            _T('You currently use Galette %1$s, and %2$s is available.'),
                            GALETTE_VERSION,
                            $release->getLatestRelease()
                        )
                    ]
                );
            }
        } catch (\Throwable $e) {
            Logs::exception($e, 'Error looking for new release', Analog::ERROR);
        }

        //check for new plugins releases
        try {
            $plugins_updates = count($release->getPluginsUpdates());
            if ($plugins_updates > 0) {
                $this->flash->addMessage(
                    'info',
                    sprintf(
                        '<a href="%1$s">%2$s</a>',
                        $this->routeparser->urlFor('plugins'),
                        sprintf(
                            //TRANS: %1$d is the number of plugins that have a new release
                            _Tn('%1$d plugin has a new release available', '%1$d plugins have a new release available', $plugins_updates),
                            $plugins_updates
                        )
                    )
                );
            }
        } catch (\Throwable $e) {
            Logs::exception($e, 'Error looking for new plugins releases', Analog::ERROR);
        }
    }

    /**
     * Invite an account that holds no second factor to enrol.
     *
     * The mandatory policies are held back, so nothing drives anybody to
     * enrol: an instance that turned the second factor on would see it used by
     * nobody. Offered to every account, and not only to the ones that read the
     * whole membership, because a member's own file is their civil status,
     * their address and their contributions. Told once at login rather than
     * shown on every page, and silenced by a cookie, the way the telemetry
     * reminder is.
     *
     * @param TwoFactorAuth        $tfa     Second factor service
     * @param PendingAuthorization $pending Application the member signs in for
     */
    private function suggestSecondFactor(TwoFactorAuth $tfa, PendingAuthorization $pending): void
    {
        //enrolment is refused there
        if (Galette::isDemo()) {
            return;
        }

        $cookie = $this->suggestionCookie();
        if (isset($_COOKIE[$cookie]) && $_COOKIE[$cookie]) {
            return;
        }

        //nothing to say when the policy already requires it: that is the
        //middleware's job; nor while it is suspended, enrolment would fail
        if ($tfa->isSuspended() || $tfa->isRequiredFor($this->login)) {
            return;
        }

        if ($tfa->storeFor($this->login)->isEnabled()) {
            return;
        }

        //members on their way to an application have something else to answer
        if ($pending->isWaiting()) {
            return;
        }

        //the name travels with the invitation: the page that offers to silence
        //it has no business knowing how it is built
        $this->flash->addMessage('suggest_two_factor', $cookie);
    }

    /**
     * Name of the cookie silencing the invitation for the account logging in.
     *
     * The super administrator is not a member and holds no identifier of its
     * own: it is the only account carrying 0, which is enough to tell it from
     * the others.
     */
    private function suggestionCookie(): string
    {
        return self::TFA_SUGGESTION_COOKIE . '_' . (int)$this->login->id;
    }

    /**
     * Log out
     */
    #[Route(
        name: 'logout',
        pattern: '/logout',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function logout(Response $response): Response
    {
        $this->login->logOut();
        $this->history->add(_T("Log off"));
        \RKA\Session::destroy();
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('slash'));
    }

    /**
     * Impersonate
     *
     * @param int $id Member to impersonate
     */
    #[Route(
        name: 'impersonate',
        pattern: '/impersonate/{id:\d+}',
        methods: ['POST']
    )]
    public function impersonate(Response $response, int $id): Response
    {
        $success = $this->login->impersonate($id);

        if ($success === true) {
            \RKA\Session::regenerate();
            $this->session->login = $this->login;
            $msg = sprintf(
                //TRANS: parameter is the login
                _T('Impersonating as %1$s'),
                $this->login->login
            );

            $this->history->add($msg);
            $this->flash->addMessage(
                'success_detected',
                $msg
            );
        } else {
            $msg = sprintf(
                //TRANS: parameter is the member identifier
                _T('Unable to impersonate as %1$s'),
                $id
            );
            $this->flash->addMessage(
                'error_detected',
                $msg
            );
            $this->history->add($msg);
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('slash'));
    }

    /**
     * End impersonate
     */
    #[Route(
        name: 'unimpersonate',
        pattern: '/unimpersonate',
        methods: ['POST']
    )]
    public function unimpersonate(Request $request, Response $response): Response
    {
        if (!$this->login->isImpersonated()) {
            //this route grants super administrator rights back; it must only be
            //reachable from a session that is actually impersonating someone.
            Analog::log(
                'Trying to unimpersonate while not impersonating!',
                Analog::WARNING
            );
            $this->history->add(_T("Attempt to unimpersonate from a non impersonated session"));
            throw new HttpForbiddenException($request);
        }

        $login = new Login($this->zdb, $this->i18n);
        //no second factor on the way back: this session produced one to become
        //the super administrator in the first place, and it never lost that
        $login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
        $this->history->add(_T("Impersonating ended"));
        \RKA\Session::regenerate();
        $this->session->login = $login;
        $this->login = $login;
        $this->flash->addMessage(
            'success_detected',
            _T("Impersonating ended")
        );
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('slash'));
    }

    /**
     * Lost password page
     */
    #[Route(
        name: 'password-lost',
        pattern: '/password-lost',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function lostPassword(Response $response): Response
    {
        if ($this->preferences->pref_mail_method === GaletteMail::METHOD_DISABLED) {
            throw new \RuntimeException('Mailing disabled.');
        }
        if (!GaletteMail::canBuildLinks($this->preferences)) {
            $this->flash->addMessage(
                'error_detected',
                _T("Password recovery is not available. Please contact an administrator.")
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('slash'));
        }
        // display page
        $this->view->render(
            $response,
            'pages/password_lost.html.twig',
            [
                'page_title'    => _T("Password recovery")
            ]
        );
        return $response;
    }

    /**
     * Retrieve password procedure
     */
    #[Route(
        name: 'retrieve-pass',
        pattern: '/retrieve-pass[/{' . Adherent::PK . ':\d+}]',
        methods: ['POST'],
        requiresAuth: false
    )]
    public function retrievePassword(
        Request $request,
        Response $response,
        AuthThrottle $throttle,
        ?int $id_adh = null
    ): Response {
        $redirect_url = $this->routeparser->urlFor('slash');
        $adh = $this->getStaffRecoveryMember($id_adh);
        $from_admin = $adh !== null;
        if ($from_admin) {
            $redirect_url = $this->routeparser->urlFor('member', ['id' => (string)$id_adh]);
            //a public route, the authentication middleware did not trust it
            GaletteMail::trustRequest();
        }

        if (
            ($this->login->isLogged()
            || $this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED)
            && !$from_admin
        ) {
            if ($this->preferences->pref_mail_method == GaletteMail::METHOD_DISABLED) {
                $this->flash->addMessage(
                    'error_detected',
                    _T("Email sent is disabled in the preferences. Ask galette admin")
                );
            }
            return $response
                ->withStatus(301)
                ->withHeader('Location', $redirect_url);
        }

        //the link in the mail would be built on the Host header of this
        //anonymous request, which is whatever its sender chose: the token would
        //go to their server. GaletteMail refuses to send it anyway, but only
        //once the account has been found: refuse before, for any login.
        if (!GaletteMail::canBuildLinks($this->preferences)) {
            Analog::log(
                'Password recovery refused: Galette base URL is not set.',
                Analog::WARNING
            );
            $this->flash->addMessage(
                'error_detected',
                _T("Password recovery is not available. Please contact an administrator.")
            );
            return $response
                ->withStatus(301)
                ->withHeader('Location', $redirect_url);
        }

        if ($from_admin) {
            //a stored member has a login, empty when none has been set
            $login_adh = $adh->login ?? '';
        } else {
            $post = $this->getPostedData($request);
            $login_adh = htmlspecialchars((string)$post['login'], ENT_QUOTES);

            //anybody can ask, and what it does is send a mail to somebody
            //else: without a limit, that is a way to fill the mailbox of a
            //member, and to walk through logins to find out which ones exist
            $delay = $throttle->getRecoveryDelay($login_adh);
            if ($delay > 0) {
                $this->refuseThrottledRecovery($login_adh, $delay);
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $redirect_url);
            }
            $throttle->recordRecovery($login_adh);

            $adh = $this->factory->make(Adherent::class, ['args' => $login_adh]);
        }

        if ($adh->id != '') {
            //account has been found, proceed
            $this->sendRecoveryMail($adh, $login_adh, $from_admin);
        } else {
            //account has not been found
            $this->recordUnknownRecovery($login_adh, $from_admin);
        }

        if ($from_admin === false) {
            //one answer for every outcome, and the same one: whether an
            //account exists, whether it holds a usable address, whether the
            //mail went out. Anything else here is a way to find out which
            //logins are real, one request at a time. What happened is in the
            //history, where only staff can read it.
            $this->flash->addMessage(
                'success_detected',
                _T("If an account matches, an email has been sent to its address.<br/>Please check your inbox and follow the instructions.")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    /**
     * Get the member staff asks a new password link for
     *
     * @param ?int $id_adh Member id, if any
     *
     * @return ?Adherent Member, when staff can manage its credentials
     */
    private function getStaffRecoveryMember(?int $id_adh): ?Adherent
    {
        if ($id_adh === null) {
            return null;
        }
        $adh = $this->factory->make(Adherent::class, ['args' => $id_adh]);
        //permission may be granted on some groups only: check it on the member
        if (
            $adh->id !== null
            && $this->accessControl->can('member:credentials', $adh)
            && !$adh->outranks($this->login)
        ) {
            return $adh;
        }
        return null;
    }

    /**
     * Refuse a throttled password recovery
     *
     * @param string $login_adh Requested login
     * @param int    $delay     Seconds left
     */
    private function refuseThrottledRecovery(string $login_adh, int $delay): void
    {
        $this->flash->addMessage(
            'error_detected',
            _T("Too many requests. Please try again later.")
        );
        $this->history->add(_T("Password recovery throttled"), $login_adh);
        Analog::log(
            'Password recovery throttled for `' . $login_adh . '`, ' . $delay . ' seconds left.',
            Analog::INFO
        );
    }

    /**
     * Send password recovery mail to a found member
     *
     * @param Adherent $adh        Member
     * @param string   $login_adh  Requested login
     * @param bool     $from_admin Whether staff asked
     */
    private function sendRecoveryMail(Adherent $adh, string $login_adh, bool $from_admin): void
    {
        if (!GaletteMail::isValidEmail($adh->email ?? '')) {
            $this->recoveryFailed(
                str_replace(
                    '%s',
                    $login_adh,
                    _T("Your account (%s) do not contain any valid email address")
                ),
                $from_admin
            );
            return;
        }

        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
        $texts
            ->setMember($adh)
            ->setNoContribution();

        //check if account is active
        if (!$adh->isActive()) { //https://bugs.galette.eu/issues/1529
            $res = true;
            $text_id = 'pwddisabled';
        } else {
            $password = new Password($this->zdb);
            $res = $password->generateNewPassword((int)$adh->id);
            $text_id = 'pwd';
            $texts
                ->setLinkValidity()
                ->setChangePasswordURI($password);
        }

        if ($res !== true) {
            $this->recoveryFailed(
                str_replace(
                    '%s',
                    $login_adh,
                    _T("An error occurred storing temporary password for %s. Please inform an admin.")
                ),
                $from_admin
            );
            return;
        }

        $texts->getTexts($text_id, $adh->language);

        $mail = $this->factory->make(GaletteMail::class);
        $mail->setSubject($texts->getSubject());
        $mail->setRecipients(
            [
                $adh->email => $adh->sname
            ]
        );

        $mail->setMessage($texts->getBody());
        $sent = $mail->send();

        if ($sent == GaletteMail::MAIL_SENT) {
            $this->history->add(
                str_replace(
                    '%s',
                    $login_adh,
                    _T("Email sent to '%s' for password recovery.")
                )
            );
            if ($from_admin === true) {
                $this->flash->addMessage(
                    'success_detected',
                    _T("An email has been sent to the member.")
                );
            }
        } else {
            $this->recoveryFailed(
                str_replace(
                    '%s',
                    $login_adh,
                    _T("A problem happened while sending password for account '%s'")
                ),
                $from_admin
            );
        }
    }

    /**
     * Record a password recovery for an account that has not been found
     *
     * @param string $login_adh  Requested login
     * @param bool   $from_admin Whether staff asked
     */
    private function recordUnknownRecovery(string $login_adh, bool $from_admin): void
    {
        if (GaletteMail::isValidEmail($login_adh)) {
            $str = str_replace(
                '%s',
                $login_adh,
                _T("Mails address %s does not exist")
            );
        } else {
            $str = str_replace(
                '%s',
                $login_adh,
                _T("Login %s does not exist")
            );
        }
        $this->recoveryFailed($str, $from_admin);
    }

    /**
     * Record a password recovery failure; staff is told
     *
     * @param string $str        Failure message
     * @param bool   $from_admin Whether staff asked
     */
    private function recoveryFailed(string $str, bool $from_admin): void
    {
        $this->history->add($str);
        if ($from_admin === true) {
            $this->flash->addMessage('error_detected', $str);
        }
    }

    /**
     * Password recovery page
     */
    #[Route(
        name: 'password-recovery',
        pattern: '/password-recovery/{hash}',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function recoverPassword(Response $response, string $hash, Password $password): Response
    {
        if (!$password->isTokenValid($hash)) {
            $this->flash->addMessage(
                'warning_detected',
                _T("This link is no longer valid. You should ask to retrieve your password again.")
            );
            return $response
                ->withStatus(301)
                ->withHeader(
                    'Location',
                    $this->routeparser->urlFor('password-lost')
                );
        }

        // display page
        $this->view->render(
            $response,
            'pages/password_recover.html.twig',
            [
                'hash'          => $hash,
                'page_title'    => _T("Password recovery")
            ]
        );
        return $response;
    }

    /**
     * Password recovery
     */
    #[Route(
        name: 'do-password-recovery',
        pattern: '/password-recovery',
        methods: ['POST'],
        requiresAuth: false
    )]
    public function doRecoverPassword(
        Request $request,
        Response $response,
        Password $password,
        \Galette\Util\Password $checkpass
    ): Response {
        $post = $this->getPostedData($request);

        if (!$id_adh = $password->isTokenValid((string)$post['hash'])) {
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('password-recovery', ['hash' => $post['hash']])
            );
        }

        $checkpass->setAdherent($this->factory->make(Adherent::class, ['args' => $id_adh, 'deps' => false]));

        $errors = [];
        if ($post['mdp_adh'] == '') {
            $errors[] = _T("No password");
        } elseif (isset($post['mdp_adh2'])) {
            if (strcmp((string)$post['mdp_adh'], $post['mdp_adh2'])) {
                $errors[] = _T("- The passwords don't match!");
            } elseif (!$checkpass->isValid($post['mdp_adh'])) {
                //password is not valid with current rules
                $errors[] = _T("Your password is too weak!")
                    . '<br/> -' . implode('<br/>', $checkpass->getErrors());
            } else {
                $res = Adherent::updatePassword(
                    $this->zdb,
                    $id_adh,
                    $post['mdp_adh']
                );
                if ($res !== true) {
                    $errors[] = _T("An error occurred while updating your password.");
                } else {
                    $this->history->add(
                        str_replace(
                            '%s',
                            (string)$id_adh,
                            _T("Password changed for member '%s'.")
                        )
                    );
                    $this->login->passwordChanged($id_adh);
                    //once password has been changed, we can remove the
                    //temporary password entry
                    $password->removeToken((string)$post['hash']);
                    return $this->redirect(
                        response: $response,
                        redirect_url: $this->routeparser->urlFor('slash'),
                        successes: [_T("Your password has been changed!")],
                        warnings: $this->getPasswordChangeWarnings((int)$id_adh)
                    );
                }
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('password-recovery', ['hash' => $post['hash']]),
            errors: $errors
        );
    }

    /**
     * Authentication attempts currently refused
     */
    #[Route(
        name: 'authAttempts',
        pattern: '/authentication-attempts',
        methods: ['GET']
    )]
    public function authAttempts(Response $response, AuthThrottle $throttle): Response
    {
        $this->view->render(
            $response,
            'pages/authentication_attempts.html.twig',
            [
                'page_title' => _T("Authentication attempts"),
                'locks'      => $throttle->getLocks()
            ]
        );
        return $response;
    }

    /**
     * Lift a refused authentication attempt, or all of them
     */
    #[Route(
        name: 'doAuthAttempts',
        pattern: '/authentication-attempts',
        methods: ['POST']
    )]
    public function doAuthAttempts(Request $request, Response $response, AuthThrottle $throttle): Response
    {
        $post = $this->getPostedData($request);

        if (isset($post['release_all'])) {
            $done = $throttle->releaseAll();
            $message = _T("All authentication counters have been lifted.");
        } else {
            $done = $throttle->release((int)($post['release'] ?? 0));
            $message = _T("The counter has been lifted.");
        }

        if ($done) {
            $this->history->add(_T("Authentication counters lifted"));
            $this->flash->addMessage('success_detected', $message);
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("Nothing to lift; it may have expired on its own.")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('authAttempts'));
    }
}
