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
use Galette\Core\AuthThrottle;
use Galette\Core\BehaviorConstants;
use Galette\Core\CacheManager;
use Galette\Core\CurrencyChange;
use Galette\Core\EmergencyActions;
use Galette\Core\FeatureFlagManager;
use Galette\Core\Galette;
use Galette\Core\Logs;
use Galette\Core\Opcache;
use Galette\Core\PreferencesSchema;
use Galette\Core\ProvidedSecret;
use Galette\Core\ServiceSwitches;
use Galette\Core\Themes;
use Galette\Util\Currency;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Throwable;

/**
 * Advanced configuration controller
 *
 * Lists every preference, including those the settings form does not show, and
 * lets the superadmin change them one at a time.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AdvancedConfigController extends AbstractController
{
    /** How long a password confirmation is honoured, in seconds */
    public const int CONFIRM_LIFETIME = 900;

    /** Session key holding the moment the password was last confirmed */
    private const string CONFIRM_KEY = 'advanced_config_confirmed_at';

    /** Tabs of the page, the first one being the default */
    private const array TABS = ['settings', 'features', 'constants', 'cache', 'emergency'];

    #[Inject]
    protected CurrencyChange $currencyChange;
    #[Inject]
    protected ServiceSwitches $switches;

    /**
     * Advanced configuration page
     */
    #[Route(
        name: 'advancedConfig',
        pattern: '/advanced-config',
        methods: ['GET']
    )]
    public function advancedConfig(
        Request $request,
        Response $response,
        CacheManager $cache,
        Opcache $opcache,
        Currency $currency,
        EmergencyActions $emergency
    ): Response {
        $tab = $this->getTab($request->getQueryParams()['tab'] ?? null);

        if (!$this->isConfirmed()) {
            return $this->askForPassword($response, $tab);
        }

        $params = [
            'page_title'    => _T('Advanced configuration'),
            'documentation' => 'usermanual/avancee.html#advanced-configuration',
            'entries'       => $this->getEntries(),
            'currencies'    => $currency->getList(),
            'themes'        => Themes::getList(),
            'currency_guarded' => $this->currencyChange->isGuarded(),
            'constants'     => BehaviorConstants::getStatus(),
            'previews'      => $this->getPreviews(),
            'cache_entries' => $cache->getEntries(),
            'opcache'       => $opcache->getStatus(),
            'api_accesses'  => $emergency->countApiAccesses(),
            'tab'           => $tab,
        ];

        $this->view->render(
            $response,
            'pages/advanced_config.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Check the password protecting the page
     */
    #[Route(
        name: 'confirmAdvancedConfig',
        pattern: '/advanced-config/confirm',
        methods: ['POST']
    )]
    public function confirmAdvancedConfig(Request $request, Response $response, AuthThrottle $throttle): Response
    {
        $post = $this->getPostedData($request);
        //back to the tab the page was left on
        $redirect_url = $this->getPageUrl($this->getTab($post['tab'] ?? null));

        $error = $this->checkSuperAdminPassword(
            (string)($post['password'] ?? ''),
            $throttle,
            'Wrong password given to reach the advanced configuration page.'
        );
        if ($error !== null) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                errors: [$error]
            );
        }

        $this->session->{self::CONFIRM_KEY} = time();

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    /**
     * Tab to display, the default one for anything unknown
     *
     * @param mixed $tab Requested tab
     */
    private function getTab(mixed $tab): string
    {
        return in_array($tab, self::TABS, strict: true) ? $tab : self::TABS[0];
    }

    /**
     * URL of the page, on a given tab
     *
     * @param string $tab Tab to display
     */
    private function getPageUrl(string $tab): string
    {
        $url = $this->routeparser->urlFor('advancedConfig');
        return $tab === self::TABS[0] ? $url : $url . '?tab=' . $tab;
    }

    /**
     * Has the password been confirmed recently enough?
     */
    private function isConfirmed(): bool
    {
        $confirmed_at = $this->session->{self::CONFIRM_KEY};

        return is_int($confirmed_at)
            && $confirmed_at + self::CONFIRM_LIFETIME > time();
    }

    /**
     * Render the password form standing in front of the page
     */
    private function askForPassword(Response $response, string $tab): Response
    {
        $this->view->render(
            $response,
            'pages/advanced_config_confirm.html.twig',
            [
                'page_title' => _T('Advanced configuration'),
                'tab'        => $tab,
            ]
        );
        return $response;
    }

    /**
     * Store one preference
     */
    #[Route(
        name: 'saveAdvancedConfig',
        pattern: '/advanced-config',
        methods: ['POST']
    )]
    public function saveAdvancedConfig(Request $request, Response $response): Response
    {
        if (!$this->isConfirmed()) {
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('advancedConfig'),
                errors: [_T("Please confirm your password again.")]
            );
        }

        $post = $this->getPostedData($request);
        $name = (string)($post['name'] ?? '');

        $value = $post['value'] ?? '';
        $currency = (string)$this->preferences->pref_currency;
        $switches = $this->switches->getStates();
        $errors = $name === 'pref_currency'
            ? $this->currencyChange->check($value, isset($post[CurrencyChange::CONFIRM_FIELD]))
            : [];
        $stored = $errors === [] && $this->preferences->setValue($name, $value, $this->login);
        if ($stored) {
            $this->currencyChange->log($currency);
            $this->switches->applyChanges($switches);
        } elseif ($errors === []) {
            $errors = $this->preferences->getErrors();
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('advancedConfig'),
            successes: $stored ? [sprintf(
                //TRANS: parameter is the preference name
                _T('Preference \'%1$s\' has been stored.'),
                $name
            )] : [],
            errors: $errors
        );
    }

    /**
     * Put one preference back to its default
     */
    #[Route(
        name: 'resetAdvancedConfig',
        pattern: '/advanced-config/reset',
        methods: ['POST']
    )]
    public function resetAdvancedConfig(Request $request, Response $response): Response
    {
        if (!$this->isConfirmed()) {
            return $this->redirect(
                response: $response,
                redirect_url: $this->routeparser->urlFor('advancedConfig'),
                errors: [_T("Please confirm your password again.")]
            );
        }

        $post = $this->getPostedData($request);
        $name = (string)($post['name'] ?? '');

        $currency = (string)$this->preferences->pref_currency;
        $switches = $this->switches->getStates();
        $errors = $name === 'pref_currency'
            ? $this->currencyChange->check('', isset($post[CurrencyChange::CONFIRM_FIELD]))
            : [];
        $reset = $errors === [] && $this->preferences->resetValue($name, $this->login);
        if ($reset) {
            $this->currencyChange->log($currency);
            $this->switches->applyChanges($switches);
        } elseif ($errors === []) {
            $errors = $this->preferences->getErrors();
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('advancedConfig'),
            successes: $reset ? [sprintf(
                //TRANS: parameter is the preference name
                _T('Preference \'%1$s\' has been reset to its default.'),
                $name
            )] : [],
            errors: $errors
        );
    }

    /**
     * Turn an experimental feature on or off
     */
    #[Route(
        name: 'saveFeatureFlagAdvancedConfig',
        pattern: '/advanced-config/feature',
        methods: ['POST']
    )]
    public function saveFeatureFlagAdvancedConfig(Request $request, Response $response): Response
    {
        $redirect_url = $this->getPageUrl('features');

        if (!$this->isConfirmed()) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                errors: [_T("Please confirm your password again.")]
            );
        }

        $post = $this->getPostedData($request);
        $flag = strtolower((string)($post['flag'] ?? ''));
        $turn_on = ($post['value'] ?? '0') === '1';
        $flags = $this->getFeatureFlags();

        try {
            $change = $turn_on ? $flags->computeTurnOn($flag) : $flags->computeTurnOff($flag);
        } catch (\DomainException $e) {
            // no log: a refused change, reported to the user; the page offers
            // no such change, only a forged request gets here
            $error = match ($e->getCode()) {
                FeatureFlagManager::ERR_LOCKED => sprintf(
                    _T("Set by the %s constant in behavior.inc.php, which takes precedence."),
                    'GALETTE_FEATURE_FLAGS'
                ),
                default => _T("An error occurred :("),
            };
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                errors: [$error]
            );
        }

        if (!$this->preferences->storeFeatureFlags($change['flags'])) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                errors: [_T("An error occurred :(")]
            );
        }

        $changed = $turn_on ? $change['added'] : $change['removed'];
        $successes = [];
        if ($changed !== []) {
            $this->history->add(
                $turn_on
                    ? _Tn("Feature turned on", "Features turned on", count($changed))
                    : _Tn("Feature turned off", "Features turned off", count($changed)),
                implode(', ', $changed)
            );
            $successes[] = sprintf(
                $turn_on
                    //TRANS: parameter is a comma separated list of feature names
                    ? _Tn('Feature turned on: %1$s.', 'Features turned on: %1$s.', count($changed))
                    //TRANS: parameter is a comma separated list of feature names
                    : _Tn('Feature turned off: %1$s.', 'Features turned off: %1$s.', count($changed)),
                implode(', ', $changed)
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $successes
        );
    }

    /**
     * Clear the cache, previous versions ones, or OPcache
     */
    #[Route(
        name: 'clearCacheAdvancedConfig',
        pattern: '/advanced-config/cache',
        methods: ['POST']
    )]
    public function clearCacheAdvancedConfig(
        Request $request,
        Response $response,
        CacheManager $cache,
        Opcache $opcache
    ): Response {
        $redirect_url = $this->getPageUrl('cache');

        if (!$this->isConfirmed()) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                errors: [_T("Please confirm your password again.")]
            );
        }

        $key = (string)($this->getPostedData($request)['cache'] ?? '');

        if ($key === 'opcache') {
            $reset = $opcache->reset();
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                successes: $reset ? [_T("OPcache has been reset.")] : [],
                errors: $reset ? [] : [_T("OPcache could not be reset.")]
            );
        }

        //caches are cleared one by one from the command line only
        if (
            !in_array(
                $key,
                [CacheManager::ALL, CacheManager::OLD_VERSIONS],
                strict: true
            )
        ) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                errors: [_T("Unknown cache.")]
            );
        }

        $successes = [];
        if ($cache->clear($key)) {
            $successes[] = $key === CacheManager::ALL
                ? _T("Cache has been cleared.")
                : _T("Previous versions caches have been deleted.");
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $successes,
            errors: $cache->getErrors()
        );
    }

    /**
     * Close every session but the current one
     */
    #[Route(
        name: 'closeSessionsAdvancedConfig',
        pattern: '/advanced-config/sessions',
        methods: ['POST']
    )]
    public function closeSessionsAdvancedConfig(
        Request $request,
        Response $response,
        AuthThrottle $throttle,
        EmergencyActions $emergency
    ): Response {
        $error = $this->checkEmergency($request, $throttle);
        if ($error === null && !$emergency->closeSessions($this->login)) {
            $error = _T("An error occurred :(");
        }
        if ($error === null) {
            //this session is kept open
            $this->session->login = $this->login;
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->getPageUrl('emergency'),
            successes: $error === null ? [_T("All sessions have been closed, but yours.")] : [],
            errors: $error !== null ? [$error] : []
        );
    }

    /**
     * Revoke every API access
     */
    #[Route(
        name: 'revokeApiAccessesAdvancedConfig',
        pattern: '/advanced-config/api-accesses',
        methods: ['POST']
    )]
    public function revokeApiAccessesAdvancedConfig(
        Request $request,
        Response $response,
        AuthThrottle $throttle,
        EmergencyActions $emergency
    ): Response {
        $error = $this->checkEmergency($request, $throttle);
        $count = 0;
        if ($error === null) {
            try {
                $count = $emergency->revokeApiAccesses();
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to revoke all API accesses', Analog::ERROR);
                $error = _T("An error occurred :(");
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->getPageUrl('emergency'),
            successes: $error === null
                ? [sprintf(_Tn('%1$d API access has been revoked.', '%1$d API accesses have been revoked.', $count), $count)]
                : [],
            errors: $error !== null ? [$error] : []
        );
    }

    /**
     * Can an emergency action run?
     *
     * The page must have been confirmed, and the password is asked again: these
     * actions cannot be undone.
     *
     * @return ?string Error message, null when the action can run
     */
    private function checkEmergency(Request $request, AuthThrottle $throttle): ?string
    {
        if (!$this->isConfirmed()) {
            return _T("Please confirm your password again.");
        }
        if (Galette::isDemo()) {
            return _T("Application runs under demo mode. This functionnality is not enabled, sorry.");
        }
        return $this->checkSuperAdminPassword(
            (string)($this->getPostedData($request)['password'] ?? ''),
            $throttle,
            'Wrong password given for an emergency action.'
        );
    }

    /**
     * Feature flags, as stored right now
     *
     * Built here rather than taken from the container: the shared instance
     * may have been loaded before the preferences it reads changed.
     */
    private function getFeatureFlags(): FeatureFlagManager
    {
        return new FeatureFlagManager($this->preferences);
    }

    /**
     * Build what the page displays, one entry per registered feature
     *
     * @return array<int, array<string, mixed>>
     */
    private function getPreviews(): array
    {
        $flags = $this->getFeatureFlags();
        $status = $flags->getAllFlagsWithStatus();
        $locked = $flags->isLockedByConstant();
        $previews = [];

        foreach (array_keys($flags->getRegistryFlags()) as $flag) {
            $previews[] = [
                'name'     => $flag,
                'label'    => $status[$flag]['description'],
                'enabled'  => $status[$flag]['enabled'],
                'stored'   => in_array($flag, $flags->getStoredFlags(), strict: true),
                'source'   => $status[$flag]['source'],
                //declared in behavior.inc.php or the environment, or the
                //constant is defined: nothing can be changed from here
                'locked'   => $locked || !in_array(
                    $status[$flag]['source'],
                    [null, FeatureFlagManager::SOURCE_DATABASE],
                    strict: true
                ),
                'requires' => $status[$flag]['requires'],
            ];
        }

        return $previews;
    }

    /**
     * Build what the page displays, one entry per preference
     *
     * @return array<int, array<string, mixed>>
     */
    private function getEntries(): array
    {
        $entries = [];

        foreach (PreferencesSchema::getAll() as $name => $schema) {
            $constant = PreferencesSchema::getConstant($name);
            $locked = $constant !== null && defined($constant);
            $sensitive = PreferencesSchema::isSensitive($name);

            //show what actually applies: a locked setting is served by its
            //constant, not by the value sitting in database. Read straight
            //from it rather than through getConfigValue(), which would report
            //the override again on every render.
            $value = $locked ? constant((string)$constant) : $this->preferences->$name;
            if (is_array($value)) {
                $value = implode(', ', $value);
            }

            $entries[] = [
                'name'      => $name,
                'known'     => true,
                'type'      => $schema['type'],
                //a secret is never rendered, only whether one is set
                'value'     => $sensitive ? null : $value,
                'is_set'    => ($value !== '' && $value !== null)
                    || ($name === 'pref_mail_smtp_password' && ProvidedSecret::isProvided(ProvidedSecret::SMTP_PASSWORD)),
                'default'   => $schema['default'],
                //a secret is stored hashed, so comparing it to the shipped
                //default says nothing: it would read as modified forever
                'is_default' => !$locked && !$sensitive
                    && $this->isDefault($schema['type'], $value, $schema['default']),
                'sensitive' => $sensitive,
                'readonly'  => PreferencesSchema::isReadOnly($name),
                'alpha'     => PreferencesSchema::isAlpha($name),
                'locked_by' => $locked ? $constant : null,
                'plugin'    => PreferencesSchema::getOwner($name),
                'min'       => $schema['min'] ?? null,
                'max'       => $schema['max'] ?? null,
            ];
        }

        //rows left in database by an older version, or by a plugin that is no
        //longer active: an active one declares its preferences and is listed above
        foreach (array_diff($this->preferences->getFieldsNames(), array_keys(PreferencesSchema::getAll())) as $name) {
            $entries[] = [
                'name'   => $name,
                'known'  => false,
                //nothing describes it any more, so nothing owns it either
                'plugin' => null,
                //nor does anything say it drives an alpha feature
                'alpha'  => false,
                'value'  => $this->preferences->$name,
            ];
        }

        return $entries;
    }

    /**
     * Is that value the one the schema declares as default?
     *
     * Compared loosely: values come back from database as strings, while
     * defaults are declared as the scalars they logically are.
     *
     * @param string $type    Preference type
     * @param mixed  $value   Current value
     * @param mixed  $default Declared default
     */
    private function isDefault(string $type, mixed $value, mixed $default): bool
    {
        if (is_bool($value) || is_bool($default)) {
            return (bool)$value === (bool)$default;
        }

        if ($type === PreferencesSchema::TYPE_COLOR) {
            //#ffffff and #FFFFFF are the same colour; validateValue() keeps
            //whichever case was typed, so only the comparison has to know
            return strcasecmp((string)$value, (string)$default) === 0;
        }

        return (string)$value === (string)$default;
    }
}
