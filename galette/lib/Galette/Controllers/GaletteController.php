<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Core\AuthThrottle;
use Galette\Core\Csp;
use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Entity\FieldsConfig;
use Galette\Entity\Social;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\ServerFactory;
use Galette\Repository\PaymentTypes;
use Galette\Navigation\NewsFeed;
use Galette\Util\Currency;
use Galette\Util\Telemetry;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Core\CurrencyChange;
use Galette\Core\Logo;
use Galette\Core\PrintLogo;
use Galette\Core\ServiceSwitches;
use Galette\Core\Galette;
use Galette\Core\GaletteMail;
use Galette\Core\MailingQueue;
use Galette\Core\Pagination;
use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\Core\ProvidedSecret;
use Galette\Core\SysInfos;
use Galette\Core\Themes;
use Galette\Core\TwoFactorAuth;
use Galette\Entity\FieldsCategories;
use Galette\Entity\Status;
use Galette\Entity\Texts;
use Galette\Entity\Reminder;
use Galette\Enums\PublicPageVisibility;
use Galette\Filters\MembersList;
use Galette\IO\Charts;
use Galette\Repository\Members;
use Galette\Repository\Reminders;

/**
 * Galette main controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class GaletteController extends AbstractController
{
    use RefererUrlTrait;

    #[Inject]
    protected Status $status;

    #[Inject]
    protected CurrencyChange $currencyChange;
    #[Inject]
    protected ServiceSwitches $switches;

    /**
     * Main route
     */
    #[Route(
        name: 'slash',
        pattern: '/',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function slash(Request $request, Response $response): Response
    {
        return $this->galetteRedirect($request, $response);
    }

    /**
     * System information
     */
    #[Route(
        name: 'sysinfos',
        pattern: '/system-information',
        methods: ['GET']
    )]
    public function systemInformation(Response $response, SysInfos $sysinfos): Response
    {
        $raw_infos = $sysinfos->getRawData(
            $this->zdb,
            $this->preferences,
            $this->plugins
        );

        // display page
        $this->view->render(
            $response,
            'pages/sysinfos.html.twig',
            [
                'page_title'    => _T("System information"),
                'rawinfos'      => $raw_infos
            ]
        );
        return $response;
    }

    /**
     * Site map: every entry of the main menu on one page, another way
     * than the menu itself to reach each page
     */
    #[Route(
        name: 'siteMap',
        pattern: '/site-map',
        methods: ['GET']
    )]
    public function siteMap(Response $response): Response
    {
        $this->view->render(
            $response,
            'pages/site_map.html.twig',
            [
                'page_title'    => _T("Site map")
            ]
        );
        return $response;
    }

    /**
     * Dashboard page
     */
    #[Route(
        name: 'dashboard',
        pattern: '/dashboard',
        methods: ['GET']
    )]
    public function dashboard(
        Request $request,
        Response $response,
        Telemetry $telemetry,
        NewsFeed $news,
        Csp $csp
    ): Response {
        $params = [
            'page_title'        => _T("Dashboard"),
            'contentcls'        => 'desktop',
            //news are loaded asynchronously, they reach the network
            'has_news'          => $news->hasEntries(),
            'show_dashboard'    => $request->getCookieParams()['show_galette_dashboard'] ?? '1',
            'documentation'     => 'usermanual'
        ];

        $hide_telemetry = true;
        if ($this->accessControl->can('config:preferences')) {
            $params['reguuid'] = $telemetry->getRegistrationUuid();
            $params['telemetry_sent'] = $telemetry->isSent();
            $params['registered'] = $telemetry->isRegistered();

            $hide_telemetry = $telemetry->isSent() && $telemetry->isRegistered()
                || isset($_COOKIE['hide_galette_telemetry']) && $_COOKIE['hide_galette_telemetry'];
        }
        $params['hide_telemetry'] = $hide_telemetry;
        //mails are not sent from public pages until the instance URL is set
        $params['mails_need_url'] = ($this->login->isAdmin() || $this->login->isStaff())
            && $this->preferences->pref_mail_method !== GaletteMail::METHOD_DISABLED
            && !$this->preferences->hasConfiguredURL();

        //only the super administrator can turn it back on, from the advanced configuration
        if ($this->login->isSuperAdmin() && !$csp->isEnforced()) {
            $params['warning_detected'] = [
                _T("Script protection is turned off: a script injected in a page would run. Turn it back on from the advanced configuration as soon as the cause is fixed.")
            ];
        } elseif ($this->login->isAdmin() && !$csp->isEnforced()) {
            $params['warning_detected'] = [
                _T("Script protection is turned off: a script injected in a page would run. Only the super administrator can turn it back on.")
            ];
        }

        // display page
        $this->view->render(
            $response,
            'pages/desktop.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Preferences page
     */
    #[Route(
        name: 'preferences',
        pattern: '/preferences',
        methods: ['GET']
    )]
    public function preferences(
        Request $request,
        Response $response,
        PaymentTypes $ptypes,
        Members $m,
        Telemetry $telemetry,
        Currency $currency
    ): Response {
        // flagging required fields
        $required = $this->preferences->getRequiredFields();

        $prefs_fields = $this->preferences->getFieldsNames();
        // collect data
        $pref = [];
        foreach ($prefs_fields as $fieldname) {
            //a secret has no business reaching a template, even one that does
            //not print it: this collects *every* preference. Which ones are
            //secret is the schema's answer, and the only one -- it is what the
            //advanced settings page states about them
            if (PreferencesSchema::isSensitive($fieldname)) {
                continue;
            }
            $pref[$fieldname] = $this->preferences->$fieldname;
        }

        //on error, user values are stored into session
        $kept = $this->pullFormValues('preferences');
        if ($kept !== null) {
            $pref = array_merge($pref, $kept);
        }
        //files sent with them are not, they have to be selected again
        $kept_files = $this->pullFormFiles('preferences');

        //the registration link carries this UUID, and the registration check
        //sends it later: it must exist before the form is opened, an empty one
        //would register a reference that can never be found back
        $pref['pref_registration_uuid'] = $telemetry->getRegistrationUuid();

        //the mandatory second factor policies are held back by a flag. An
        //instance that stored one keeps it, but the form must offer -- and
        //re-post -- what actually applies: rendering a stored 3 with only two
        //options selects none, the browser keeps the first, and the next save
        //would silently write "optional" over a policy in force.
        $pref['pref_2fa_mode'] = TwoFactorAuth::clampMode((int)$pref['pref_2fa_mode'], $this->preferences);

        //one that is no longer available is not proposed: show the one in use;
        //a previewed one is selected, saving the form then keeps it
        $selected_theme = Themes::getPreviewLabel() !== null
            ? Themes::current()
            : Themes::resolve((string)$pref['pref_theme']);

        //List payment types for default to be selected
        $ptlist = $ptypes->getList(schedulable: false);

        //Active tab on page
        $tab = $request->getQueryParams()['tab'] ?? 'general';

        // display page
        $this->view->render(
            $response,
            'pages/preferences.html.twig',
            [
                'page_title'            => _T("Settings"),
                //asked here rather than in the template: is_feature_enabled()
                //goes straight to the flag manager, which knows nothing of the
                //override the test suite needs
                'tfa_required_available' => TwoFactorAuth::isRequiredAvailable($this->preferences),
                'applications_available' => ServerFactory::isAvailable(),
                'openid_kept_by'        => OpenIdProvider::findKeepingPlugin($this->plugins),
                'staff_members'         => $m->getStaffMembersList(as_members: true),
                'time'                  => time(),
                'pref'                  => $pref,
                'smtp_password_provided' => ProvidedSecret::isProvided(ProvidedSecret::SMTP_PASSWORD),
                'visibility_choices'    => PublicPageVisibility::choices(),
                'default_visibility_choices' => PublicPageVisibility::choices(inherit: false),
                'plugin_public_pages'   => $this->plugins->getPublicPages(),
                'pref_numrows_options'  => Pagination::getShowOptions((int)$pref['pref_numrows']),
                'print_logo'            => $this->print_logo,
                'required'              => $required,
                'themes'                => Themes::getList(),
                'selected_theme'        => $selected_theme,
                'statuts'               => $this->status->getList(),
                'accounts_options'      => [
                    Members::ALL_ACCOUNTS       => _T("All accounts"),
                    Members::ACTIVE_ACCOUNT     => _T("Active accounts"),
                    Members::INACTIVE_ACCOUNT   => _T("Inactive accounts")
                ],
                'paymenttypes'          => $ptlist,
                'currencies'            => $currency->getList(),
                'currency_guarded'      => $this->currencyChange->isGuarded(),
                'osocials'              => new Social($this->zdb),
                'tab'                   => $tab,
                'kept_files'            => $kept_files,
                'warning_detected'      => $this->keptFilesWarnings($kept_files),
                'documentation'         => 'usermanual/preferences.html'
            ]
        );
        return $response;
    }

    /**
     * Store preferences
     */
    #[Route(
        name: 'store-preferences',
        pattern: '/preferences',
        methods: ['POST']
    )]
    public function storePreferences(Request $request, Response $response): Response
    {
        $post = ServiceSwitches::dropUntouched($this->getPostedData($request));
        $error_detected = [];
        $success_detected = [];

        if (isset($post[Themes::PREVIEW_FIELD])) {
            return $this->previewFromPreferences($request, $response);
        }

        // Validation
        if (isset($post['valid']) && $post['valid'] == '1') {
            [$error_detected, $success_detected] = $this->savePreferences($request, $post);
        }
        $tab = isset($post['tab']) && $post['tab'] != 'general' ? '?tab=' . $post['tab'] : '';

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('preferences') . $tab,
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Preview a theme from the settings form: what is not saved yet is displayed again
     */
    private function previewFromPreferences(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $this->previewTheme($post[Themes::PREVIEW_FIELD]);

        $kept = array_filter(
            $post,
            fn($key) => $key !== Themes::PREVIEW_FIELD && !PreferencesSchema::isSensitive((string)$key),
            ARRAY_FILTER_USE_KEY
        );
        //an unchecked box sends nothing, the stored value would be displayed
        foreach ($this->preferences->getFieldsNames() as $name) {
            if (PreferencesSchema::getType($name) === PreferencesSchema::TYPE_BOOL && !PreferencesSchema::isConditional($name)) {
                $kept += [$name => false];
            }
        }
        $kept['pref_theme'] = $post[Themes::PREVIEW_FIELD];
        $this->keepFormValues('preferences', $kept, $request->getUploadedFiles());

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('preferences') . '?tab=appearance'
        );
    }

    /**
     * Keep the previewed theme, or go back to the one of the instance
     */
    #[Route(
        name: 'themePreview',
        pattern: '/theme-preview',
        methods: ['POST']
    )]
    public function themePreview(Request $request, Response $response): Response
    {
        $theme = $this->session->{Themes::SESSION_PREVIEW} ?? null;
        $this->previewTheme(theme: null);

        $successes = [];
        $errors = [];
        if (($this->getPostedData($request)['action'] ?? null) === 'keep' && $theme !== null) {
            if ($this->preferences->setValues(['pref_theme' => $theme], $this->login)) {
                $successes[] = _T("The theme has been changed.");
            } else {
                $errors = $this->preferences->getErrors() ?: [_T("An SQL error has occurred while saving preferences. Please try again, and contact the administrator if the problem persists.")];
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->getRefererUrl($request),
            successes: $successes,
            errors: $errors
        );
    }

    /**
     * Check and store posted preferences, and their files
     *
     * @param Request              $request PSR Request
     * @param array<string, mixed> $post    Posted data
     *
     * @return array{0: array<int|string, string>, 1: array<int, string>} Errors and successes
     */
    private function savePreferences(Request $request, array $post): array
    {
        $error_detected = [];
        $success_detected = [];
        //files are only handled once the values are valid
        $unhandled_files = [];

        $currency = (string)$this->preferences->pref_currency;
        $switches = $this->switches->getStates();
        $currency_errors = $this->currencyChange->check(
            $post['pref_currency'] ?? '',
            isset($post[CurrencyChange::CONFIRM_FIELD])
        );

        if ($this->preferences->check($post, $this->login) && $currency_errors === []) {
            $stored = $this->preferences->store();
            //the currency may be stored even if saving related data failed
            $this->currencyChange->log($currency);
            $this->switches->applyChanges($switches);
            if (!$stored) {
                $error_detected[] = _T("An SQL error has occurred while saving preferences. Please try again, and contact the administrator if the problem persists.");
            } else {
                $success_detected[] = _T("Preferences has been saved.");
                if (isset($post['pref_theme'])) {
                    $this->previewTheme(theme: null);
                }
            }

            if (!Galette::isDemo()) {
                $error_detected = $this->handlePreferencesFiles($request->getUploadedFiles(), $post, $error_detected);
            }
        } else {
            $error_detected = array_merge($this->preferences->getErrors(), $currency_errors);
            if (!Galette::isDemo()) {
                $unhandled_files = $request->getUploadedFiles();
            }
        }

        if (count($error_detected) > 0) {
            //secrets are never displayed again, they have no business in session
            $kept = array_filter(
                $post,
                fn($key) => !PreferencesSchema::isSensitive((string)$key),
                ARRAY_FILTER_USE_KEY
            );
            $this->keepFormValues('preferences', $kept, $unhandled_files);
        }

        return [$error_detected, $success_detected];
    }

    /**
     * Handle preferences logos and files
     *
     * @param array<string, mixed>      $files          Uploaded files
     * @param array<string, mixed>      $post           Posted data
     * @param array<int|string, string> $error_detected Errors so far
     *
     * @return array<int|string, string> Errors
     */
    private function handlePreferencesFiles(array $files, array $post, array $error_detected): array
    {
        //handle logo
        $error_detected = array_merge($error_detected, $this->handleLogoFiles($files, $post));

        //handle card logo
        if (isset($files['card_logo'])) {
            $file_res = $this->preferences->handleLogo($this->print_logo, $files['card_logo']);
            if (is_array($file_res)) {
                $error_detected = array_merge($error_detected, $file_res);
            }
        }
        if (isset($post['del_card_logo']) && !$this->print_logo->delete()) {
            $error_detected[] = _T("Delete failed");
        }

        if (!count($error_detected)) {
            $this->logo = new Logo();
            $this->print_logo = new PrintLogo($this->logo);
        }

        $res = $this->preferences->handleFiles($files);
        if ($res !== true) {
            $error_detected = array_merge($error_detected, $res);
        }
        return $error_detected;
    }

    /**
     * Superadmin credentials form
     */
    #[Route(
        name: 'adminCredentials',
        pattern: '/admin-credentials',
        methods: ['GET'],
        description: 'Manage super admin login and password'
    )]
    public function adminCredentials(Response $response): Response
    {
        //on error, the login that was typed is kept in session
        $login = $this->session->entered_login ?? $this->preferences->pref_admin_login;
        unset($this->session->entered_login);

        // display page
        $this->view->render(
            $response,
            'pages/admin_credentials.html.twig',
            [
                'page_title' => _T("My information"),
                'pref_admin_login' => $login
            ]
        );
        return $response;
    }

    /**
     * Store superadmin credentials
     */
    #[Route(
        name: 'storeAdminCredentials',
        pattern: '/admin-credentials',
        methods: ['POST']
    )]
    public function storeAdminCredentials(Request $request, Response $response, AuthThrottle $throttle): Response
    {
        $post = $this->getPostedData($request);
        $error_detected = [];
        $success_detected = [];

        $admin_login = trim((string)($post['pref_admin_login'] ?? ''));
        //passwords are taken as typed, as they are on login
        $password = (string)($post['pref_admin_pass'] ?? '');
        $confirmation = (string)($post['pref_admin_pass_check'] ?? '');

        $password_error = $this->checkSuperAdminPassword(
            (string)($post['current_password'] ?? ''),
            $throttle,
            'Wrong current password given to change the superadmin credentials.'
        );
        if ($password_error !== null) {
            $error_detected[] = $password_error;
        } elseif ($password !== $confirmation) {
            $error_detected[] = _T("Passwords mismatch");
        } elseif (!$this->preferences->storeAdminCredentials($admin_login, $password, $this->login)) {
            $error_detected = $this->preferences->getErrors();
        } else {
            $success_detected[] = _T("Your credentials have been saved.");

            //the session still holds the login it was opened with
            $this->login->logAdmin($this->preferences->pref_admin_login, $this->preferences, challenge: false);
            \RKA\Session::regenerate();
            $this->session->login = $this->login;
        }

        if ($error_detected !== []) {
            $this->session->entered_login = $admin_login;
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('adminCredentials'),
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Build the preferences a mail test runs on
     *
     * Testing what is stored is of little help to someone who is precisely
     * changing it: the settings displayed in the form win, so that a server can
     * be tried out before it is saved. Nothing is written back, the live
     * instance is left alone, and only the preferences the transport is built
     * from are taken into account.
     *
     * @param Request $request PSR Request
     */
    private function mailerPreferences(Request $request): Preferences
    {
        $prefs = clone $this->preferences;
        $posted = $this->getPostedData($request);

        foreach (PreferencesSchema::getMailer() as $name) {
            if (PreferencesSchema::getType($name) === PreferencesSchema::TYPE_BOOL) {
                //an unchecked checkbox is not posted at all
                $prefs->$name = isset($posted[$name]);
            } elseif (array_key_exists($name, $posted)) {
                $prefs->$name = $posted[$name];
            }
        }

        return $prefs;
    }

    /**
     * Test mail parameters
     */
    #[Route(
        name: 'testEmail',
        pattern: '/test/email',
        methods: ['POST']
    )]
    public function testEmail(Request $request, Response $response): Response
    {
        $sent = false;
        $prefs = $this->mailerPreferences($request);
        $errors = $prefs->getErrors();

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->flash->addMessage('error_detected', $error);
            }
        } elseif ($prefs->pref_mail_method <= GaletteMail::METHOD_DISABLED) {
            $this->flash->addMessage(
                'error_detected',
                _T("You asked Galette to send a test email, but email has been disabled in the preferences.")
            );
        } else {
            $post = $this->getPostedData($request);
            $dest = ($post['adress'] ?? $prefs->pref_email_newadh);
            if (GaletteMail::isValidEmail($dest)) {
                $mail = $this->factory->make(GaletteMail::class, ['preferences' => $prefs]);
                $mail->setSubject(_T('Test message'));
                $mail->setRecipients(
                    [
                        $dest => _T("Galette admin")
                    ]
                );
                $mail->setMessage(_T('Test message.'));
                $sent = $mail->send();

                if ($sent === GaletteMail::MAIL_SENT) {
                    $this->flash->addMessage(
                        'success_detected',
                        sprintf(
                            _T('An email has been sent to %1$s'),
                            $dest
                        )
                    );
                } else {
                    $this->flash->addMessage(
                        'error_detected',
                        $this->detailedMailError(
                            sprintf(
                                _T('No email sent to %1$s'),
                                $dest
                            ),
                            $mail
                        )
                    );
                }
            } else {
                $this->flash->addMessage(
                    'error_detected',
                    _T("Invalid email adress!")
                );
            }
        }

        if (!$this->isAjax($request)) {
            return $response
                ->withStatus(302)
                ->withHeader('Location', $this->routeparser->urlFor('preferences'));
        } else {
            return $this->withJson(
                $response,
                [
                    'sent'  => $sent
                ]
            );
        }
    }

    /**
     * Test mail parameters, without sending any message
     */
    #[Route(
        name: 'testEmailConnection',
        pattern: '/test/email-connection',
        methods: ['POST']
    )]
    public function testEmailConnection(Request $request, Response $response): Response
    {
        $connected = false;
        $prefs = $this->mailerPreferences($request);
        $errors = $prefs->getErrors();

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->flash->addMessage('error_detected', $error);
            }
        } else {
            $mail = $this->factory->make(GaletteMail::class, ['preferences' => $prefs]);
            $connected = $mail->testConnection();

            if ($connected) {
                $this->flash->addMessage(
                    'success_detected',
                    _T("Those emailing settings work.")
                );
            } else {
                $this->flash->addMessage(
                    'error_detected',
                    $this->detailedMailError(
                        _T("Those emailing settings do not work."),
                        $mail
                    )
                );
            }
        }

        if (!$this->isAjax($request)) {
            return $response
                ->withStatus(302)
                ->withHeader('Location', $this->routeparser->urlFor('preferences'));
        } else {
            return $this->withJson(
                $response,
                [
                    'connected' => $connected
                ]
            );
        }
    }

    /**
     * Append what the mailer has to say to a failure message
     *
     * A bare "no email sent" leaves nothing to act on, while PHPMailer usually
     * knows exactly what went wrong.
     *
     * @param string      $message Message to complete
     * @param GaletteMail $mail    Mailer the failure comes from
     */
    private function detailedMailError(string $message, GaletteMail $mail): string
    {
        $errors = array_filter($mail->getErrors());
        if ($errors === []) {
            return $message;
        }

        //a flash message is rendered as a single line of HTML; keep it one
        return $message . ' ' . implode(' ', $errors);
    }

    /**
     * Charts page
     */
    #[Route(
        name: 'charts',
        pattern: '/charts',
        methods: ['GET']
    )]
    public function charts(Response $response, Currency $currency): Response
    {
        $charts = new Charts(
            $this->zdb,
            $this->preferences,
            [
                Charts::MEMBERS_STATUS_PIE,
                Charts::MEMBERS_STATEDUE_PIE,
                Charts::CONTRIBS_TYPES_PIE,
                Charts::COMPANIES_OR_NOT,
                Charts::CONTRIBS_ALLTIME,
                Charts::MEMBERS_PER_PERIOD
            ]
        );

        // display page
        $this->view->render(
            $response,
            'pages/charts.html.twig',
            [
                'page_title'        => _T("Charts"),
                'charts'            => $charts->getCharts(),
                'currency'          => $currency,
                'require_charts'    => true
            ]
        );
        return $response;
    }

    /**
     * Core fields configuration page
     */
    #[Route(
        name: 'configureCoreFields',
        pattern: '/fields/core/configure',
        methods: ['GET']
    )]
    public function configureCoreFields(Response $response): Response
    {
        $fc = $this->fields_config;

        $params = [
            'page_title'            => _T("Core fields"),
            'time'                  => time(),
            'categories'            => FieldsCategories::getList($this->zdb),
            'categorized_fields'    => $fc->getCategorizedFields(),
            'non_required'          => $fc->getNonRequired(),
            'perm_names'            => FieldsConfig::getPermissionsList(),
            'documentation'         => 'usermanual/configuration.html#mandatory-fields-and-access-rights'
        ];

        // display page
        $this->view->render(
            $response,
            'pages/configuration_core_fields.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Process core fields configuration
     */
    #[Route(
        name: 'storeCoreFieldsConfig',
        pattern: '/fields/core/configure',
        methods: ['POST']
    )]
    public function storeCoreFieldsConfig(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $fc = $this->fields_config;

        $current_cat = 0;
        $res = [];
        foreach ($post['fields'] as $field) {
            if ($current_cat != $post[$field . '_category']) {
                //set new current category
                $current_cat = $post[$field . '_category'];
            }

            $required = $post[$field . '_required'] ?? false;

            $res[$current_cat][] = [
                'field_id'      =>  $field,
                'label'         =>  htmlspecialchars((string)$post[$field . '_label'], ENT_QUOTES),
                'category'      =>  $post[$field . '_category'],
                'visible'       =>  $post[$field . '_visible'],
                'required'      =>  $required,
                'width_in_forms'  =>  $post[$field . '_width_in_forms'] ?? 1
            ];
        }
        //okay, we've got the new array, we send it to the
        //Object that will store it in the database
        $success = $fc->setFields($res);
        FieldsCategories::setCategories($this->zdb, $post['categories']);
        if ($success === true) {
            $this->flash->addMessage(
                'success_detected',
                _T("Fields configuration has been successfully stored")
            );
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("An error occurred while saving fields configuration :(")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('configureCoreFields'));
    }

    /**
     * Core lists configuration page
     *
     * @param string $table Table name
     */
    #[Route(
        name: 'configureListFields',
        pattern: '/lists/{table}/configure',
        methods: ['GET']
    )]
    public function configureListFields(Response $response, string $table): Response
    {
        $lc = $this->lists_config;

        $params = [
            'page_title'    => _T("Core lists"),
            'table'         => $table,
            'time'          => time(),
            'listed_fields' => $lc->getListedFields(),
            'remaining_fields'  => $lc->getRemainingFields(),
            'permissions' => $lc::getPermissionsList(),
            'documentation'  => 'usermanual/configuration.html#list-fields'
        ];

        // display page
        $this->view->render(
            $response,
            'pages/configuration_core_lists.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Process list fields configuration
     */
    #[Route(
        name: 'storeListFields',
        pattern: '/lists/{table}/configure',
        methods: ['POST']
    )]
    public function storeListFields(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);

        $lc = $this->lists_config;
        $fields = [];
        foreach ($post['fields'] as $field) {
            $fields[] = $lc->getField($field);
        }
        $success = $lc->setListFields($fields);

        if ($success === true) {
            $this->flash->addMessage(
                'success_detected',
                _T("List configuration has been successfully stored")
            );
        } else {
            $this->flash->addMessage(
                'error_detected',
                _T("An error occurred while saving list configuration :(")
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('configureListFields', $this->getArgs($request)));
    }

    /**
     * Reminders page
     */
    #[Route(
        name: 'reminders',
        pattern: '/reminders',
        methods: ['GET']
    )]
    public function reminders(Response $response, Texts $texts, Members $members): Response
    {
        $previews = [
            'impending' => $texts->getTexts('impendingduedate', $this->i18n->getID()),
            'late'      => $texts->getTexts('lateduedate', $this->i18n->getID())
        ];

        $reminders = $members->getRemindersCount();

        // display page
        $this->view->render(
            $response,
            'pages/reminder.html.twig',
            [
                'page_title'                => _T("Reminders"),
                'previews'                  => $previews,
                'count_impending'           => $reminders['impending'],
                'count_impending_nomail'    => $reminders['nomail']['impending'],
                'count_late'                => $reminders['late'],
                'count_late_nomail'         => $reminders['nomail']['late'],
                'documentation'             => 'usermanual/contributions.html#reminders'
            ]
        );
        return $response;
    }

    /**
     * Send reminders
     */
    #[Route(
        name: 'doReminders',
        pattern: '/reminders',
        methods: ['POST']
    )]
    public function doReminders(Request $request, Response $response): Response
    {
        $error_detected = [];
        $warning_detected = [];
        $success_detected = [];

        $post = $this->getPostedData($request);
        $selected = null;
        if (isset($post['reminders'])) {
            $selected = $post['reminders'];
        }
        $reminders = $this->factory->make(Reminders::class, ['selected' => $selected]);

        $labels = false;
        if (isset($post['reminder_wo_mail'])) {
            $labels = true;
        }

        $list_reminders = $reminders->getList($labels);
        if (count($list_reminders) == 0) {
            $warning_detected[] = _T("No reminder to send for now.");
        } elseif ($labels === true) {
            //generate labels for members without email address
            return $this->redirectToLabels($response, $list_reminders);
        } elseif (Galette::isDemo()) {
            //nothing is sent from a demo, do not even queue
            $error_detected[] = _T("Application runs under demo mode. This functionnality is not enabled, sorry.");
        } elseif ($this->preferences->pref_mail_method <= GaletteMail::METHOD_DISABLED) {
            $error_detected[] = _T("Emailing has been disabled in the preferences.");
        } else {
            $queue = $this->factory->make(MailingQueue::class);
            if ($queue->mustQueue()) {
                //sending has to be spread over time: queue the reminders and
                //follow progress on the dedicated page
                $queue->enqueueReminders($list_reminders);

                return $response
                    ->withStatus(301)
                    ->withHeader(
                        'Location',
                        $this->routeparser->urlFor('remindersQueue')
                    );
            }

            //no quota set: send right away, as a mass mailing would
            [$success_detected, $error_detected] = $this->sendReminders($list_reminders);
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('reminders'),
            successes: $success_detected,
            warnings: $warning_detected,
            errors: $error_detected
        );
    }

    /**
     * Redirect to labels generation for reminded members without email address
     *
     * @param Response        $response       PSR Response
     * @param array<Reminder> $list_reminders Reminders
     */
    private function redirectToLabels(Response $response, array $list_reminders): Response
    {
        $labels_members = [];
        foreach ($list_reminders as $reminder) {
            $labels_members[] = $reminder->member_id;
        }

        //at least one reminder has been found, labels members list cannot be empty
        $session_var = $this->getFilterName('reminders_labels');
        $labels_filters = new MembersList($this->preferences);
        $labels_filters->selected = $labels_members;
        $this->session->$session_var = $labels_filters;
        return $response
            ->withStatus(307)
            ->withHeader(
                'Location',
                $this->routeparser->urlFor('pdf-members-labels') . '?session_var=' . $session_var
            );
    }

    /**
     * Send reminders right away
     *
     * @param array<Reminder> $list_reminders Reminders
     *
     * @return array{array<string>, array<string>} Success and error messages
     */
    private function sendReminders(array $list_reminders): array
    {
        $success_detected = [];
        $error_detected = [];
        $texts = $this->factory->make(Texts::class, ['preferences' => $this->preferences]);
        foreach ($list_reminders as $reminder) {
            $sent = $reminder->send($texts, $this->history);

            if ($sent === true) {
                $success_detected[] = $reminder->getMessage();
            } else {
                $error_detected[] = $reminder->getMessage();
            }
        }

        if (count($error_detected) > 0) {
            array_unshift(
                $error_detected,
                _T("Reminder has not been sent:")
            );
        }

        if (count($success_detected) > 0) {
            array_unshift(
                $success_detected,
                _T("Sent reminders:")
            );
        }

        return [$success_detected, $error_detected];
    }

    /**
     * Main route
     *
     * @param string $membership Either 'late' or 'nearly'
     * @param string $mail       Either 'withmail' or 'withoutmail'
     */
    #[Route(
        name: 'reminders-filter',
        pattern: '/members/reminder-filter/{membership:nearly|late}/{mail:withmail|withoutmail}',
        methods: ['GET']
    )]
    public function filterReminders(Response $response, string $membership, string $mail): Response
    {
        //always reset filters
        $filters = new MembersList($this->preferences);
        $filters->filter_account = Members::ACTIVE_ACCOUNT;

        $membership = ($membership === 'nearly'
            ? Members::MEMBERSHIP_NEARLY : Members::MEMBERSHIP_LATE);
        $filters->membership_filter = $membership;

        $mail = ($mail === 'withmail'
            ? Members::FILTER_W_EMAIL : Members::FILTER_WO_EMAIL);
        $filters->email_filter = $mail;

        $this->session->{$this->getFilterName(Crud\MembersController::getDefaultFilterName())} = $filters;

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('members')
        );
    }

    /**
     * Direct document page
     */
    #[Route(
        name: 'directlink',
        pattern: '/document/download/{hash}',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function documentLink(Response $response, string $hash): Response
    {
        // display page
        $this->view->render(
            $response,
            'pages/directlink.html.twig',
            [
                'hash'          => $hash,
                'page_title'    => _T('Download document')
            ]
        );
        return $response;
    }

    /**
     * Empty route (for default requests on favicon.ico, robots.txt, ...)
     */
    #[Route(
        name: 'defaultEmpty',
        pattern: '/{url:favicon.ico|robots.txt}',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function empty(Response $response): Response
    {
        return $response;
    }
}
