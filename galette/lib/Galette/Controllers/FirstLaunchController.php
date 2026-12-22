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
use Galette\Controllers\Attributes\Route;
use Galette\Core\CurrencyChange;
use Galette\Core\FirstLaunch;
use Galette\Core\Galette;
use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\Core\ProvidedSecret;
use Galette\Core\Themes;
use Galette\Entity\ContributionsTypes;
use Galette\Entity\Status;
use Galette\Enums\PublicPageVisibility;
use Galette\Repository\PaymentTypes;
use Galette\Util\Currency;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

use function Safe\preg_match;

/**
 * First launch assistant
 *
 * Walks an administrator through the settings a new instance needs, one
 * step at a time. Each step can be saved or skipped; the assistant can be
 * left for later, dismissed, and started again from the menu.
 *
 * Pages open the assistant in a modal, loading its steps and sending them
 * over AJAX: replies are then fragments and JSON. Without javascript, it is
 * a page of its own.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FirstLaunchController extends AbstractController
{
    /**
     * Preferences each step stores
     *
     * Only those are taken from the payload: a step stores its part of the
     * preferences and leaves the others alone. Booleans are checkboxes, which
     * are not posted at all when unchecked.
     *
     * @var array<string, array{fields: list<string>, booleans: list<string>}>
     */
    private const array STEPS = [
        FirstLaunch::STEP_IDENTITY => [
            'fields' => [
                'pref_nom',
                'pref_slogan',
                'pref_galette_url',
                'pref_adresse',
                'pref_adresse2',
                'pref_cp',
                'pref_ville',
                'pref_region',
                'pref_pays',
                'pref_org_phone_number',
                'pref_org_email',
                'pref_website',
            ],
            'booleans' => [],
        ],
        FirstLaunch::STEP_MAIL => [
            'fields' => [
                'pref_email_nom',
                'pref_email',
                'pref_email_reply_to',
                'pref_email_newadh',
                'pref_mail_method',
                'pref_mail_smtp_host',
                'pref_mail_smtp_port',
                'pref_mail_smtp_user',
                'pref_mail_smtp_password',
            ],
            'booleans' => [
                'pref_mail_smtp_auth',
                'pref_mail_smtp_secure',
                'pref_mail_allow_unsecure',
            ],
        ],
        FirstLaunch::STEP_MEMBERSHIP => [
            'fields' => [
                'pref_membership_ext',
                'pref_membership_continuity',
                'pref_beg_membership',
                'pref_membership_offermonths',
                'pref_statut',
                'pref_default_paymenttype',
                'pref_currency',
            ],
            'booleans' => [],
        ],
        //membership fees are contribution types, not preferences
        FirstLaunch::STEP_FEES => [
            'fields' => [],
            'booleans' => [],
        ],
        FirstLaunch::STEP_PUBLICPAGES => [
            //visibilities of public pages are added from the schema, plugins
            //declaring some of their own
            'fields' => [],
            'booleans' => [
                'pref_bool_publicpages',
                'pref_bool_selfsubscribe',
                'pref_bool_empty_form_link',
                'pref_bool_groupsmanagers_are_staff',
                'pref_noindex',
            ],
        ],
        FirstLaunch::STEP_APPEARANCE => [
            'fields' => [
                'pref_theme',
            ],
            'booleans' => [],
        ],
    ];

    #[Inject]
    protected Status $status;

    #[Inject]
    protected FirstLaunch $firstLaunch;

    #[Inject]
    protected CurrencyChange $currencyChange;

    #[Inject]
    protected Currency $currency;

    /**
     * Display a step of the assistant: the welcome screen before any is handled,
     * the summary once they all are
     *
     * @param ?string $step Step to display, the first one not done yet when null
     */
    #[Route(
        name: 'firstLaunch',
        pattern: '/first-launch[/{step:identity|mail|membership|fees|publicpages|appearance}]',
        methods: ['GET']
    )]
    public function show(Request $request, Response $response, PaymentTypes $ptypes, ?string $step = null): Response
    {
        if (Galette::isDemo()) {
            return $this->refuseDemo($request, $response);
        }

        if ($step === null && $this->firstLaunch->getStates() === []) {
            return $this->welcome($request, $response);
        }

        $step ??= $this->getNextStep(current: null);
        if ($step === null) {
            return $this->summary($request, $response);
        }

        //values sent with a refused step are displayed again
        $pref = $this->getDisplayedPreferences();
        $kept = $this->pullFormValues('first_launch');
        if ($kept !== null) {
            $pref = array_merge($pref, $kept);
        }
        $kept_files = $this->pullFormFiles('first_launch');

        $params = [
            'page_title'    => _T("Set up Galette"),
            'mode'          => $this->isAjax($request) ? 'ajax' : '',
            'step'          => $step,
            'steps'         => $this->getStepsLabels(),
            'steps_states'  => $this->firstLaunch->getStates(),
            'pref'          => $pref,
            'required'      => $this->preferences->getRequiredFields(),
            'kept_files'    => $kept_files,
            'warning_detected' => $this->keptFilesWarnings($kept_files),
            'pending'       => $this->preferences->isFirstLaunchPending(),
            'documentation' => 'usermanual/preferences.html'
        ];

        switch ($step) {
            case FirstLaunch::STEP_IDENTITY:
                $params['ask_url'] = $this->isUrlAsked();
                break;
            case FirstLaunch::STEP_MAIL:
                $params['smtp_password_provided'] = ProvidedSecret::isProvided(ProvidedSecret::SMTP_PASSWORD);
                break;
            case FirstLaunch::STEP_MEMBERSHIP:
                $params['statuts'] = $this->status->getList();
                $params['paymenttypes'] = $ptypes->getList(schedulable: false);
                $params['currencies'] = $this->currency->getList();
                $params['currency_guarded'] = $this->currencyChange->isGuarded();
                break;
            case FirstLaunch::STEP_FEES:
                //extensions are named after the membership step, saved just before
                $params['contributions_types'] = $this->restoreMembershipFees(
                    $this->getMembershipFees(new ContributionsTypes($this->zdb)),
                    $kept['ctypes'] ?? []
                );
                $params += ContributionsTypes::getExtensionChoices($this->preferences);
                break;
            case FirstLaunch::STEP_PUBLICPAGES:
                $params['visibility_choices'] = PublicPageVisibility::choices();
                $params['default_visibility_choices'] = PublicPageVisibility::choices(inherit: false);
                $params['plugin_public_pages'] = $this->plugins->getPublicPages();
                break;
            case FirstLaunch::STEP_APPEARANCE:
                //the previewed one, if any
                $params['themes'] = Themes::getList();
                $params['selected_theme'] = Themes::current();
                break;
        }

        $this->view->render(
            $response,
            'pages/first_launch.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Handle a step of the assistant
     *
     * @param string $step Step being handled
     */
    #[Route(
        name: 'doFirstLaunch',
        pattern: '/first-launch/{step:identity|mail|membership|fees|publicpages|appearance}',
        methods: ['POST']
    )]
    public function doStep(Request $request, Response $response, string $step): Response
    {
        if (Galette::isDemo()) {
            return $this->refuseDemo($request, $response);
        }

        $post = $this->getPostedData($request);

        switch ($this->getAction($post)) {
            case 'preview':
                $this->previewTheme($post[Themes::PREVIEW_FIELD]);
                return $this->displayTheme($request, $response, $step);
            case 'later':
                return $this->later($request, $response);
            case 'dismiss':
                return $this->finish($request, $response);
            case 'skip':
                $this->firstLaunch->setState($step, FirstLaunch::STATE_SKIPPED);
                return $this->goToNextStep($request, $response, $step);
            case 'save':
                break;
            default:
                return $this->goTo(
                    $request,
                    $response,
                    $this->routeparser->urlFor('firstLaunch', ['step' => $step])
                );
        }

        $values = $this->getStepValues($step, $post);
        $currency = (string)$this->preferences->pref_currency;
        $errors = $this->currencyChange->check(
            $values['pref_currency'] ?? $currency,
            isset($post[CurrencyChange::CONFIRM_FIELD])
        );
        $errors = array_merge($errors, $this->checkUrl($step, $values));
        if ($errors === []) {
            if ($step === FirstLaunch::STEP_FEES) {
                $errors = $this->storeMembershipFees($post);
            } elseif (!$this->preferences->setValues($values, $this->login)) {
                //a storage failure comes without any error
                $errors = $this->preferences->getErrors() ?: [_T("An SQL error has occurred while saving preferences. Please try again, and contact the administrator if the problem persists.")];
            } elseif ($step === FirstLaunch::STEP_IDENTITY) {
                $errors = $this->handleLogoFiles($request->getUploadedFiles(), $post);
            }
        }

        if ($errors !== [] && $this->isAjax($request)) {
            //the modal still holds what has been sent
            return $this->withJson($response, ['success' => false, 'errors' => $errors]);
        }

        if ($errors !== []) {
            //secrets are never displayed again, they have no business in session
            $kept = array_filter(
                $values,
                fn($key) => !PreferencesSchema::isSensitive((string)$key),
                ARRAY_FILTER_USE_KEY
            );
            if ($step === FirstLaunch::STEP_FEES) {
                $kept['ctypes'] = $post['ctypes'] ?? [];
            }
            $this->keepFormValues('first_launch', $kept, $request->getUploadedFiles());
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('firstLaunch', ['step' => $step]),
                errors: $errors
            );
        }

        $this->currencyChange->log($currency);
        $this->firstLaunch->setState($step, FirstLaunch::STATE_SAVED);
        return $this->goToNextStep($request, $response, $step);
    }

    /**
     * Display another theme: a whole page is needed, the modal opens again on it
     *
     * @param string $step Step to come back to, or FirstLaunch::SUMMARY
     */
    private function displayTheme(Request $request, Response $response, string $step): Response
    {
        if ($this->isAjax($request)) {
            $this->firstLaunch->reopenAt($step);
            return $this->withJson($response, ['success' => true, 'reload' => true]);
        }

        return $this->redirect(
            response: $response,
            redirect_url: $step === FirstLaunch::SUMMARY
                ? $this->routeparser->urlFor('firstLaunchSummary')
                : $this->routeparser->urlFor('firstLaunch', ['step' => $step])
        );
    }

    /**
     * Is the instance URL asked? The GALETTE_URI constant wins over what would be stored
     */
    private function isUrlAsked(): bool
    {
        return !defined((string)PreferencesSchema::getConstant('pref_galette_url'));
    }

    /**
     * Check the instance URL, which the identity step requires
     *
     * Any host is accepted, a local network name or an IP address included.
     *
     * @param string               $step   Step
     * @param array<string, mixed> $values Values of the step
     *
     * @return list<string> Errors
     */
    private function checkUrl(string $step, array $values): array
    {
        if ($step !== FirstLaunch::STEP_IDENTITY || !$this->isUrlAsked()) {
            return [];
        }

        $url = $values['pref_galette_url'] ?? '';
        if ($url === '') {
            return [sprintf(
                //TRANS: parameter is a field name
                _T('- Mandatory field %1$s empty.'),
                _T("Galette base URL")
            )];
        }

        //a host name or an IPv4 address, or an IPv6 one in brackets, then a port and a path
        $host = '(?:\[[0-9a-f:.]+\]|[^\s/?\#@:"<>\\\\\[\]]+)';
        if (
            !is_string($url)
            || preg_match('#^https?://' . $host . '(?::(\d+))?(?:/[^\s?\#"<>\\\\]*)?$#iD', $url, $matches) !== 1
            || (int)($matches[1] ?? 0) > 65535
        ) {
            return [_T("- Invalid Galette base URL, it must start with http:// or https://.")];
        }

        return [];
    }

    /**
     * Membership fees: donations are not the business of the assistant
     *
     * @param ContributionsTypes $ctypes Contribution types
     *
     * @return array<int, array<string,mixed>>
     */
    private function getMembershipFees(ContributionsTypes $ctypes): array
    {
        return array_filter(
            $ctypes->getCompleteList(),
            fn(array $ctype) => (int)$ctype['extra'] !== ContributionsTypes::DONATION_TYPE
        );
    }

    /**
     * Put what has been sent with a refused fees step back in the membership fees
     *
     * @param array<int, array<string,mixed>> $fees Membership fees, as listed
     * @param mixed                           $kept Names, amounts and extensions sent, by membership fee
     *
     * @return array<int, array<string,mixed>>
     */
    private function restoreMembershipFees(array $fees, mixed $kept): array
    {
        if (!is_array($kept)) {
            return $fees;
        }

        foreach (array_keys($fees) as $id) {
            foreach (['label' => 'name', 'amount' => 'amount', 'extension' => 'extra'] as $field => $key) {
                $value = $kept[$id][$field] ?? null;
                if (is_string($value) && ($field !== 'extension' || is_numeric($value))) {
                    $fees[$id][$key] = $value;
                }
            }
        }

        return $fees;
    }

    /**
     * Store names, amounts and extensions of membership fees changed in the fees step
     *
     * They are all checked first: nothing is stored while one of them is wrong.
     *
     * @param array<string,mixed> $post Posted data
     *
     * @return list<string> Errors
     */
    private function storeMembershipFees(array $post): array
    {
        $posted = $post['ctypes'] ?? null;
        if (!is_array($posted) || !$this->accessControl->can('config:references')) {
            return [];
        }

        $ctypes = new ContributionsTypes($this->zdb);
        $choices = ContributionsTypes::getExtensionChoices($this->preferences);
        //with a beginning of membership date, the extension is not offered
        $extensions = $choices['fixed_period'] ? [] : array_keys($choices['extensions']);

        $changes = [];
        $errors = [];
        foreach ($this->getMembershipFees($ctypes) as $id => $ctype) {
            if (!isset($posted[$id]) || !is_array($posted[$id])) {
                continue;
            }

            $change = $this->getMembershipFeeChange($ctype, $posted[$id], $extensions);
            if (is_string($change)) {
                $errors[] = $change;
            } elseif ($change !== null) {
                $changes[(int)$id] = $change;
            }
        }

        if ($errors !== []) {
            $errors = array_values(array_unique($errors));
            Analog::log('Membership fees refused (' . implode(' ', $errors) . ')', Analog::INFO);
            return $errors;
        }

        foreach ($changes as $id => $change) {
            $ctypes->update(
                id: $id,
                label: $change['label'],
                description: $change['description'],
                amount: $change['amount'],
                extension: $change['extension']
            );
        }

        return [];
    }

    /**
     * Change of a membership fee from what has been posted for it
     *
     * A name left as displayed keeps its stored label, and then its
     * translations. An extension that is not offered keeps the stored one.
     *
     * @param array<string,mixed> $ctype      Membership fee, as listed
     * @param array<mixed>        $posted     Posted name, amount and extension
     * @param list<int>           $extensions Extensions offered
     *
     * @return array{label: string, description: string, amount: ?float, extension: int}|string|null
     *         The change, an error message, or null when nothing changed
     */
    private function getMembershipFeeChange(array $ctype, array $posted, array $extensions): array|string|null
    {
        $label = trim((string)($posted['label'] ?? $ctype['name']));
        $amount = str_replace(',', '.', trim((string)($posted['amount'] ?? '')));
        if ($label === '') {
            return _T('Missing required contribution type name!');
        }
        if ($amount !== '' && (!is_numeric($amount) || (float)$amount < 0)) {
            return sprintf('%1$s: %2$s', $label, _T('Amount must be a positive number'));
        }

        $amount = $amount === '' ? null : (float)$amount;
        $current = $ctype['amount'] === null ? null : (float)$ctype['amount'];
        $error = $amount === null ? null : $this->currency->checkDecimals($amount, $current);
        if ($error !== null) {
            return sprintf('%1$s: %2$s', $label, $error);
        }
        $extension = (int)$ctype['extra'];
        if (isset($posted['extension']) && in_array((int)$posted['extension'], $extensions, strict: true)) {
            $extension = (int)$posted['extension'];
        }
        if ($label === $ctype['name'] && $amount === $current && $extension === (int)$ctype['extra']) {
            return null;
        }

        return [
            'label'       => $label === $ctype['name'] ? (string)$ctype['text_orig'] : $label,
            'description' => (string)$ctype['description'],
            'amount'      => $amount,
            'extension'   => $extension
        ];
    }

    /**
     * Leave the assistant for later: it does not open by itself again in this session
     */
    #[Route(
        name: 'firstLaunchLater',
        pattern: '/first-launch/later',
        methods: ['POST']
    )]
    public function later(Request $request, Response $response): Response
    {
        $this->firstLaunch->setLater();

        if ($this->isAjax($request)) {
            return $this->withJson($response, ['success' => true]);
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('dashboard')
        );
    }

    /**
     * Welcome screen, before any step has been handled
     */
    private function welcome(Request $request, Response $response): Response
    {
        $this->view->render(
            $response,
            'pages/first_launch.html.twig',
            [
                'page_title'    => _T("Set up Galette"),
                'mode'          => $this->isAjax($request) ? 'ajax' : '',
                'step'          => 'welcome',
                'first_step'    => FirstLaunch::STEPS[0],
                'pending'       => $this->preferences->isFirstLaunchPending(),
                'documentation' => 'usermanual/preferences.html'
            ]
        );
        return $response;
    }

    /**
     * Summary of the assistant
     */
    #[Route(
        name: 'firstLaunchSummary',
        pattern: '/first-launch/summary',
        methods: ['GET']
    )]
    public function summary(Request $request, Response $response): Response
    {
        if (Galette::isDemo()) {
            return $this->refuseDemo($request, $response);
        }

        $this->view->render(
            $response,
            'pages/first_launch.html.twig',
            [
                'page_title'    => _T("Set up Galette"),
                'mode'          => $this->isAjax($request) ? 'ajax' : '',
                'step'          => 'summary',
                'steps'         => $this->getStepsLabels(),
                'steps_states'  => $this->firstLaunch->getStates(),
                'pending'       => $this->preferences->isFirstLaunchPending(),
                'documentation' => 'usermanual/preferences.html'
            ]
        );
        return $response;
    }

    /**
     * Close the assistant from its summary or its welcome screen, or leave it for later
     */
    #[Route(
        name: 'doFirstLaunchSummary',
        pattern: '/first-launch/summary',
        methods: ['POST']
    )]
    public function doSummary(Request $request, Response $response): Response
    {
        if (Galette::isDemo()) {
            return $this->refuseDemo($request, $response);
        }

        $post = $this->getPostedData($request);
        if (($post['action'] ?? null) === 'later') {
            return $this->later($request, $response);
        }

        return $this->finish($request, $response);
    }

    /**
     * The assistant is not offered in demo mode, which locks part of what it sets
     */
    private function refuseDemo(Request $request, Response $response): Response
    {
        Analog::log('First launch assistant refused: demo mode', Analog::INFO);
        $errors = [_T("Application runs under demo mode. This functionnality is not enabled, sorry.")];
        if ($this->isAjax($request)) {
            return $this->withJson($response, ['success' => false, 'errors' => $errors]);
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('dashboard'),
            errors: $errors
        );
    }

    /**
     * Mark the assistant as done, it is no longer offered
     *
     * The modal displays the outcome on the page it stands over, without
     * reloading it. When a step has been saved while it was open, the page
     * may display outdated settings: the modal asks for the outcome to be
     * kept for its reload instead.
     */
    private function finish(Request $request, Response $response): Response
    {
        $errors = [];
        $successes = [];
        if ($this->preferences->updateFirstLaunch(Preferences::FIRST_LAUNCH_DONE)) {
            $this->firstLaunch->reset();
            $successes[] = _T("The setup assistant is closed. You can run it again from \"Set up Galette\" in the configuration menu.");
        } else {
            $errors[] = _T("An error occurred closing the setup assistant :(");
        }

        if ($this->isAjax($request)) {
            $post = $this->getPostedData($request);
            if (!empty($post['reload'])) {
                //messages are read once the page has been reloaded
                foreach ($successes as $success) {
                    $this->flash->addMessage('success_detected', $success);
                }
                foreach ($errors as $error) {
                    $this->flash->addMessage('error_detected', $error);
                }
                return $this->withJson($response, ['success' => $errors === [], 'reload' => true]);
            }
            return $this->withJson(
                $response,
                ['success' => $errors === [], 'successes' => $successes, 'errors' => $errors]
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('dashboard'),
            successes: $successes,
            errors: $errors
        );
    }

    /**
     * Get what is asked for: buttons previewing a theme name it, other ones an action
     *
     * @param array<string, mixed> $post Posted data
     */
    private function getAction(array $post): mixed
    {
        return isset($post[Themes::PREVIEW_FIELD]) ? 'preview' : $post['action'] ?? 'save';
    }

    /**
     * Get the values a step stores out of the payload
     *
     * @param string               $step Step
     * @param array<string, mixed> $post Posted data
     *
     * @return array<string, mixed>
     */
    private function getStepValues(string $step, array $post): array
    {
        $values = [];

        $fields = self::STEPS[$step]['fields'];
        if ($step === FirstLaunch::STEP_PUBLICPAGES) {
            foreach (array_keys($post) as $name) {
                if (PreferencesSchema::isPublicPage((string)$name)) {
                    $fields[] = (string)$name;
                }
            }
        }

        foreach ($fields as $field) {
            //a field the step does not display keeps what is stored
            if (array_key_exists($field, $post)) {
                $values[$field] = $post[$field];
            }
        }

        if (is_string($values['pref_galette_url'] ?? null)) {
            //paths appended to it start with a slash
            $values['pref_galette_url'] = rtrim(trim($values['pref_galette_url']), '/');
        }

        foreach (self::STEPS[$step]['booleans'] as $field) {
            $values[$field] = isset($post[$field]) && $post[$field] !== '' && $post[$field] !== '0';
        }

        return $values;
    }

    /**
     * Preferences displayed by the steps, secrets aside
     *
     * @return array<string, mixed>
     */
    private function getDisplayedPreferences(): array
    {
        $pref = [];
        foreach ($this->preferences->getFieldsNames() as $fieldname) {
            if (PreferencesSchema::isSensitive($fieldname)) {
                continue;
            }
            $pref[$fieldname] = $this->preferences->$fieldname;
        }
        //the preference itself only gives the first address
        $pref['pref_email_newadh'] = implode(',', $this->preferences->vpref_email_newadh);
        return $pref;
    }

    /**
     * Go to the step following given one, or to the summary
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param string   $step     Step just handled
     */
    private function goToNextStep(Request $request, Response $response, string $step): Response
    {
        $next = $this->getNextStep($step);
        if ($step === FirstLaunch::STEP_APPEARANCE) {
            //once chosen, the theme of the instance is displayed instead of the previewed one
            $this->previewTheme(theme: null);
            if (Themes::current() !== Themes::resolve((string)$this->preferences->pref_theme)) {
                return $this->displayTheme($request, $response, $next ?? FirstLaunch::SUMMARY);
            }
        }
        return $this->goTo(
            $request,
            $response,
            $next === null
                ? $this->routeparser->urlFor('firstLaunchSummary')
                : $this->routeparser->urlFor('firstLaunch', ['step' => $next])
        );
    }

    /**
     * Go to a page of the assistant: the modal loads it, the browser is redirected to it
     *
     * @param Request  $request  PSR Request
     * @param Response $response PSR Response
     * @param string   $url      Page of the assistant
     */
    private function goTo(Request $request, Response $response, string $url): Response
    {
        if ($this->isAjax($request)) {
            return $this->withJson(
                $response,
                [
                    'success' => true,
                    'next' => $url,
                    'handled' => $this->firstLaunch->getHandledCount()
                ]
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $url
        );
    }

    /**
     * Get the step to go to
     *
     * @param ?string $current Step just handled, null to get the first one not handled yet
     */
    private function getNextStep(?string $current): ?string
    {
        $steps = FirstLaunch::STEPS;

        if ($current !== null) {
            $index = array_search($current, $steps, strict: true);
            return $steps[(int)$index + 1] ?? null;
        }

        $states = $this->firstLaunch->getStates();
        foreach ($steps as $step) {
            if (!isset($states[$step])) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Steps labels, in order
     *
     * @return array<string, string>
     */
    private function getStepsLabels(): array
    {
        return [
            FirstLaunch::STEP_IDENTITY => _T("Association"),
            FirstLaunch::STEP_MAIL => _T("Emails"),
            FirstLaunch::STEP_MEMBERSHIP => _T("Memberships"),
            FirstLaunch::STEP_FEES => _T("Membership fees"),
            FirstLaunch::STEP_PUBLICPAGES => _T("Public pages"),
            FirstLaunch::STEP_APPEARANCE => _T("Appearance"),
        ];
    }
}
