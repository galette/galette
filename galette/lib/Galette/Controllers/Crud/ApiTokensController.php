<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Galette\Core\History;
use Galette\Entity\Adherent;
use Galette\Entity\ApiToken;
use Galette\OAuth\Consents;
use Safe\DateTimeImmutable;
use Safe\Exceptions\DatetimeException;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Throwable;

/**
 * Personal access tokens of the REST API
 *
 * Members manage their own tokens; those allowed to manage the API see and
 * revoke the tokens of everyone. Nothing here exists while the API feature
 * flag is off; tokens can only be revoked while the API is disabled in the
 * preferences.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[Route(
    name: 'removeApiToken',
    pattern: '/api-tokens/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveApiToken',
    pattern: '/api-tokens/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class ApiTokensController extends CrudController
{
    private const string STATUS_ACTIVE = 'active';
    private const string STATUS_EXPIRED = 'expired';

    // CRUD - Create

    /**
     * Add page: the form is part of the list
     */
    public function add(Request $request, Response $response): Response
    {
        return $this->redirect($response, $this->routeparser->urlFor('apiTokens'));
    }

    /**
     * Create a token for the logged in member, and show it this once
     */
    #[Route(
        name: 'doAddApiToken',
        pattern: '/api-tokens',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        if (!$this->ownsTokens()) {
            return $this->redirect($response, $this->routeparser->urlFor('apiTokens'));
        }
        if (!$this->preferences->pref_api_enabled) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T('An API token cannot be created while the REST API is disabled.')],
                redirect_url: $this->routeparser->urlFor('apiTokens')
            );
        }
        if ($this->login->isImpersonated()) {
            //it would outlive the impersonation, under the name of the member
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T('An API token cannot be created on behalf of someone else.')],
                redirect_url: $this->routeparser->urlFor('apiTokens')
            );
        }

        $post = $this->getPostedData($request);
        $form = [
            'name' => trim((string)($post['name'] ?? '')),
            'expiration_date' => trim((string)($post['expiration_date'] ?? '')),
            'allowed_addresses' => trim((string)($post['allowed_addresses'] ?? ''))
        ];

        $token = new ApiToken($this->zdb);
        $token
            ->setMemberId((int)$this->login->id)
            ->setName($form['name'])
            ->setScopes([ApiToken::SCOPE_READ])
            ->setAllowedAddresses($form['allowed_addresses']);

        $errors = [];
        if ($form['expiration_date'] !== '') {
            $date = $this->parseDate($form['expiration_date']);
            if ($date === null) {
                $errors[] = _T('Expiration date is invalid.');
            } else {
                //valid until the end of the chosen day
                $token->setExpirationDate(date: $date->setTime(23, 59, 59));
            }
        }
        $errors = array_merge($errors, $token->validate());

        if ($errors === [] && !$token->save()) {
            $errors[] = _T('An error occurred while storing the token.');
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                //messages are displayed as HTML, and some hold what was submitted
                $this->flash->addMessageNow('error_detected', htmlspecialchars($error));
            }
            return $this->renderOwnList($response, $form);
        }

        $this->history->add(
            _T('API token created'),
            sprintf('#%d "%s"', $token->getId(), $token->getName())
        );

        //rendered straight away rather than through a redirect: the token is
        //only ever held in this response, never in the session
        $this->view->render(
            $response,
            'pages/api_token_created.html.twig',
            [
                'page_title' => _T('API token created'),
                'token' => $token
            ]
        );
        return $response;
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * Tokens of the logged in member
     */
    #[Route(
        name: 'apiTokens',
        pattern: '/api-tokens',
        methods: ['GET']
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        return $this->renderOwnList($response);
    }

    /**
     * Tokens of every member
     */
    #[Route(
        name: 'allApiTokens',
        pattern: '/api-tokens/all',
        methods: ['GET']
    )]
    public function listAll(Response $response): Response
    {
        $filters = $this->getFilters();
        $tokens = ApiToken::getList(
            $this->zdb,
            $filters['member'],
            $filters['status'] === null ? null : $filters['status'] === self::STATUS_EXPIRED
        );
        //the filtered member is kept, even once all their tokens are revoked
        $members = Adherent::getSNames(
            $this->zdb,
            array_filter([...ApiToken::getOwners($this->zdb), $filters['member']])
        );
        asort($members, SORT_NATURAL | SORT_FLAG_CASE);
        $this->view->render(
            $response,
            'pages/api_tokens_list.html.twig',
            [
                'page_title' => _T('API tokens of all members'),
                'all' => true,
                'tokens' => $tokens,
                'members' => $members,
                'filters' => $filters,
                'statuses' => [
                    self::STATUS_ACTIVE => _T('Active'),
                    self::STATUS_EXPIRED => _T('Expired')
                ]
            ]
        );
        return $response;
    }

    /**
     * Filter the tokens of every member
     */
    #[Route(
        name: 'filterAllApiTokens',
        pattern: '/api-tokens/all/filter',
        methods: ['POST']
    )]
    public function filter(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $member = filter_var($post['member_filter'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $status = $post['status_filter'] ?? null;

        $filters = [];
        if (!isset($post['clear_filter'])) {
            $filters = [
                'member' => $member === false ? null : $member,
                'status' => in_array($status, [self::STATUS_ACTIVE, self::STATUS_EXPIRED], strict: true) ? $status : null
            ];
        }
        $this->session->{$this->getFilterName('all_api_tokens')} = $filters;

        return $this->redirect($response, $this->routeparser->urlFor('allApiTokens'));
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page: tokens cannot be changed, only revoked
     */
    public function edit(Request $request, Response $response, int $id): Response
    {
        throw new HttpNotFoundException($request);
    }

    /**
     * Edit action: tokens cannot be changed, only revoked
     */
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        throw new HttpNotFoundException($request);
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Revocation confirmation, for a token one may revoke only
     */
    public function confirmDelete(Request $request, Response $response): Response
    {
        $this->ensureRevocable($request);
        return parent::confirmDelete($request, $response);
    }

    /**
     * Revocation, of a token one may revoke only
     */
    public function delete(Request $request, Response $response): Response
    {
        $this->ensureRevocable($request);
        return parent::delete($request, $response);
    }

    /**
     * Revocation confirmation, for the tokens selected in a list
     */
    #[Route(
        name: 'removeApiTokens',
        pattern: '/api-tokens/{list:own|all}/remove',
        methods: ['POST']
    )]
    public function confirmDeleteSelection(Request $request, Response $response): Response
    {
        $args = $this->getArgs($request);
        if ($this->getIdsToRemove($args, $this->getPostedData($request)) === []) {
            return $this->redirectWithErrors(
                response: $response,
                errors: [_T('No API token was selected, please check at least one.')],
                redirect_url: $this->redirectUri($args)
            );
        }
        return parent::confirmDelete($request, $response);
    }

    /**
     * Revocation of the tokens selected in a list; what can be revoked is
     * checked on each of them, see revokeAll()
     */
    #[Route(
        name: 'doRemoveApiTokens',
        pattern: '/api-tokens/{list:own|all}/remove/confirmed',
        methods: ['POST']
    )]
    public function deleteSelection(Request $request, Response $response): Response
    {
        return parent::delete($request, $response);
    }

    /**
     * Get ID to remove: the one in the route, or the selected ones
     *
     * @param array<string,mixed>  $args Request arguments
     * @param ?array<string,mixed> $post POST values
     *
     * @return null|int|int[]
     */
    protected function getIdsToRemove(array &$args, ?array $post): int|array|null
    {
        if (!isset($args['list'])) {
            return parent::getIdsToRemove($args, $post);
        }
        //from the confirmation, or from the list
        $ids = (array)($post['id'] ?? $post['entries_sel'] ?? []);
        $args['ids'] = array_values(array_unique(array_map(intval(...), $ids)));
        return $args['ids'];
    }

    /**
     * Get redirection URI: back to the list the token was in
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        if (isset($args['list'])) {
            return $this->routeparser->urlFor($args['list'] === 'all' ? 'allApiTokens' : 'apiTokens');
        }
        $token = isset($args['id']) ? $this->loadToken((int)$args['id']) : null;
        if ($token !== null && !$this->isOwn($token)) {
            return $this->routeparser->urlFor('allApiTokens');
        }
        return $this->routeparser->urlFor('apiTokens');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        if (isset($args['list'])) {
            return $this->routeparser->urlFor('doRemoveApiTokens', ['list' => $args['list']]);
        }
        return $this->routeparser->urlFor(
            'doRemoveApiToken',
            ['id' => (string)$args['id']]
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        if (isset($args['list'])) {
            $count = count($args['ids']);
            return sprintf(
                //TRANS: %1$d is the number of API tokens
                _Tn('You are about to revoke %1$d API token.', 'You are about to revoke %1$d API tokens.', $count),
                $count
            );
        }
        $token = $this->loadToken((int)$args['id']);
        return sprintf(
            //TRANS: %1$s is the name of an API token
            _T('Revoke API token %1$s'),
            $token?->getName() ?? ''
        );
    }

    /**
     * Revoke a token, or the selected ones
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        return $this->revokeAll(isset($args['list']) ? $args['ids'] : [(int)$args['id']]);
    }

    /**
     * Revoke all the given tokens, or none of them
     *
     * An application that renewed its access since the list was displayed has
     * another token: passing over the missing one would let believe it is out.
     *
     * @param int[] $ids Tokens identifiers
     */
    private function revokeAll(array $ids): bool
    {
        $this->zdb->beginTransaction();
        try {
            $tokens = [];
            foreach ($ids as $id) {
                $token = $this->loadToken($id);
                //locked: an application may be renewing its access right now
                if ($token !== null && $this->isRevocable($token) && $token->lock()) {
                    $tokens[] = $token;
                }
            }
            $complete = $tokens !== [] && count($tokens) === count($ids);
            foreach ($complete ? $tokens : [] as $token) {
                if (!$this->revoke($token)) {
                    throw new \RuntimeException('Cannot revoke API token #' . $token->getId());
                }
            }
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }

        if (!$complete) {
            $this->flash->addMessage(
                'error_detected',
                _T('Nothing has been revoked: some of the selected API tokens no longer exist, or cannot be revoked by you. Reload the list, and try again.')
            );
        }
        return $complete;
    }

    /**
     * Revoke a token, and keep track of it
     *
     * @param ApiToken $token Token
     */
    private function revoke(ApiToken $token): bool
    {
        $description = sprintf('#%d "%s"', $token->getId(), $token->getName());
        $application = $token->getApplicationId();
        if ($application !== null) {
            //the application would silently get another one
            (new Consents($this->zdb))->revoke($application, $token->getMemberId());
        } elseif (!$token->delete()) {
            return false;
        }
        $this->history->add(_T('API token revoked'), $description);
        return true;
    }

    // /CRUD - Delete

    /**
     * Get the filters of the list of all tokens
     *
     * @return array{member: ?int, status: ?string}
     */
    private function getFilters(): array
    {
        $filters = $this->session->{$this->getFilterName('all_api_tokens')};
        return [
            'member' => $filters['member'] ?? null,
            'status' => $filters['status'] ?? null
        ];
    }

    /**
     * Render the tokens of the logged in member, with the creation form
     *
     * @param Response             $response Response
     * @param array<string,string> $form     Values of the creation form
     */
    private function renderOwnList(Response $response, array $form = []): Response
    {
        $this->view->render(
            $response,
            'pages/api_tokens_list.html.twig',
            [
                'page_title' => _T('API tokens'),
                'all' => false,
                'owns_tokens' => $this->ownsTokens(),
                'can_create' => $this->preferences->pref_api_enabled
                    && $this->ownsTokens()
                    && !$this->login->isImpersonated(),
                'can_manage' => $this->accessControl->can('api:manage', login: $this->login),
                //those of applications have their own page
                'tokens' => array_filter(
                    $this->ownsTokens() ? ApiToken::getList($this->zdb, (int)$this->login->id) : [],
                    static fn(ApiToken $token): bool => !$token->isFromApplication()
                ),
                'form' => $form + ['name' => '', 'expiration_date' => '', 'allowed_addresses' => ''],
                'client_address' => History::findUserIPAddress($this->preferences)
            ]
        );
        return $response;
    }

    /**
     * Read a date in the format of the language, refusing overflowing ones
     *
     * @param string $value Date
     */
    private function parseDate(string $value): ?DateTimeImmutable
    {
        try {
            $date = DateTimeImmutable::createFromFormat('!' . __('Y-m-d'), $value);
        } catch (DatetimeException) {
            // no log: a date typed by the member, reported to them as invalid
            return null;
        }
        return $date->format(__('Y-m-d')) === $value ? $date : null;
    }

    /**
     * Whether the logged in account can own tokens: the super administrator
     * is not a member
     */
    private function ownsTokens(): bool
    {
        return !$this->login->isSuperAdmin() && $this->login->id !== null;
    }

    /**
     * Whether a token belongs to the logged in member
     *
     * @param ApiToken $token Token
     */
    private function isOwn(ApiToken $token): bool
    {
        return $this->ownsTokens() && $token->getMemberId() === (int)$this->login->id;
    }

    /**
     * Load a token, without complaining when it does not exist
     *
     * @param int $id Token identifier
     */
    private function loadToken(int $id): ?ApiToken
    {
        $select = $this->zdb->select(ApiToken::TABLE);
        $select->where([ApiToken::PK => $id]);
        $row = $this->zdb->execute($select)->current();
        return $row === null ? null : new ApiToken($this->zdb, $row);
    }


    /**
     * Answer 404 for a token that does not exist or cannot be revoked by the
     * logged in account: its own tokens, or any with the right permission
     *
     * @param Request $request Request
     */
    private function ensureRevocable(Request $request): void
    {
        $token = $this->loadToken((int)($this->getArgs($request)['id'] ?? 0));
        if ($token === null || !$this->isRevocable($token)) {
            throw new HttpNotFoundException($request);
        }
    }

    /**
     * Whether a token can be revoked by the logged in account: its own
     * tokens, or any with the right permission
     *
     * @param ApiToken $token Token
     */
    private function isRevocable(ApiToken $token): bool
    {
        return $this->isOwn($token) || $this->accessControl->can('api:manage', login: $this->login);
    }
}
