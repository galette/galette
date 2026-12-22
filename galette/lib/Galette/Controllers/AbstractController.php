<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Analog\Analog;
use Galette\Access\AccessControl;
use Galette\Core\AuthThrottle;
use Galette\Core\Db;
use Galette\Core\History;
use Galette\Core\I18n;
use Galette\Core\L10n;
use Galette\Core\Login;
use Galette\Core\ObjectFactory;
use Galette\Core\Logo;
use Galette\Core\Mailing;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\PrintLogo;
use Galette\Core\Themes;
use Galette\Entity\ApiToken;
use Galette\Entity\FieldsConfig;
use Galette\Entity\ListsConfig;
use Galette\Util\Text;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\UploadedFileInterface;
use RKA\Session;
use Slim\Flash\Messages;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Slim\Routing\RouteContext;
use Slim\Routing\RouteParser;
use DI\Attribute\Inject;
use Slim\Views\Twig;

use function Safe\json_encode;
use function Safe\preg_match;

/**
 * Galette abstract controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

abstract class AbstractController
{
    #[Inject]
    protected Db $zdb;
    #[Inject]
    protected AccessControl $accessControl;
    #[Inject]
    protected Login $login;
    #[Inject]
    protected Preferences $preferences;
    #[Inject]
    protected Twig $view;
    #[Inject]
    protected Logo $logo;
    //only a few controllers use it: built when first read, see __get()
    protected PrintLogo $print_logo;
    #[Inject]
    protected Plugins $plugins;
    #[Inject]
    protected RouteParser $routeparser;
    #[Inject]
    protected History $history;
    #[Inject]
    protected ObjectFactory $factory;
    #[Inject]
    protected I18n $i18n;
    #[Inject]
    protected L10n $l10n;
    #[Inject]
    protected Session $session;
    #[Inject]
    protected Messages $flash;
    #[Inject]
    protected FieldsConfig $fields_config;
    #[Inject]
    protected ListsConfig $lists_config;
    /**
     * @var array<string,mixed>
     */
    #[Inject("members_fields")]
    protected array $members_fields;
    /**
     * @var array<string,mixed>
     */
    #[Inject("members_form_fields")]
    protected array $members_form_fields;
    /**
     * @var array<int,array<string,mixed>>
     */
    #[Inject("members_fields_cats")]
    protected array $members_fields_cats;

    /**
     * Constructor
     */
    public function __construct(private readonly ContainerInterface $container)
    {
        //looking the print logo up costs a query; reading the property then goes through __get()
        unset($this->print_logo);
    }

    /**
     * Build lazy properties when first read
     *
     * @param string $name Property name
     */
    public function __get(string $name): mixed
    {
        if ($name === 'print_logo') {
            return $this->print_logo = $this->container->get(PrintLogo::class);
        }

        trigger_error(sprintf('Undefined property: %s::$%s', static::class, $name), E_USER_WARNING);
        return null;
    }

    /**
     * Galette redirection workflow
     * Each user have a default homepage depending on it status (logged in or not, its credentials, etc.
     */
    protected function galetteRedirect(Request $request, Response $response): Response
    {
        if ($this->login->isLogged()) {
            $urlRedirect = null;
            if ($this->session->urlRedirect !== null) {
                $urlRedirect = $this->session->urlRedirect;
                $this->session->urlRedirect = null;
            }

            if ($urlRedirect !== null && $this->isLocalUrl($urlRedirect)) {
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $urlRedirect);
            } elseif (
                $this->login->isSuperAdmin()
                || $this->login->isAdmin()
                || $this->login->isStaff()
            ) {
                if (
                    !isset($_COOKIE['show_galette_dashboard'])
                    || $_COOKIE['show_galette_dashboard'] == 1
                ) {
                    return $response
                        ->withStatus(301)
                        ->withHeader('Location', $this->routeparser->urlFor('dashboard'));
                } else {
                    return $response
                        ->withStatus(301)
                        ->withHeader('Location', $this->routeparser->urlFor('members'));
                }
            } else {
                return $response
                    ->withStatus(301)
                    ->withHeader('Location', $this->routeparser->urlFor('dashboard'));
            }
        } else {
            return $response
                ->withStatus(301)
                ->withHeader('Location', $this->routeparser->urlFor('login'));
        }
    }

    /**
     * Does a URL stay on current instance?
     *
     * The page to go to after login can be given by a link: it must not lead to
     * another website. Browsers drop spaces and control characters around, and
     * read backslashes as slashes.
     *
     * @param string $url URL
     */
    private function isLocalUrl(string $url): bool
    {
        return preg_match('~[\x00-\x20\x7f\\\\]~', $url) !== 1
            && preg_match('~^(//|[^/?#]*:)~', $url) !== 1;
    }

    /**
     * Get route arguments
     * php-di bridge pass each variable, not an array of all arguments
     *
     * @return array<string,mixed>
     */
    protected function getArgs(Request $request): array
    {
        return $this->getRouteArguments($request);
    }

    /**
     * Get the request body, decoded by Slim
     *
     * @return array<string,mixed>
     */
    protected function getPostedData(Request $request): array
    {
        $body = $request->getParsedBody();
        return is_array($body) ? $body : [];
    }

    /**
     * Check if request has been made via AJAX (XMLHttpRequest)
     */
    protected function isAjax(Request $request): bool
    {
        return $request->getHeaderLine('X-Requested-With') === 'XMLHttpRequest';
    }

    /**
     * Get a JSON response
     *
     * @param Response            $response Response instance
     * @param array<string,mixed> $data     Data to send
     * @param int                 $status   HTTP status code
     */
    protected function withJson(Response $response, array $data, int $status = 200): Response
    {
        $response = $response->withStatus($status);
        $response = $response->withHeader('Content-Type', 'application/json');
        $response->getBody()->write(json_encode($data));
        return $response;
    }

    /**
     * Get filter name in session
     *
     * @param string                   $filter_name Filter name
     * @param array<string,mixed>|null $args        Arguments
     */
    public function getFilterName(string $filter_name, ?array $args = null): string
    {
        if (empty($filter_name)) {
            throw new \OutOfBoundsException(
                'Filter name cannot be empty!'
            );
        }

        if (isset($args['prefix'])) {
            $filter_name = $args['prefix'] . '_' . $filter_name;
        }

        if (isset($args['suffix'])) {
            $filter_name .= '_' . $args['suffix'];
        }

        $filter_name .= '_filter';

        return Text::slugify($filter_name);
    }

    /**
     * Get a filter from session, from its name sent in request (session_var)
     *
     * Requested session entry is used only when it holds an instance of expected class,
     * default one is used otherwise.
     *
     * @template T of object
     *
     * @param Request         $request      PSR Request
     * @param string          $default_name Default session entry name
     * @param class-string<T> $class        Expected class
     *
     * @return T
     */
    protected function getRequestedSessionFilter(Request $request, string $default_name, string $class): object
    {
        $post = $this->getPostedData($request);
        $get = $request->getQueryParams();

        $session_var = $post['session_var'] ?? $get['session_var'] ?? $default_name;
        if (!is_string($session_var) || $session_var === '') {
            $session_var = $default_name;
        }

        $filters = $this->session->$session_var ?? null;
        if ($filters instanceof $class) {
            return $filters;
        }

        if ($session_var !== $default_name) {
            Analog::log(
                sprintf(
                    'Session entry "%1$s" is not a %2$s, ignored.',
                    $session_var,
                    $class
                ),
                Analog::WARNING
            );
            $filters = $this->session->$default_name ?? null;
            if ($filters instanceof $class) {
                return $filters;
            }
        }

        return $this->factory->make($class);
    }

    /**
     * Keep the values of a form that could not be stored, to display them again
     *
     * Only values are kept: entities receive services that cannot be serialized,
     * the form page builds the entity again and checks these values.
     *
     * Uploaded files are not kept, only their names, aside from the values that
     * are checked again: the form page asks for them again, see pullFormFiles().
     *
     * @param string               $form   Form name, with the identifier of the edited object
     * @param array<string, mixed> $values Submitted values
     * @param array<string, mixed> $files  Uploaded files, as from the request
     */
    protected function keepFormValues(string $form, array $values, array $files = []): void
    {
        $this->session->{'form_values_' . $form} = $values;

        $names = [];
        foreach ($files as $field => $file) {
            if ($file instanceof UploadedFileInterface && $file->getError() === UPLOAD_ERR_OK) {
                $names[$field] = (string)$file->getClientFilename();
            }
        }
        if ($names !== []) {
            $this->session->{'form_files_' . $form} = $names;
        } else {
            unset($this->session->{'form_files_' . $form});
        }
    }

    /**
     * Get the values kept for a form, which are then forgotten
     *
     * @param string $form Form name, with the identifier of the edited object
     *
     * @return ?array<string, mixed>
     */
    protected function pullFormValues(string $form): ?array
    {
        $key = 'form_values_' . $form;
        $values = $this->session->{$key} ?? null;
        unset($this->session->{$key});
        return is_array($values) ? $values : null;
    }

    /**
     * Get the names of the files that were sent with kept values, which are then forgotten
     *
     * Files are not kept: the form page warns they have to be selected again,
     * see keptFilesWarnings().
     *
     * @param string $form Form name, with the identifier of the edited object
     *
     * @return array<string, string> File names, indexed by field
     */
    protected function pullFormFiles(string $form): array
    {
        $key = 'form_files_' . $form;
        $names = $this->session->{$key} ?? [];
        unset($this->session->{$key});
        if (!is_array($names)) {
            return [];
        }

        return array_map(strval(...), $names);
    }

    /**
     * Warn files sent with a submission displayed again have to be selected again
     *
     * @param array<string, string> $names File names, see pullFormFiles()
     *
     * @return array<string> Warnings, for the warning_detected view variable
     */
    protected function keptFilesWarnings(array $names): array
    {
        if ($names === []) {
            return [];
        }

        return [
            sprintf(
                //TRANS: %1$s is the list of the file names
                _T('Files are not kept when a form is displayed again: select %1$s again.'),
                //messages are displayed as HTML
                htmlspecialchars(implode(', ', $names), ENT_QUOTES)
            )
        ];
    }

    /**
     * Store the logo sent with a form, or delete the current one
     *
     * @param array<string, mixed> $files Uploaded files
     * @param array<string, mixed> $post  Posted data
     *
     * @return array<int|string, string> Errors
     */
    protected function handleLogoFiles(array $files, array $post): array
    {
        $errors = [];
        if (isset($files['logo'])) {
            $file_res = $this->preferences->handleLogo($this->logo, $files['logo']);
            if (is_array($file_res)) {
                $errors = array_merge($errors, $file_res);
            }
        }
        if (isset($post['del_logo']) && !$this->logo->delete()) {
            $errors[] = _T("Delete failed");
        }

        return $errors;
    }

    /**
     * Keep the mailing being composed in session, as data
     *
     * @param Mailing $mailing Mailing being composed
     */
    protected function keepMailing(Mailing $mailing): void
    {
        $this->session->mailing_draft = $mailing->toDraft();
    }

    /**
     * Get the mailing being composed, if any
     */
    protected function getKeptMailing(): ?Mailing
    {
        $draft = $this->session->mailing_draft ?? null;
        if (!is_array($draft)) {
            return null;
        }
        return $this->factory->make(Mailing::class)->restoreDraft($draft);
    }

    /**
     * Forget the mailing being composed
     */
    protected function forgetMailing(): void
    {
        unset($this->session->mailing_draft);
    }

    /**
     * Redirect with errors
     *
     * @param Response $response     PSR Response
     * @param string[] $errors       Errors to report
     * @param string   $redirect_url URL to redirect to
     */
    protected function redirectWithErrors(Response $response, array $errors, string $redirect_url): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            errors: $errors
        );
    }

    /**
     * Preview a theme: it is displayed instead of the one of the instance,
     * from next page and in current session only
     *
     * @param mixed $theme Theme name, as posted; null to display the theme of the instance again
     */
    protected function previewTheme(mixed $theme): void
    {
        if (
            is_string($theme)
            && Themes::exists($theme)
            && $theme !== Themes::resolve((string)$this->preferences->pref_theme)
        ) {
            $this->session->{Themes::SESSION_PREVIEW} = $theme;
        } else {
            unset($this->session->{Themes::SESSION_PREVIEW});
        }
    }

    /**
     * Redirect with errors
     *
     * @param Response $response     PSR Response
     * @param string   $redirect_url URL to redirect to
     * @param string[] $successes    Successes to report
     * @param string[] $warnings     Warnings to report
     * @param string[] $errors       Errors to report
     */
    protected function redirect(
        Response $response,
        string $redirect_url,
        array $successes = [],
        array $warnings = [],
        array $errors = []
    ): Response {
        //report successes
        foreach ($successes as $success) {
            $this->flash->addMessage(
                'success_detected',
                $success
            );
        }

        //report warnings
        foreach ($warnings as $warning) {
            $this->flash->addMessage(
                'warning_detected',
                $warning
            );
        }

        //report errors
        foreach ($errors as $error) {
            $this->flash->addMessage(
                'error_detected',
                $error
            );
        }

        //redirect to calling action
        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect_url);
    }

    /**
     * Warnings for a member whose password has just been changed
     *
     * Applications are signed out, but not scripts using a personal token:
     * whoever changes a password because it leaked has to know.
     *
     * @param int $id_adh Member id
     *
     * @return list<string>
     */
    protected function getPasswordChangeWarnings(int $id_adh): array
    {
        if (!ApiToken::hasPersonal($this->zdb, $id_adh)) {
            return [];
        }
        return [_T('Your API tokens still work: revoke those someone else may know.')];
    }

    /**
     * Check the superadmin password asked again by a sensitive page
     *
     * A wrong one counts as a failed login on the superadmin account: an open
     * session must not offer a way around the login throttle.
     *
     * @param string       $password    Submitted password
     * @param AuthThrottle $throttle    Authentication throttle
     * @param string       $failure_log What to log when the password is wrong
     *
     * @return string|null Error to report, null when the password is right
     */
    protected function checkSuperAdminPassword(
        string $password,
        AuthThrottle $throttle,
        string $failure_log
    ): ?string {
        $admin_login = (string)$this->preferences->pref_admin_login;

        $delay = $throttle->getRetryDelay($admin_login);
        if ($delay > 0) {
            $this->history->add(_T("Authentication throttled"), $admin_login);
            Analog::log(
                'Superadmin password check throttled, ' . $delay . ' seconds left.',
                Analog::INFO
            );
            return _T("Too many failed attempts. Please try again later.");
        }

        if (!password_verify($password, (string)$this->preferences->pref_admin_pass)) {
            $throttle->recordFailure($admin_login);
            Analog::log($failure_log, Analog::WARNING);
            return _T("Wrong password!");
        }

        return null;
    }

    /**
     * Get current route information from request
     *
     * @param Request $request PSR7 request
     */
    protected function getRoute(Request $request): ?\Slim\Interfaces\RouteInterface
    {
        $routeContext = RouteContext::fromRequest($request);
        return $routeContext->getRoute();
    }

    /**
     * Get current route name
     *
     * @param Request $request PSR7 request
     */
    protected function getRouteName(Request $request): ?string
    {
        return $this->getRoute($request)?->getName();
    }

    /**
     * Get current route arguments
     *
     * @param Request $request PSR7 request
     *
     * @return array<string, string>
     */
    protected function getRouteArguments(Request $request): array
    {
        return $this->getRoute($request)?->getArguments() ?? [];
    }

    /**
     * Get current route pattern
     *
     * @param Request $request PSR7 request
     */
    protected function getRoutePattern(Request $request): ?string
    {
        return $this->getRoute($request)?->getPattern();
    }

    /**
     * Get current route allowed methods
     *
     * @param Request $request PSR7 request
     *
     * @return string[]
     */
    protected function getRouteMethods(Request $request): array
    {
        return $this->getRoute($request)?->getMethods() ?? [];
    }

    /**
     * Check if current route has a specific name
     *
     * @param Request $request PSR7 request
     * @param string  $name    Route name to check
     */
    protected function isRoute(Request $request, string $name): bool
    {
        return $this->getRouteName($request) === $name;
    }

    /**
     * Generate URL for current route with different parameters
     *
     * @param Request              $request     PSR7 request
     * @param array<string,string> $data        Route parameters
     * @param array<string,mixed>  $queryParams Query string parameters
     */
    protected function urlForCurrentRoute(Request $request, array $data = [], array $queryParams = []): string
    {
        $routeName = $this->getRouteName($request);
        if (!$routeName) {
            throw new \RuntimeException('Cannot generate URL: current route has no name');
        }
        return $this->routeparser->urlFor($routeName, $data, $queryParams);
    }
}
