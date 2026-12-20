<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Core\Authentication;
use Galette\Entity\Webhook;
use Galette\Tests\GaletteRoutingTestCase;
use Galette\Webhooks\DeliveryQueue;
use Galette\Webhooks\Dispatcher;
use Galette\Webhooks\Payload\Envelope;
use Galette\Webhooks\TargetGuard;
use Galette\Webhooks\WebhookEvent;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Clock\ClockInterface;

use function Safe\json_decode;

/**
 * Webhooks controller tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class WebhooksController extends GaletteRoutingTestCase
{
    protected int $seed = 20261005093000;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: true));
        //every host name resolves to a public address, without querying any DNS
        $this->container->set(TargetGuard::class, self::getTargetGuard());
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->preferences->updateWebhooksEnabled(enabled: false);
        parent::tearDown();
    }

    /**
     * Get a target guard that does not query any DNS
     */
    public static function getTargetGuard(): TargetGuard
    {
        return new TargetGuard(allow_local: false, resolver: fn(string $host): array => ['93.184.215.14']);
    }

    /**
     * Create a webhook
     */
    private function createWebhook(): Webhook
    {
        $webhook = $this->container->make(Webhook::class)
            ->setName('n8n')
            ->setUrl('https://n8n.example.com/webhook/galette')
            ->setEvents([WebhookEvent::MemberCreated]);
        $this->assertTrue($webhook->save());
        return $webhook;
    }

    /**
     * Test access is for administrators only
     */
    public function testAccess(): void
    {
        $request = $this->createRequest('webhooks');

        $test_response = $this->app->handle($request);
        $this->expectLogin($test_response);

        //staff members cannot manage webhooks
        $this->logSuperAdmin();
        $member = $this->getMemberOne();
        $this->getStaffMember($member);
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertTrue($this->login->isStaff());
        $test_response = $this->app->handle($request);
        $this->expectAuthMiddlewareRefused($test_response);
        $this->resetStaffStatus($member, $member);
    }

    /**
     * Test those granted webhooks management cannot go above their own access level
     */
    public function testBoundToEditorLevel(): void
    {
        $this->logSuperAdmin();
        $admin_webhook = $this->createWebhook()->setName('Admin level')->setAccessLevel(Authentication::ACCESS_ADMIN);
        $this->assertTrue($admin_webhook->save());
        $staff_webhook = $this->createWebhook()->setName('Staff level');
        $this->assertTrue($staff_webhook->save());
        $admin_id = (string)$admin_webhook->getId();
        $staff_id = (string)$staff_webhook->getId();
        $delivery = (new DeliveryQueue($this->zdb))->enqueue(
            $admin_webhook,
            new Envelope(WebhookEvent::MemberCreated, ['id' => 1]),
            'msg_bound'
        );
        //built while the staff webhook was at administrator level
        $queue = new DeliveryQueue($this->zdb);
        $hidden = $queue->enqueue(
            $staff_webhook,
            new Envelope(WebhookEvent::MemberCreated, ['id' => 1, 'others_infos_admin' => 'Admin only note']),
            'msg_hidden'
        );
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update->set(['access_level' => Authentication::ACCESS_ADMIN])->where([DeliveryQueue::PK => $hidden]);
        $this->zdb->execute($update);
        $queue->enqueue(
            $staff_webhook,
            new Envelope(WebhookEvent::MemberCreated, ['id' => 1, 'info_public' => 'Staff visible note']),
            'msg_shown'
        );

        //a staff member given webhooks management through a role
        $member = $this->getMemberOne();
        $this->getStaffMember($member);
        $role = $this->container->make(\Galette\Access\Role::class);
        $role->setName('Webhooks keeper');
        $role->setPermissions(['webhook:manage'], $this->container->get(\Galette\Access\Permissions::class));
        $this->assertTrue($role->save());
        $this->assertTrue($this->container->get(\Galette\Access\Roles::class)->give(self::notNull($member->id), $role->getId()));
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame(Authentication::ACCESS_STAFF, $this->login->getAccessLevel());

        //higher level webhooks are not listed, nor their overdue deliveries counted
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update->set(['next_attempt_at' => date('Y-m-d H:i:s', time() - 3600)])
            ->where->in(DeliveryQueue::PK, [$delivery, $hidden]);
        $this->zdb->execute($update);
        $this->assertSame(2, $queue->countOverdue(Authentication::ACCESS_ADMIN));
        $this->assertSame(0, $queue->countOverdue(Authentication::ACCESS_STAFF));
        $test_response = $this->app->handle($this->createRequest('webhooks'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Staff level', $body);
        $this->assertStringNotContainsString('Admin level', $body);
        $this->assertStringNotContainsString('overdue', $body);

        //nor reachable
        $routes = [
            'editWebhook' => 'GET',
            'doEditWebhook' => 'POST',
            'webhookDeliveries' => 'GET',
            'regenerateWebhookSecret' => 'POST',
            'pingWebhook' => 'POST',
            'doRemoveWebhook' => 'POST',
            //identified by its delivery
            'retryWebhookDelivery' => 'POST',
        ];
        foreach ($routes as $route => $method) {
            $id = $route === 'retryWebhookDelivery' ? (string)$delivery : $admin_id;
            $request = $this->createRequest($route, ['id' => $id], $method)
                ->withParsedBody(['confirm' => '1', 'id' => $admin_id]);
            $test_response = $this->app->handle($request);
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('webhooks')]],
                $test_response->getHeaders(),
                $route
            );
            $this->expectFlashData(['error_detected' => ['This webhook does not exist.']]);
            $this->expectLogEntry(
                \Analog\Analog::WARNING,
                sprintf(
                    'User "%1$s" tried to reach webhook #%2$s, whose access level is higher than theirs.',
                    $mdata['login_adh'],
                    $admin_id
                )
            );
        }
        $this->assertSame('Admin level', $this->container->make(Webhook::class, ['args' => (int)$admin_id])->getName());

        //deliveries built for a higher level are not shown
        $test_response = $this->app->handle($this->createRequest('webhookDeliveries', ['id' => $staff_id]));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Staff visible note', $body);
        $this->assertStringNotContainsString('Admin only note', $body);

        //only levels up to their own are offered
        $test_response = $this->app->handle($this->createRequest('addWebhook'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('<option value="' . Authentication::ACCESS_STAFF . '"', $body);
        $this->assertStringNotContainsString('<option value="' . Authentication::ACCESS_ADMIN . '"', $body);

        //and a higher one is refused
        foreach (
            [
                $this->createRequest('doAddWebhook', [], 'POST'),
                $this->createRequest('doEditWebhook', ['id' => $staff_id], 'POST'),
            ] as $request
        ) {
            $this->app->handle($request->withParsedBody([
                'name' => 'Raised',
                'url' => 'https://attacker.example.com/hook',
                'events' => ['member.created'],
                'access_level' => (string)Authentication::ACCESS_ADMIN,
            ]));
            $this->expectFlashData(['error_detected' => ['A webhook access level cannot be higher than yours.']]);
        }
        $webhooks = (new \Galette\Repository\Webhooks($this->zdb))->getList();
        $this->assertCount(2, $webhooks);
        $this->assertSame(Authentication::ACCESS_STAFF, $this->container->make(Webhook::class, ['args' => (int)$staff_id])->getAccessLevel());

        //hidden webhooks may still send notifications
        $this->assertTrue($this->container->make(Webhook::class, ['args' => (int)$staff_id])->delete());
        $test_response = $this->app->handle($this->createRequest('webhooks'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Webhooks with an access level higher than yours are not listed.', $body);
        $this->assertStringNotContainsString('Nothing is sent to any external service.', $body);

        $this->resetStaffStatus($member, $member);
    }

    /**
     * Test mass changes are notified, though they disable events
     */
    public function testMassChanges(): void
    {
        $this->logSuperAdmin();
        $webhook = $this->createWebhook()->setEvents([
            WebhookEvent::MemberUpdated,
            WebhookEvent::ContributionCreated,
            WebhookEvent::ContributionUpdated,
        ]);
        $this->assertTrue($webhook->save());
        $member = $this->getMemberOne();

        $this->app->handle($this->createRequest('massstoremembers', [], 'POST')->withParsedBody([
            'confirm' => 1,
            'id' => [$member->id],
            'ville_adh' => 'Mass city',
        ]));
        $this->expectFlashData(['success_detected' => ['1 member has been changed successfully!']]);

        $this->app->handle($this->createRequest('doMassAddContributions', [], 'POST')->withParsedBody([
            'id' => [$member->id],
            'id_type_cotis' => 4,
            'montant_cotis' => 12,
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CHECK,
            'date_enreg' => date('Y-m-d'),
            'date_debut_cotis' => date('Y-m-d'),
        ]));
        $select = $this->zdb->select(\Galette\Entity\Contribution::TABLE);
        $select->columns([\Galette\Entity\Contribution::PK])->where([\Galette\Entity\Adherent::PK => $member->id]);
        $contribution_id = (int)$this->zdb->executeRow($select)->{\Galette\Entity\Contribution::PK};

        $this->app->handle($this->createRequest('massstorecontributions', [], 'POST')->withParsedBody([
            'confirm' => 1,
            'id' => [$contribution_id],
            'type_paiement_cotis' => \Galette\Entity\PaymentType::CASH,
        ]));
        $this->expectFlashData(['success_detected' => ['1 contribution has been changed successfully!']]);

        $select = $this->zdb->select(DeliveryQueue::TABLE);
        $select->columns(['event_type', 'payload'])->order(DeliveryQueue::PK);
        $deliveries = [];
        foreach ($this->zdb->execute($select) as $row) {
            $deliveries[] = [$row->event_type, json_decode($row->payload, associative: true)['data']['id']];
        }
        $this->assertSame(
            [
                ['member.updated', $member->id],
                ['contribution.created', $contribution_id],
                ['contribution.updated', $contribution_id],
            ],
            $deliveries
        );
    }

    /**
     * Test list page
     */
    public function testList(): void
    {
        $this->logSuperAdmin();
        $request = $this->createRequest('webhooks');

        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString('No webhook yet', (string)$test_response->getBody());
        $this->assertStringContainsString('Experimental feature. Be careful using it.', (string)$test_response->getBody());

        $webhook = $this->createWebhook();
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('https://n8n.example.com/webhook/galette', $body);
        $this->assertStringContainsString('member.created', $body);
        $this->assertStringContainsString(
            $this->routeparser->urlFor('editWebhook', ['id' => (string)$webhook->getId()]),
            $body
        );
        $this->assertStringContainsString('Never', $body);
        $this->assertStringNotContainsString('overdue', $body);

        //a delivery nothing has sent for a while
        $queue = new DeliveryQueue($this->zdb);
        $id = $queue->enqueue(
            $webhook,
            new Envelope(WebhookEvent::MemberCreated, ['id' => 1]),
            'msg_overdue'
        );
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update
            ->set(['next_attempt_at' => date('Y-m-d H:i:s', time() - 3600)])
            ->where([DeliveryQueue::PK => $id]);
        $this->zdb->execute($update);
        $this->assertSame(1, $queue->countOverdue(Authentication::ACCESS_ADMIN));
        $test_response = $this->app->handle($request);
        $this->expectOK($test_response);
        $this->assertStringContainsString('1 notification is overdue', (string)$test_response->getBody());
    }

    /**
     * Test add page and action
     */
    public function testAdd(): void
    {
        $this->logSuperAdmin();

        $test_response = $this->app->handle($this->createRequest('addWebhook'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('name="events[]"', $body);
        $this->assertStringContainsString('value="group.deleted"', $body);
        //secret is only shown once stored
        $this->assertStringNotContainsString('Signing secret', $body);

        $request = $this->createRequest('doAddWebhook', [], 'POST')->withParsedBody([
            'name' => 'Automation',
            'url' => 'http://localhost:5678/webhook/galette',
            'events' => ['member.created', 'group.created', 'unknown.event'],
            'access_level' => (string)Authentication::ACCESS_STAFF,
            'active' => '1',
        ]);
        $test_response = $this->app->handle($request);

        $webhooks = (new \Galette\Repository\Webhooks($this->zdb))->getList();
        $this->assertCount(1, $webhooks);
        $webhook = reset($webhooks);
        $this->assertSame('Automation', $webhook->getName());
        $this->assertSame([WebhookEvent::MemberCreated, WebhookEvent::GroupCreated], $webhook->getEvents());
        $this->assertSame(Authentication::ACCESS_STAFF, $webhook->getAccessLevel());
        $this->assertTrue($webhook->isActive());

        //redirected to edit page, for the secret to be copied
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editWebhook', ['id' => (string)$webhook->getId()])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'success_detected' => ['Webhook Automation has been stored.'],
            'warning_detected' => ['This webhook does not use https: data will be sent unencrypted.'],
        ]);

        $test_response = $this->app->handle(
            $this->createRequest('editWebhook', ['id' => (string)$webhook->getId()])
        );
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('Signing secret', $body);
        $this->assertStringContainsString($webhook->getSecret(), $body);
    }

    /**
     * Test invalid values are refused, and kept for the form
     */
    public function testAddInvalid(): void
    {
        $this->logSuperAdmin();

        $request = $this->createRequest('doAddWebhook', [], 'POST')->withParsedBody([
            'name' => 'Kept name',
            'url' => 'ftp://example.com',
            'access_level' => (string)Authentication::ACCESS_STAFF,
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('addWebhook')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'error_detected' => [
                'URL must be a valid http or https address, without credentials.',
                'Select at least one event.',
            ],
        ]);
        $this->assertSame([], (new \Galette\Repository\Webhooks($this->zdb))->getList());

        $test_response = $this->app->handle($this->createRequest('addWebhook'));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('value="Kept name"', $body);
        $this->assertStringContainsString('value="ftp://example.com"', $body);

        //values are only kept once
        $test_response = $this->app->handle($this->createRequest('addWebhook'));
        $this->assertStringNotContainsString('value="Kept name"', (string)$test_response->getBody());
        $this->expectOK($test_response);
    }

    /**
     * Test local and private targets are refused
     */
    public function testLocalTarget(): void
    {
        $this->logSuperAdmin();

        $request = $this->createRequest('doAddWebhook', [], 'POST')->withParsedBody([
            'name' => 'Metadata',
            'url' => 'http://169.254.169.254/latest/meta-data/',
            'events' => ['member.created'],
            'access_level' => (string)Authentication::ACCESS_STAFF,
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('addWebhook')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'error_detected' => [
                'URL must target a public address: local and private networks are not allowed.',
            ],
        ]);
        $this->assertSame([], (new \Galette\Repository\Webhooks($this->zdb))->getList());
        //kept values are not used here
        unset($this->session->webhook_form_new);

        //stored while local targets were allowed: it can still be disabled
        $webhook = $this->createWebhook()->setUrl('https://10.0.0.5/hook');
        $this->assertTrue($webhook->save());
        $id = (string)$webhook->getId();
        $values = [
            'name' => 'n8n',
            'url' => 'https://10.0.0.5/hook',
            'events' => ['member.created'],
            'access_level' => (string)Authentication::ACCESS_STAFF,
        ];
        $test_response = $this->app->handle(
            $this->createRequest('doEditWebhook', ['id' => $id], 'POST')->withParsedBody($values)
        );
        $this->assertSame(['Location' => [$this->routeparser->urlFor('webhooks')]], $test_response->getHeaders());
        $this->assertFalse($this->container->make(Webhook::class, ['args' => (int)$id])->isActive());
        $this->expectFlashData([
            'success_detected' => ['Webhook n8n has been stored.'],
        ]);

        //but not enabled again, nor sent elsewhere
        foreach (
            [
                ['active' => '1'] + $values,
                ['url' => 'https://10.0.0.6/hook'] + $values,
            ] as $posted
        ) {
            $test_response = $this->app->handle(
                $this->createRequest('doEditWebhook', ['id' => $id], 'POST')->withParsedBody($posted)
            );
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('editWebhook', ['id' => $id])]],
                $test_response->getHeaders()
            );
            $this->expectFlashData([
                'error_detected' => [
                    'URL must target a public address: local and private networks are not allowed.',
                ],
            ]);
            unset($this->session->{'webhook_form_' . $id});
        }
        $stored = $this->container->make(Webhook::class, ['args' => (int)$id]);
        $this->assertFalse($stored->isActive());
        $this->assertSame('https://10.0.0.5/hook', $stored->getUrl());
    }

    /**
     * Test edition
     */
    public function testEdit(): void
    {
        $this->logSuperAdmin();
        $webhook = $this->createWebhook();
        $id = (string)$webhook->getId();
        $secret = $webhook->getSecret();

        $request = $this->createRequest('doEditWebhook', ['id' => $id], 'POST')->withParsedBody([
            'name' => 'n8n renamed',
            'url' => 'https://n8n.example.com/webhook/other',
            'events' => ['contribution.created'],
            'access_level' => (string)Authentication::ACCESS_ADMIN,
            //unchecked: not posted
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('webhooks')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Webhook n8n renamed has been stored.']]);

        $webhook = $this->container->make(Webhook::class, ['args' => (int)$id]);
        $this->assertSame('n8n renamed', $webhook->getName());
        $this->assertSame([WebhookEvent::ContributionCreated], $webhook->getEvents());
        $this->assertSame(Authentication::ACCESS_ADMIN, $webhook->getAccessLevel());
        $this->assertFalse($webhook->isActive());
        $this->assertSame($secret, $webhook->getSecret());

        //new secret
        $test_response = $this->app->handle($this->createRequest('regenerateWebhookSecret', ['id' => $id], 'POST'));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editWebhook', ['id' => $id])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'success_detected' => ['A new secret has been generated, update it on the receiver side.'],
        ]);
        $this->assertNotSame($secret, $this->container->make(Webhook::class, ['args' => (int)$id])->getSecret());

        //unknown webhook
        $test_response = $this->app->handle($this->createRequest('editWebhook', ['id' => '999999']));
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('webhooks')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['error_detected' => ['This webhook does not exist.']]);
        $this->expectLogEntry(\Analog\Analog::ERROR, 'An error occurred loading Galette\Entity\Webhook #999999');
    }

    /**
     * Test values of a form that could not be stored only show up in their own webhook form
     */
    public function testKeptValuesBelongToTheirWebhook(): void
    {
        $this->logSuperAdmin();
        $first = (string)$this->createWebhook()->getId();
        $second = (string)$this->createWebhook()->getId();

        $request = $this->createRequest('doEditWebhook', ['id' => $first], 'POST')->withParsedBody([
            'name' => 'Kept for first',
            'url' => 'ftp://example.com/first',
            'events' => ['member.created'],
            'access_level' => (string)Authentication::ACCESS_STAFF,
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('editWebhook', ['id' => $first])]],
            $test_response->getHeaders()
        );
        $this->expectFlashData([
            'error_detected' => ['URL must be a valid http or https address, without credentials.'],
        ]);

        //another webhook form is not filled with them
        $test_response = $this->app->handle($this->createRequest('editWebhook', ['id' => $second]));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('Kept for first', (string)$test_response->getBody());

        //nor the add one
        $test_response = $this->app->handle($this->createRequest('addWebhook'));
        $this->expectOK($test_response);
        $this->assertStringNotContainsString('Kept for first', (string)$test_response->getBody());

        $test_response = $this->app->handle($this->createRequest('editWebhook', ['id' => $first]));
        $this->expectOK($test_response);
        $this->assertStringContainsString('value="Kept for first"', (string)$test_response->getBody());
    }

    /**
     * Test removal
     */
    public function testRemove(): void
    {
        $this->logSuperAdmin();
        $webhook = $this->createWebhook();
        $id = (string)$webhook->getId();

        $test_response = $this->app->handle($this->createRequest('removeWebhook', ['id' => $id]));
        $this->expectOK($test_response);
        $this->assertStringContainsString('Remove webhook n8n', (string)$test_response->getBody());

        $request = $this->createRequest('doRemoveWebhook', ['id' => $id], 'POST')->withParsedBody([
            'confirm' => '1',
            'id' => $id,
        ]);
        $test_response = $this->app->handle($request);
        $this->assertSame(
            ['Location' => [$this->routeparser->urlFor('webhooks')]],
            $test_response->getHeaders()
        );
        $this->expectFlashData(['success_detected' => ['Successfully deleted!']]);
        $this->assertSame([], (new \Galette\Repository\Webhooks($this->zdb))->getList());
    }

    /**
     * Use a dispatcher whose receiver answers queued responses
     *
     * Controllers are built once by the container: this must be done before any request.
     */
    private function mockReceiver(): MockHandler
    {
        $mock = new MockHandler();
        $this->container->set(
            Dispatcher::class,
            new Dispatcher(
                zdb: $this->zdb,
                clock: $this->container->get(ClockInterface::class),
                guard: self::getTargetGuard(),
                client: new Client(['handler' => HandlerStack::create($mock)])
            )
        );
        return $mock;
    }

    /**
     * Test neither test events nor retries are sent while webhooks are disabled
     */
    public function testDisabled(): void
    {
        $mock = $this->mockReceiver();
        $this->logSuperAdmin();
        $webhook = $this->createWebhook();
        $id = (string)$webhook->getId();
        $queue = new \Galette\Webhooks\DeliveryQueue($this->zdb);
        $delivery = $queue->enqueue(
            $webhook,
            new \Galette\Webhooks\Payload\Envelope(\Galette\Webhooks\WebhookEvent::GroupCreated, ['id' => 1]),
            \Galette\Webhooks\DeliveryQueue::generateMessageId()
        );
        $mock->append(new Response(200));
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: false));

        foreach (['pingWebhook' => $id, 'retryWebhookDelivery' => (string)$delivery] as $route => $route_id) {
            $test_response = $this->app->handle(
                $this->createRequest($route, ['id' => $route_id], method: 'POST')
            );
            $this->assertSame(
                ['Location' => [$this->routeparser->urlFor('webhookDeliveries', ['id' => $id])]],
                $test_response->getHeaders()
            );
            $this->expectFlashData(['warning_detected' => ['Webhooks are disabled, nothing has been sent.']]);
        }
        $this->assertCount(1, $mock);
        //the test event is not queued either
        $this->assertCount(1, $queue->getForWebhook((int)$webhook->getId(), $webhook->getAccessLevel()));

        //the page tells so, until they are enabled
        $warning = 'Webhooks are disabled on this instance';
        $body = (string)$this->app->handle($this->createRequest('webhooks'))->getBody();
        $this->assertStringContainsString($warning, $body);
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: true));
        $body = (string)$this->app->handle($this->createRequest('webhooks'))->getBody();
        $this->assertStringNotContainsString($warning, $body);
    }

    /**
     * Test deliveries page, test event and retries
     */
    public function testDeliveries(): void
    {
        $mock = $this->mockReceiver();
        $this->logSuperAdmin();
        $webhook = $this->createWebhook();
        $id = (string)$webhook->getId();
        $deliveries_url = $this->routeparser->urlFor('webhookDeliveries', ['id' => $id]);

        $test_response = $this->app->handle($this->createRequest('webhookDeliveries', ['id' => $id]));
        $this->expectOK($test_response);
        $this->assertStringContainsString('No delivery yet', (string)$test_response->getBody());

        //test event, answered
        $mock->append(new Response(202));
        $test_response = $this->app->handle($this->createRequest('pingWebhook', ['id' => $id], 'POST'));
        $this->assertSame(['Location' => [$deliveries_url]], $test_response->getHeaders());
        $this->expectFlashData(['success_detected' => ['Delivery succeeded, the receiver answered 202.']]);
        $this->assertCount(0, $mock);

        //a failed delivery, sent again
        $delivery = (new DeliveryQueue($this->zdb))->enqueue(
            $webhook,
            new Envelope(WebhookEvent::MemberCreated, ['id' => 1]),
            'msg_retry'
        );
        $mock->append(new Response(500, [], 'Down'));
        $test_response = $this->app->handle(
            $this->createRequest('retryWebhookDelivery', ['id' => (string)$delivery], 'POST')
        );
        $this->assertSame(['Location' => [$deliveries_url]], $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['Delivery failed: HTTP 500: Down']]);

        $test_response = $this->app->handle($this->createRequest('webhookDeliveries', ['id' => $id]));
        $this->expectOK($test_response);
        $body = (string)$test_response->getBody();
        $this->assertStringContainsString('webhook.ping', $body);
        $this->assertStringContainsString('msg_retry', $body);
        $this->assertStringContainsString('HTTP 500: Down', $body);
        $this->assertStringContainsString('Next attempt on', $body);
        $this->assertStringContainsString(
            $this->routeparser->urlFor('retryWebhookDelivery', ['id' => (string)$delivery]),
            $body
        );

        //receiver answer is shown as text, flash messages are not escaped
        $mock->append(new Response(500, [], '<script>alert("down")</script>'));
        $test_response = $this->app->handle($this->createRequest('pingWebhook', ['id' => $id], 'POST'));
        $this->assertSame(['Location' => [$deliveries_url]], $test_response->getHeaders());
        $this->expectFlashData([
            'error_detected' => ['Delivery failed: HTTP 500: &lt;script&gt;alert(&quot;down&quot;)&lt;/script&gt;']
        ]);

        //unknown delivery
        $test_response = $this->app->handle(
            $this->createRequest('retryWebhookDelivery', ['id' => '999999'], 'POST')
        );
        $this->assertSame(['Location' => [$this->routeparser->urlFor('webhooks')]], $test_response->getHeaders());
        $this->expectFlashData(['error_detected' => ['This webhook does not exist.']]);
    }
}
