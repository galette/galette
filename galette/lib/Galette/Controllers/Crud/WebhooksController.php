<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Analog\Analog;
use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Galette\Core\Galette;
use Galette\Entity\Webhook;
use Galette\Exception\EntityException;
use Galette\Repository\Webhooks;
use Galette\Webhooks\DeliveryQueue;
use Galette\Webhooks\DeliveryResult;
use Galette\Webhooks\Dispatcher;
use Galette\Webhooks\Payload\PayloadBuilder;
use Galette\Webhooks\TargetGuard;
use Galette\Webhooks\UnsafeTargetException;
use Galette\Webhooks\WebhookEvent;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Webhooks controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[Route(
    name: 'removeWebhook',
    pattern: '/webhooks/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveWebhook',
    pattern: '/webhooks/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class WebhooksController extends CrudController
{
    /** Session key prefix holding values of a form that could not be stored */
    private const string FORM_SESSION_KEY = 'webhook_form_';

    #[Inject]
    protected Dispatcher $dispatcher;
    #[Inject]
    protected DeliveryQueue $queue;
    #[Inject]
    protected PayloadBuilder $payload_builder;
    #[Inject]
    protected TargetGuard $target_guard;

    // CRUD - Create

    /**
     * Add page
     */
    #[Route(
        name: 'addWebhook',
        pattern: '/webhooks/add',
        methods: ['GET']
    )]
    public function add(Request $request, Response $response): Response
    {
        if (!$this->canCreate()) {
            return $this->levelTooLow($response);
        }
        return $this->renderForm($response, $this->factory->make(Webhook::class), _T('New webhook'));
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doAddWebhook',
        pattern: '/webhooks/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        if (!$this->canCreate()) {
            return $this->levelTooLow($response);
        }
        return $this->store($request, $response, $this->factory->make(Webhook::class));
    }

    /**
     * Is current user access level enough to create any webhook?
     */
    private function canCreate(): bool
    {
        return Webhook::getAccessLevels($this->login->getAccessLevel()) !== [];
    }

    /**
     * Redirect to list when current user access level is lower than any webhook one
     */
    private function levelTooLow(Response $response): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $this->redirectUri([]),
            errors: [_T('Your access level does not allow to create webhooks.')]
        );
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * Webhooks list page
     *
     * @param string|null     $option Unused
     * @param int|string|null $value  Unused
     */
    #[Route(
        name: 'webhooks',
        pattern: '/webhooks',
        methods: ['GET']
    )]
    public function list(Request $request, Response $response, ?string $option = null, int|string|null $value = null): Response
    {
        $this->view->render(
            $response,
            'pages/webhooks_list.html.twig',
            [
                'page_title' => _T('Webhooks'),
                'documentation' => 'usermanual/webhooks.html',
                //webhooks above current user access level are not shown at all
                'webhooks' => array_filter(
                    (new Webhooks($this->zdb))->getList(),
                    fn(Webhook $webhook): bool => $webhook->isManageableBy($this->login->getAccessLevel())
                ),
                'sees_all' => Webhook::getAccessLevels($this->login->getAccessLevel()) === Webhook::getAccessLevels(),
                'can_create' => $this->canCreate(),
                'summaries' => $this->queue->getSummaries(),
                //notifications are late on purpose while webhooks are suspended
                'overdue' => $this->dispatcher->isSuspended()
                    ? 0
                    : $this->queue->countOverdue($this->login->getAccessLevel()),
            ]
        );
        return $response;
    }

    /**
     * Webhooks filtering
     */
    public function filter(Request $request, Response $response): Response
    {
        //no filtering
        return $response;
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int $id Webhook identifier
     */
    #[Route(
        name: 'editWebhook',
        pattern: '/webhooks/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        $webhook = $this->loadWebhook($id);
        if ($webhook === null) {
            return $this->notFound($response);
        }
        return $this->renderForm(
            $response,
            $webhook,
            sprintf(
                //TRANS: %1$s is the webhook name
                _T('Edit webhook %1$s'),
                $webhook->getName()
            )
        );
    }

    /**
     * Edit action
     *
     * @param int $id Webhook identifier
     */
    #[Route(
        name: 'doEditWebhook',
        pattern: '/webhooks/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        $webhook = $this->loadWebhook($id);
        if ($webhook === null) {
            return $this->notFound($response);
        }
        return $this->store($request, $response, $webhook);
    }

    /**
     * Replace secret with a new one
     *
     * @param int $id Webhook identifier
     */
    #[Route(
        name: 'regenerateWebhookSecret',
        pattern: '/webhooks/{id:\d+}/secret',
        methods: ['POST']
    )]
    public function regenerateSecret(Response $response, int $id): Response
    {
        $webhook = $this->loadWebhook($id);
        if ($webhook === null) {
            return $this->notFound($response);
        }

        $stored = $webhook->regenerateSecret();
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('editWebhook', ['id' => (string)$id]),
            successes: $stored
                ? [_T('A new secret has been generated, update it on the receiver side.')]
                : [],
            errors: $stored ? [] : [_T('An error occurred generating a new secret.')]
        );
    }

    /**
     * Deliveries log page
     *
     * @param int $id Webhook identifier
     */
    #[Route(
        name: 'webhookDeliveries',
        pattern: '/webhooks/{id:\d+}/deliveries',
        methods: ['GET']
    )]
    public function deliveries(Response $response, int $id): Response
    {
        $webhook = $this->loadWebhook($id);
        if ($webhook === null) {
            return $this->notFound($response);
        }

        $this->view->render(
            $response,
            'pages/webhook_deliveries.html.twig',
            [
                'page_title' => sprintf(
                    //TRANS: %1$s is the webhook name
                    _T('Deliveries of webhook %1$s'),
                    $webhook->getName()
                ),
                'documentation' => 'usermanual/webhooks.html#deliveries-and-retries',
                'webhook' => $webhook,
                'deliveries' => array_map(
                    $this->prettifyPayload(...),
                    $this->queue->getForWebhook($id, $this->login->getAccessLevel())
                ),
                'max_attempts' => Dispatcher::MAX_ATTEMPTS,
            ]
        );
        return $response;
    }

    /**
     * Add an indented version of the payload, for display
     *
     * @param \ArrayObject<string, mixed> $delivery Delivery row
     *
     * @return \ArrayObject<string, mixed>
     */
    private function prettifyPayload(\ArrayObject $delivery): \ArrayObject
    {
        try {
            $delivery['payload_pretty'] = json_encode(
                json_decode((string)$delivery['payload'], flags: JSON_THROW_ON_ERROR),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
        } catch (\JsonException) {
            // no log: a payload that is not valid JSON is displayed as is
            $delivery['payload_pretty'] = $delivery['payload'];
        }
        return $delivery;
    }

    /**
     * Send a delivery again, right away
     *
     * @param int $id Delivery identifier
     */
    #[Route(
        name: 'retryWebhookDelivery',
        pattern: '/webhooks/deliveries/{id:\d+}/retry',
        methods: ['POST']
    )]
    public function retryDelivery(Response $response, int $id): Response
    {
        $webhook_id = $this->queue->getWebhookId($id);
        if ($webhook_id === null || $this->loadWebhook($webhook_id) === null) {
            return $this->notFound($response);
        }

        $redirect_url = $this->routeparser->urlFor('webhookDeliveries', ['id' => (string)$webhook_id]);
        if ($this->dispatcher->isSuspended()) {
            return $this->reportSuspended($response, $redirect_url);
        }

        return $this->reportResult($response, $this->dispatcher->sendNow($id), $redirect_url);
    }

    /**
     * Send a test event, right away
     *
     * @param int $id Webhook identifier
     */
    #[Route(
        name: 'pingWebhook',
        pattern: '/webhooks/{id:\d+}/ping',
        methods: ['POST']
    )]
    public function ping(Response $response, int $id): Response
    {
        $webhook = $this->loadWebhook($id);
        if ($webhook === null) {
            return $this->notFound($response);
        }

        $redirect_url = $this->routeparser->urlFor('webhookDeliveries', ['id' => (string)$id]);
        if ($this->dispatcher->isSuspended()) {
            //not queued either: a test sent later tells nothing
            return $this->reportSuspended($response, $redirect_url);
        }

        $delivery = $this->queue->enqueue($webhook, $this->payload_builder->ping(), DeliveryQueue::generateMessageId());
        return $this->reportResult($response, $this->dispatcher->sendNow($delivery), $redirect_url);
    }

    /**
     * Redirect, nothing being sent while webhooks are suspended
     *
     * @param string $redirect_url Where to go next
     */
    private function reportSuspended(Response $response, string $redirect_url): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            warnings: [_T("Webhooks are suspended, nothing has been sent.")]
        );
    }

    /**
     * Redirect with a delivery attempt outcome
     *
     * @param ?DeliveryResult $result       Attempt result, null if another worker was sending it
     * @param string          $redirect_url Where to go next
     */
    private function reportResult(Response $response, ?DeliveryResult $result, string $redirect_url): Response
    {
        if ($result === null) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                warnings: [_T('This delivery is being sent already.')]
            );
        }

        if ($result->isSuccess()) {
            return $this->redirect(
                response: $response,
                redirect_url: $redirect_url,
                successes: [
                    sprintf(
                        //TRANS: %1$d is the HTTP status code
                        _T('Delivery succeeded, the receiver answered %1$d.'),
                        (int)$result->status_code
                    )
                ]
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            errors: [
                sprintf(
                    //TRANS: %1$s is the error message
                    _T('Delivery failed: %1$s'),
                    //flash messages are displayed raw, and the error may hold the receiver answer
                    htmlspecialchars((string)$result->error)
                )
            ]
        );
    }

    /**
     * Store webhook from posted values
     *
     * @param Webhook $webhook Webhook to store
     */
    private function store(Request $request, Response $response, Webhook $webhook): Response
    {
        $post = $this->getPostedData($request);
        $is_new = $webhook->isNew();

        if (isset($post['cancel'])) {
            return $this->redirectToCancelUri($request, $response);
        }

        $stored_url = $is_new ? null : $webhook->getUrl();
        $this->hydrate($webhook, $post);
        $errors = $this->checkAndSave($webhook, $stored_url);

        if ($errors !== []) {
            //values are kept, not the object: it holds a database connection
            $this->session->{self::getFormSessionKey($webhook)} = $post;
            return $this->redirect(
                response: $response,
                redirect_url: $is_new
                    ? $this->routeparser->urlFor('addWebhook')
                    : $this->routeparser->urlFor('editWebhook', ['id' => (string)$webhook->getId()]),
                errors: $errors
            );
        }

        $warnings = [];
        if ($webhook->isInsecure()) {
            $warnings[] = _T('This webhook does not use https: data will be sent unencrypted.');
        }
        return $this->redirect(
            response: $response,
            //a new webhook is shown again, for its secret to be copied
            redirect_url: $is_new
                ? $this->routeparser->urlFor('editWebhook', ['id' => (string)$webhook->getId()])
                : $this->redirectUri([]),
            successes: [
                sprintf(
                    //TRANS: %1$s is the webhook name
                    _T('Webhook %1$s has been stored.'),
                    $webhook->getName()
                )
            ],
            warnings: $warnings
        );
    }

    /**
     * Check and save a hydrated webhook
     *
     * @param Webhook $webhook    Webhook to store
     * @param ?string $stored_url URL as currently stored, null for a new webhook
     *
     * @return string[] Errors, empty on success
     */
    private function checkAndSave(Webhook $webhook, ?string $stored_url): array
    {
        $errors = $webhook->validate();
        if ($errors === [] && !$webhook->isManageableBy($this->login->getAccessLevel())) {
            $errors[] = _T('A webhook access level cannot be higher than yours.');
        }
        //a webhook whose target is no longer allowed, or no longer resolves, must remain possible to disable;
        //nothing is sent to an inactive one, and targets are checked again before any sending
        $disabling = !$webhook->isActive() && $webhook->getUrl() === $stored_url;
        if ($errors === [] && !$disabling && !$this->isAllowedTarget($webhook->getUrl())) {
            $errors[] = _T('URL must target a public address: local and private networks are not allowed.');
        }
        if ($errors !== []) {
            return $errors;
        }

        try {
            if (!$webhook->save()) {
                $errors[] = _T('An error occurred storing the webhook :(');
            }
        } catch (EntityException $e) {
            Analog::log('Unable to store webhook | ' . $e->getMessage(), Analog::ERROR);
            if (Galette::isDebugEnabled()) {
                throw $e;
            }
            $errors[] = _T('An error occurred storing the webhook :(');
        }
        return $errors;
    }

    /**
     * Whether a webhook may target an URL
     */
    private function isAllowedTarget(string $url): bool
    {
        try {
            $this->target_guard->check($url);
            return true;
        } catch (UnsafeTargetException) {
            // no log: a validation failure, reported to the user
            return false;
        }
    }

    /**
     * Set posted values on webhook
     *
     * @param Webhook              $webhook Webhook
     * @param array<string, mixed> $post    Posted values
     */
    private function hydrate(Webhook $webhook, array $post): void
    {
        $events = [];
        foreach ((array)($post['events'] ?? []) as $value) {
            $event = is_string($value) ? WebhookEvent::tryFrom($value) : null;
            if ($event !== null) {
                $events[] = $event;
            }
        }

        $webhook
            ->setName((string)($post['name'] ?? ''))
            ->setUrl((string)($post['url'] ?? ''))
            ->setEvents($events)
            ->setAccessLevel((int)($post['access_level'] ?? 0))
            ->setActive(isset($post['active']));
    }

    /**
     * Get session key holding values of a webhook form that could not be stored
     *
     * One per webhook: values must not show up in the form of another one
     *
     * @param Webhook $webhook Webhook
     */
    private static function getFormSessionKey(Webhook $webhook): string
    {
        return self::FORM_SESSION_KEY . ($webhook->isNew() ? 'new' : (string)$webhook->getId());
    }

    /**
     * Display form
     *
     * @param Webhook $webhook    Webhook
     * @param string  $page_title Page title
     */
    private function renderForm(Response $response, Webhook $webhook, string $page_title): Response
    {
        //values of a form that could not be stored take precedence
        $key = self::getFormSessionKey($webhook);
        $post = $this->session->{$key} ?? null;
        if (is_array($post)) {
            $this->hydrate($webhook, $post);
        }
        unset($this->session->{$key});

        $this->view->render(
            $response,
            'pages/webhook_form.html.twig',
            [
                'page_title' => $page_title,
                'documentation' => 'usermanual/webhooks.html#managing-webhooks',
                'webhook' => $webhook,
                'is_new' => $webhook->isNew(),
                'grouped_events' => WebhookEvent::grouped(),
                'access_levels' => Webhook::getAccessLevels($this->login->getAccessLevel()),
            ]
        );
        return $response;
    }

    /**
     * Load a webhook current user can manage
     *
     * A webhook above current user access level is reported as unknown: its
     * URL, secret and deliveries would disclose data that user cannot see.
     *
     * @param int $id Webhook identifier
     */
    private function loadWebhook(int $id): ?Webhook
    {
        try {
            $webhook = $this->factory->make(Webhook::class, ['args' => $id]);
        } catch (EntityException) {
            // no log: already logged by AbstractEntity::load()
            return null;
        }

        if (!$webhook->isManageableBy($this->login->getAccessLevel())) {
            Analog::log(
                sprintf(
                    'User "%1$s" tried to reach webhook #%2$d, whose access level is higher than theirs.',
                    (string)$this->login->login,
                    $id
                ),
                Analog::WARNING
            );
            return null;
        }
        return $webhook;
    }

    /**
     * Redirect to list for an unknown webhook
     */
    private function notFound(Response $response): Response
    {
        return $this->redirect(
            response: $response,
            redirect_url: $this->redirectUri([]),
            errors: [_T('This webhook does not exist.')]
        );
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('webhooks');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveWebhook',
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
        $webhook = $this->loadWebhook((int)$args['id']);
        return sprintf(
            //TRANS: %1$s is the webhook name
            _T('Remove webhook %1$s'),
            $webhook?->getName() ?? ''
        );
    }

    /**
     * Remove object, along with its deliveries
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $webhook = $this->loadWebhook((int)$args['id']);
        if ($webhook === null) {
            $this->flash->addMessage('error_detected', _T('This webhook does not exist.'));
            return false;
        }
        return $webhook->delete();
    }

    // /CRUD - Delete
}
