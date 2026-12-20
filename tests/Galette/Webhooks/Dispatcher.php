<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Webhooks;

use ArrayObject;
use Galette\Core\Authentication;
use Galette\Core\Db;
use Galette\Entity\Webhook;
use Galette\Tests\Fixtures\FailingDb;
use Galette\Tests\GaletteTestCase;
use Galette\Webhooks\DeliveryQueue;
use Galette\Webhooks\Payload\Envelope;
use Galette\Webhooks\Signer;
use Galette\Webhooks\TargetGuard;
use Galette\Webhooks\WebhookEvent;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\RequestInterface;
use Safe\DateTimeImmutable;

/**
 * Webhooks dispatcher tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Dispatcher extends GaletteTestCase
{
    private MockHandler $mock;
    /** @var ArrayObject<int, array<mixed>> */
    private ArrayObject $requests;
    /** @var ArrayObject<string, int> */
    private ArrayObject $time;
    private ClockInterface $clock;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: true));
        $this->mock = new MockHandler();
        $this->requests = new ArrayObject();
        $this->time = new ArrayObject(['now' => (new DateTimeImmutable('2026-10-04 12:00:00'))->getTimestamp()]);
        $time = $this->time;
        $this->clock = new readonly class ($time) implements ClockInterface {
            /**
             * Constructor
             *
             * @param ArrayObject<string, int> $time Shared current timestamp
             */
            public function __construct(private ArrayObject $time)
            {
            }

            /**
             * Current time
             */
            public function now(): \DateTimeImmutable
            {
                return (new DateTimeImmutable())->setTimestamp(
                    $this->time['now'] ?? throw new \LogicException('No current time set')
                );
            }
        };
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
     * Get dispatcher, with a mocked HTTP client
     *
     * @param ?Db  $zdb         Database, defaults to the test one
     * @param bool $allow_local Allow local and private targets
     */
    private function getDispatcher(?Db $zdb = null, bool $allow_local = false): \Galette\Webhooks\Dispatcher
    {
        $stack = HandlerStack::create($this->mock);
        //the same object, passed by reference: the property keeps its type
        $history = $this->requests;
        $stack->push(Middleware::history($history));
        return new \Galette\Webhooks\Dispatcher(
            zdb: $zdb ?? $this->zdb,
            clock: $this->clock,
            guard: new TargetGuard(
                allow_local: $allow_local,
                resolver: fn(string $host): array => $host === 'internal.example.com' ? ['10.0.0.5'] : ['93.184.215.14']
            ),
            client: new Client(['handler' => $stack])
        );
    }

    /**
     * Get test database, refusing updates containing a text
     *
     * @param string $text Text
     */
    private function getFailingDb(string $text): Db
    {
        $zdb = (new \ReflectionClass(FailingDb::class))->newInstanceWithoutConstructor();
        //same connection, to see the test transaction
        foreach ((new \ReflectionClass(Db::class))->getProperties() as $property) {
            if (!$property->isStatic() && $property->isInitialized($this->zdb)) {
                $property->setValue($zdb, $property->getValue($this->zdb));
            }
        }
        $zdb->refused = $text;
        return $zdb;
    }

    /**
     * Move clock forward
     *
     * @param int $seconds Seconds
     */
    private function wait(int $seconds): void
    {
        $this->time['now'] += $seconds;
    }

    /**
     * Create a webhook and queue a delivery for it
     *
     * @param bool $active Active webhook
     *
     * @return array{Webhook, int} Webhook and delivery identifier
     */
    private function queue(bool $active = true): array
    {
        $webhook = $this->container->make(Webhook::class)
            ->setName('receiver')
            ->setUrl('https://example.com/hook')
            ->setEvents([WebhookEvent::GroupCreated])
            ->setAccessLevel(Authentication::ACCESS_STAFF)
            ->setActive($active);
        $this->assertTrue($webhook->save());

        $envelope = new Envelope(WebhookEvent::GroupCreated, ['id' => 1, 'name' => 'A group']);
        $id = (new DeliveryQueue($this->zdb))->enqueue($webhook, $envelope, 'msg_test');
        //queued rows are due "now" by the system clock, which is ahead of the test one
        $this->setDelivery($id, ['next_attempt_at' => $this->clock->now()->format('Y-m-d H:i:s')]);
        return [$webhook, $id];
    }

    /**
     * Get delivery row
     *
     * @param int $id Delivery identifier
     *
     * @return ArrayObject<string, mixed>
     */
    private function getDelivery(int $id): ArrayObject
    {
        $select = $this->zdb->select(DeliveryQueue::TABLE);
        $select->where([DeliveryQueue::PK => $id]);
        return self::notNull($this->zdb->execute($select)->current());
    }

    /**
     * Change delivery values
     *
     * @param int                  $id     Delivery identifier
     * @param array<string, mixed> $values Values
     */
    private function setDelivery(int $id, array $values): void
    {
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update->set($values)->where([DeliveryQueue::PK => $id]);
        $this->zdb->execute($update);
    }

    /**
     * Test a successful delivery and its signed request
     */
    public function testDelivered(): void
    {
        [$webhook, $id] = $this->queue();
        $this->mock->append(new Response(204));

        $report = $this->getDispatcher()->process();
        $this->assertSame(1, $report->getDelivered());
        $this->assertSame(1, $report->getTotal());

        $this->assertCount(1, $this->requests);
        $request = self::notNull($this->requests[0])['request'];
        $this->assertInstanceOf(RequestInterface::class, $request);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('https://example.com/hook', (string)$request->getUri());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertStringStartsWith('Galette/', $request->getHeaderLine('User-Agent'));
        $this->assertSame('msg_test', $request->getHeaderLine('webhook-id'));
        $this->assertSame((string)$this->time['now'], $request->getHeaderLine('webhook-timestamp'));

        $body = (string)$request->getBody();
        $this->assertSame($this->getDelivery($id)->payload, $body);
        $this->assertStringStartsWith('{"type":"group.created","timestamp":', $body);
        $this->assertTrue(
            (new Signer($webhook->getSecret()))->verify(
                message_id: $request->getHeaderLine('webhook-id'),
                timestamp: $request->getHeaderLine('webhook-timestamp'),
                signatures: $request->getHeaderLine('webhook-signature'),
                payload: $body,
                now: $this->time['now']
            )
        );

        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_DELIVERED, (int)$row->status);
        $this->assertSame(1, (int)$row->attempts);
        $this->assertSame(204, (int)$row->response_code);
        $this->assertSame('2026-10-04 12:00:00', $row->delivered_at);
        $this->assertSame('2026-10-04 12:00:00', $row->last_attempt_at);
        $this->assertNull($row->next_attempt_at);

        //nothing left to send
        $this->assertSame(0, $this->getDispatcher()->process()->getTotal());
    }

    /**
     * Test failed attempts are retried with a growing delay, then given up
     */
    public function testRetries(): void
    {
        [, $id] = $this->queue();
        $dispatcher = $this->getDispatcher();

        for ($attempt = 1; $attempt < \Galette\Webhooks\Dispatcher::MAX_ATTEMPTS; ++$attempt) {
            $this->mock->append(new Response(500, [], 'Server is on fire'));
            $report = $dispatcher->process();
            $this->assertSame(1, $report->getRetried(), 'attempt ' . $attempt);

            $row = $this->getDelivery($id);
            $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$row->status);
            $this->assertSame($attempt, (int)$row->attempts);
            $this->assertSame(500, (int)$row->response_code);
            $this->assertSame('HTTP 500: Server is on fire', $row->last_error);
            $delay = \Galette\Webhooks\Dispatcher::BACKOFF[$attempt];
            $this->assertSame(
                $this->clock->now()->modify('+' . $delay . ' seconds')->format('Y-m-d H:i:s'),
                $row->next_attempt_at
            );

            //not due yet
            $this->assertSame(0, $dispatcher->process()->getTotal());
            $this->wait($delay);
        }

        $this->mock->append(new Response(503));
        $this->assertSame(1, $dispatcher->process()->getFailed());
        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_FAILED, (int)$row->status);
        $this->assertSame(\Galette\Webhooks\Dispatcher::MAX_ATTEMPTS, (int)$row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 6/6: HTTP 503: ', $id)
        );
    }

    /**
     * Test network errors are retried
     */
    public function testNetworkError(): void
    {
        [, $id] = $this->queue();
        $this->mock->append(
            new ConnectException('Connection refused', new Request('POST', 'https://example.com/hook'))
        );

        $this->assertSame(1, $this->getDispatcher()->process()->getRetried());
        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$row->status);
        $this->assertNull($row->response_code);
        $this->assertSame('Connection refused', $row->last_error);
    }

    /**
     * Test no delivery is started once time budget is spent
     */
    public function testTimeBudget(): void
    {
        $ids = [];
        for ($i = 0; $i < 3; ++$i) {
            [, $ids[]] = $this->queue();
        }
        $slow = function (): Response {
            $this->wait(6);
            return new Response(200);
        };
        $this->mock->append($slow, $slow, $slow, $slow);

        //second delivery starts after 6 seconds, third one would after 12
        $report = $this->getDispatcher()->process(time_budget: 10);
        $this->assertSame(2, $report->getDelivered());
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$this->getDelivery($ids[2])->status);

        [, $other] = $this->queue();
        $report = $this->getDispatcher()->processIds([$ids[2], $other], time_budget: 5);
        $this->assertSame(1, $report->getDelivered());
        $this->assertSame(DeliveryQueue::STATUS_DELIVERED, (int)$this->getDelivery($ids[2])->status);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$this->getDelivery($other)->status);
    }

    /**
     * Test an answer excerpt is always stored as valid UTF-8
     */
    public function testInvalidUtf8Excerpt(): void
    {
        [, $id] = $this->queue();
        //a multibyte character cut by the excerpt, then a latin1 answer
        $this->mock->append(new Response(500, [], str_repeat('é', 511) . 'aé'));
        $this->mock->append(new Response(500, [], "Erreur \xE9tendue"));
        $dispatcher = $this->getDispatcher();

        $this->assertSame(1, $dispatcher->process()->getRetried());
        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$row->status);
        $this->assertTrue(mb_check_encoding($row->last_error, 'UTF-8'));
        $this->assertSame('HTTP 500: ' . str_repeat('é', 511) . 'a?', $row->last_error);

        $this->wait(\Galette\Webhooks\Dispatcher::BACKOFF[1]);
        $this->assertSame(1, $dispatcher->process()->getRetried());
        $row = $this->getDelivery($id);
        $this->assertSame(2, (int)$row->attempts);
        $this->assertSame('HTTP 500: Erreur ?tendue', $row->last_error);
    }

    /**
     * Test an unexpected error does not leave a delivery claimed
     */
    public function testUnexpectedError(): void
    {
        [, $id] = $this->queue();
        $body = FnStream::decorate(Utils::streamFor(''), [
            'read' => fn(int $length): string => throw new \RuntimeException('Broken stream'),
        ]);
        $this->mock->append(new Response(500, [], $body));

        $this->assertSame(1, $this->getDispatcher()->process()->getRetried());
        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$row->status);
        $this->assertSame(1, (int)$row->attempts);
        $this->assertNull($row->claimed_at);
        $this->assertSame('Unexpected error: Broken stream', $row->last_error);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            sprintf('Webhook delivery #%1$d cannot be sent | Broken stream', $id)
        );
    }

    /**
     * Test a delivery whose failure cannot be stored is reported as given up
     */
    public function testUnexpectedErrorNotStored(): void
    {
        [, $id] = $this->queue();
        $body = FnStream::decorate(Utils::streamFor(''), [
            'read' => fn(int $length): string => throw new \RuntimeException('Broken stream'),
        ]);
        $this->mock->append(new Response(500, [], $body));

        //outcome of a previous sending, as a delivered one sent again
        $update = $this->zdb->update(DeliveryQueue::TABLE);
        $update
            ->set(['delivered_at' => date('Y-m-d H:i:s'), 'response_code' => 200])
            ->where([DeliveryQueue::PK => $id]);
        $this->zdb->execute($update);

        $report = $this->getDispatcher($this->getFailingDb('Unexpected error: Broken stream'))->process();

        $this->assertSame(1, $report->getFailed());
        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_FAILED, (int)$row->status);
        $this->assertNull($row->claimed_at);
        $this->assertNull($row->delivered_at);
        $this->assertNull($row->response_code);
        $this->assertSame('Unexpected error, details are in Galette logs.', $row->last_error);
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            sprintf('Webhook delivery #%1$d cannot be sent | Broken stream', $id)
        );
        $this->expectLogEntry(
            \Analog\Analog::ERROR,
            sprintf('Webhook delivery #%1$d failure cannot be stored | Database unavailable', $id)
        );
    }

    /**
     * Test nothing is sent to a host that resolves to a private address
     */
    public function testForbiddenTarget(): void
    {
        [$webhook, $id] = $this->queue();
        //stored when it resolved elsewhere
        $update = $this->zdb->update(Webhook::TABLE);
        $update->set(['url' => 'https://internal.example.com/hook'])->where([Webhook::PK => $webhook->getId()]);
        $this->zdb->execute($update);

        $this->assertSame(1, $this->getDispatcher()->process()->getRetried());
        $this->assertCount(0, $this->requests);
        $this->assertSame(
            'internal.example.com resolves to a local or private address.',
            $this->getDelivery($id)->last_error
        );
    }

    /**
     * Test delivery connects to the checked addresses
     */
    public function testPinnedAddresses(): void
    {
        $this->queue();
        $this->mock->append(new Response(204));
        $this->getDispatcher()->process();

        $this->assertCount(1, $this->requests);
        $curl = self::notNull($this->requests[0])['options']['curl'];
        $this->assertSame(['example.com:443:93.184.215.14'], $curl[CURLOPT_RESOLVE]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $curl[CURLOPT_PROTOCOLS]);
        //no proxy, it would resolve host itself
        $this->assertSame('', $curl[CURLOPT_PROXY]);
        //answer is not buffered whatever its size
        $this->assertInstanceOf(\Galette\Webhooks\ExcerptSink::class, self::notNull($this->requests[0])['options']['sink']);

        //proxies are kept when local targets are allowed
        $this->queue();
        $this->mock->append(new Response(204));
        $this->getDispatcher(allow_local: true)->process();
        $this->assertCount(2, $this->requests);
        $curl = self::notNull($this->requests[1])['options']['curl'];
        $this->assertArrayNotHasKey(CURLOPT_RESOLVE, $curl);
        $this->assertArrayNotHasKey(CURLOPT_PROXY, $curl);
    }

    /**
     * Test a 410 answer disables webhook
     */
    public function testGone(): void
    {
        [$webhook, $id] = $this->queue();
        $this->mock->append(new Response(410));

        $this->assertSame(1, $this->getDispatcher()->process()->getFailed());
        $this->assertSame(DeliveryQueue::STATUS_FAILED, (int)$this->getDelivery($id)->status);
        $this->assertFalse($this->container->make(Webhook::class, ['args' => $webhook->getId()])->isActive());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Webhook "receiver" has been disabled, its receiver answered 410 Gone.'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 1/6: HTTP 410: ', $id)
        );
    }

    /**
     * Test a 410 answer keeps a receiver changed while sending
     */
    public function testGoneAfterChange(): void
    {
        [$webhook, $id] = $this->queue();
        $this->mock->append(function () use ($webhook): Response {
            $this->container->make(Webhook::class, ['args' => $webhook->getId()])->setUrl('https://example.org/new-hook')->save();
            return new Response(410);
        });

        $this->assertSame(1, $this->getDispatcher()->process()->getFailed());
        $this->assertSame(DeliveryQueue::STATUS_FAILED, (int)$this->getDelivery($id)->status);
        $reloaded = $this->container->make(Webhook::class, ['args' => $webhook->getId()]);
        $this->assertTrue($reloaded->isActive());
        $this->assertSame('https://example.org/new-hook', $reloaded->getUrl());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 1/6: HTTP 410: ', $id)
        );
    }

    /**
     * Test a 410 answer keeps a receiver whose URL case only changed while sending
     */
    public function testGoneAfterCaseChange(): void
    {
        [$webhook, $id] = $this->queue();
        $this->mock->append(function () use ($webhook): Response {
            $this->container->make(Webhook::class, ['args' => $webhook->getId()])->setUrl('https://example.com/Hook')->save();
            return new Response(410);
        });

        $this->assertSame(1, $this->getDispatcher()->process()->getFailed());
        $reloaded = $this->container->make(Webhook::class, ['args' => $webhook->getId()]);
        $this->assertTrue($reloaded->isActive());
        $this->assertSame('https://example.com/Hook', $reloaded->getUrl());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 1/6: HTTP 410: ', $id)
        );
    }

    /**
     * Test a 410 answer stops the batch for that webhook
     */
    public function testGoneStopsBatch(): void
    {
        [$webhook, $first] = $this->queue();
        $envelope = new Envelope(WebhookEvent::GroupCreated, ['id' => 2, 'name' => 'Another group']);
        $second = (new DeliveryQueue($this->zdb))->enqueue($webhook, $envelope, 'msg_test_2');
        $this->setDelivery($second, ['next_attempt_at' => $this->clock->now()->format('Y-m-d H:i:s')]);
        $this->mock->append(new Response(410), new Response(204));

        $report = $this->getDispatcher()->process();
        $this->assertSame(1, $report->getTotal());
        $this->assertCount(1, $this->requests);
        $this->assertSame(DeliveryQueue::STATUS_FAILED, (int)$this->getDelivery($first)->status);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$this->getDelivery($second)->status);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            'Webhook "receiver" has been disabled, its receiver answered 410 Gone.'
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 1/6: HTTP 410: ', $first)
        );
    }

    /**
     * Test an attempt does not overwrite the one of a worker that took over
     */
    public function testLostClaim(): void
    {
        [, $id] = $this->queue();
        $other_claim = $this->clock->now()->modify('+11 minutes')->format('Y-m-d H:i:s');
        $this->mock->append(function () use ($id, $other_claim): Response {
            //this worker stalled: its claim has been released, and taken by another one
            $this->setDelivery($id, ['claimed_at' => $other_claim]);
            return new Response(503);
        });

        $this->assertSame(0, $this->getDispatcher()->process()->getTotal());
        $row = $this->getDelivery($id);
        $this->assertSame(DeliveryQueue::STATUS_SENDING, (int)$row->status);
        $this->assertSame($other_claim, $row->claimed_at);
        $this->assertSame(0, (int)$row->attempts);
        $this->assertNull($row->last_error);
    }

    /**
     * Test nothing built for a higher access level than the current one is sent
     */
    public function testLoweredAccessLevel(): void
    {
        [$webhook, $id] = $this->queue();
        //built while the webhook was at administrator level
        $this->setDelivery($id, ['access_level' => Authentication::ACCESS_ADMIN]);

        $this->assertSame(1, $this->getDispatcher()->process()->getFailed());
        $this->assertCount(0, $this->requests);
        $error = 'Webhook access level has been lowered since this notification was queued.';
        $this->assertSame($error, $this->getDelivery($id)->last_error);

        //not even when sent again by hand
        $result = $this->getDispatcher()->sendNow($id);
        $this->assertNotNull($result);
        $this->assertFalse($result->isSuccess());
        $this->assertCount(0, $this->requests);

        //sent again once the level is back
        $webhook->setAccessLevel(Authentication::ACCESS_ADMIN);
        $this->assertTrue($webhook->save());
        $this->mock->append(new Response(204));
        $this->assertTrue($this->getDispatcher()->sendNow($id)?->isSuccess());
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 1/6: %2$s', $id, $error)
        );
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 2/6: %2$s', $id, $error)
        );
    }

    /**
     * Test only due deliveries are sent
     */
    public function testNotDue(): void
    {
        [, $id] = $this->queue();
        //sent and scheduled again by another worker after it has been selected
        $this->setDelivery($id, ['next_attempt_at' => $this->clock->now()->modify('+5 minutes')->format('Y-m-d H:i:s')]);

        $this->assertSame(0, $this->getDispatcher()->processIds([$id])->getTotal());
        $this->assertCount(0, $this->requests);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$this->getDelivery($id)->status);
    }

    /**
     * Test deliveries of inactive webhooks wait
     */
    public function testInactive(): void
    {
        [$webhook, $id] = $this->queue(active: false);
        $this->assertSame(0, $this->getDispatcher()->process()->getTotal());
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$this->getDelivery($id)->status);

        //sent once webhook is enabled again
        $webhook->setActive(active: true)->save();
        $this->mock->append(new Response(200));
        $this->assertSame(1, $this->getDispatcher()->process()->getDelivered());
    }

    /**
     * Test claims of a worker that died are released
     */
    public function testStaleClaim(): void
    {
        [, $id] = $this->queue();
        $this->setDelivery($id, [
            'status' => DeliveryQueue::STATUS_SENDING,
            'claimed_at' => $this->clock->now()->modify('-5 minutes')->format('Y-m-d H:i:s'),
        ]);

        //claim is still honoured
        $this->assertSame(0, $this->getDispatcher()->process()->getTotal());

        $this->wait(6 * 60);
        $this->mock->append(new Response(200));
        $this->assertSame(1, $this->getDispatcher()->process()->getDelivered());
    }

    /**
     * Test end of request dispatch releases claims of a worker that died
     *
     * Released deliveries are not sent, but they can be retried.
     */
    public function testStaleClaimAfterIds(): void
    {
        [, $stale] = $this->queue();
        [, $sent] = $this->queue();
        $this->setDelivery($stale, [
            'status' => DeliveryQueue::STATUS_SENDING,
            'claimed_at' => $this->clock->now()->modify('-11 minutes')->format('Y-m-d H:i:s'),
        ]);
        $this->mock->append(new Response(204));

        $this->assertSame(1, $this->getDispatcher()->processIds([$sent])->getDelivered());
        $this->assertCount(1, $this->requests);
        $row = $this->getDelivery($stale);
        $this->assertSame(DeliveryQueue::STATUS_PENDING, (int)$row->status);
        $this->assertNull($row->claimed_at);
    }

    /**
     * Test old deliveries are purged
     */
    public function testPurge(): void
    {
        [, $old] = $this->queue();
        [, $recent] = $this->queue();
        [, $pending] = $this->queue();
        [, $late] = $this->queue();
        $long_ago = $this->clock->now()->modify('-40 days')->format('Y-m-d H:i:s');
        $this->setDelivery($old, [
            'status' => DeliveryQueue::STATUS_DELIVERED,
            'creation_date' => $long_ago,
            'last_attempt_at' => $this->clock->now()->modify('-31 days')->format('Y-m-d H:i:s'),
        ]);
        //retention is measured from the last attempt, not from the creation
        $this->setDelivery($recent, [
            'status' => DeliveryQueue::STATUS_FAILED,
            'creation_date' => $long_ago,
            'last_attempt_at' => $this->clock->now()->modify('-29 days')->format('Y-m-d H:i:s'),
        ]);
        //pending deliveries are never purged
        $this->setDelivery($pending, [
            'next_attempt_at' => $this->clock->now()->modify('+1 day')->format('Y-m-d H:i:s'),
            'creation_date' => $long_ago,
        ]);
        //queued long ago, for a webhook disabled meanwhile: kept once sent
        $this->setDelivery($late, ['creation_date' => $long_ago]);
        $this->mock->append(new Response(204));

        $this->assertSame(1, $this->getDispatcher()->process()->getDelivered());
        $this->assertSame([$recent, $pending, $late], $this->getDeliveryIds());
    }

    /**
     * Test end of request dispatch purges as well
     *
     * It is the only one of instances without PHP-FPM nor cron.
     */
    public function testPurgeAfterIds(): void
    {
        [, $old] = $this->queue();
        [, $sent] = $this->queue();
        $this->setDelivery($old, [
            'status' => DeliveryQueue::STATUS_DELIVERED,
            'last_attempt_at' => $this->clock->now()->modify('-31 days')->format('Y-m-d H:i:s'),
        ]);
        $this->mock->append(new Response(204));

        $this->assertSame(1, $this->getDispatcher()->processIds([$sent])->getDelivered());
        $this->assertSame([$sent], $this->getDeliveryIds());
    }

    /**
     * Get stored deliveries identifiers
     *
     * @return array<int>
     */
    private function getDeliveryIds(): array
    {
        $select = $this->zdb->select(DeliveryQueue::TABLE);
        $select->columns([DeliveryQueue::PK])->order(DeliveryQueue::PK);
        $ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row->{DeliveryQueue::PK};
        }
        return $ids;
    }

    /**
     * Test nothing is sent while webhooks are disabled, and nothing is lost
     */
    public function testDisabled(): void
    {
        [, $id] = $this->queue();
        $before = $this->getDelivery($id)->getArrayCopy();

        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: false));
        $dispatcher = $this->getDispatcher();
        $this->assertFalse($dispatcher->isEnabled());
        $this->assertSame(0, $dispatcher->process()->getTotal());
        $this->assertSame(0, $dispatcher->processIds([$id])->getTotal());
        $this->assertNull($dispatcher->sendNow($id));
        $this->assertCount(0, $this->requests);
        $this->assertSame($before, $this->getDelivery($id)->getArrayCopy());

        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: true));
        $this->assertTrue($dispatcher->isEnabled());
        $this->mock->append(new Response(204));
        $this->assertSame(1, $dispatcher->process()->getDelivered());
    }

    /**
     * Test sending a delivery right away
     */
    public function testSendNow(): void
    {
        [, $id] = $this->queue();
        $this->setDelivery($id, [
            'status' => DeliveryQueue::STATUS_FAILED,
            'attempts' => 6,
            'next_attempt_at' => null,
        ]);

        $this->mock->append(new Response(200));
        $result = $this->getDispatcher()->sendNow($id);
        $this->assertNotNull($result);
        $this->assertTrue($result->isSuccess());
        $this->assertSame(200, $result->status_code);
        $this->assertSame(7, (int)$this->getDelivery($id)->attempts);

        $this->assertNotNull($this->getDelivery($id)->delivered_at);

        //a delivered one sent again that fails is no longer delivered
        $this->mock->append(new Response(500));
        $result = $this->getDispatcher()->sendNow($id);
        $this->assertNotNull($result);
        $this->assertFalse($result->isSuccess());
        $this->assertNull($this->getDelivery($id)->delivered_at);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            sprintf('Webhook delivery #%1$d (group.created) failed, attempt 8/6: HTTP 500: ', $id)
        );

        //a delivery being sent by another worker is left alone
        $this->setDelivery($id, ['status' => DeliveryQueue::STATUS_SENDING]);
        $this->assertNull($this->getDispatcher()->sendNow($id));
    }

    /**
     * Test deliveries summaries
     */
    public function testSummaries(): void
    {
        [$webhook, $delivered] = $this->queue();
        $queue = new DeliveryQueue($this->zdb);
        $envelope = new Envelope(WebhookEvent::GroupCreated, ['id' => 2]);
        $failed = $queue->enqueue($webhook, $envelope, 'msg_failed');
        $pending = $queue->enqueue($webhook, $envelope, 'msg_pending');
        $this->setDelivery($delivered, [
            'status' => DeliveryQueue::STATUS_DELIVERED,
            'delivered_at' => '2026-10-04 12:00:00',
            'response_code' => 200,
        ]);
        $this->setDelivery($failed, ['status' => DeliveryQueue::STATUS_FAILED, 'response_code' => 500]);

        $summaries = $queue->getSummaries();
        $this->assertSame([$webhook->getId()], array_keys($summaries));
        $summary = $summaries[$webhook->getId()];
        $this->assertSame(1, $summary['pending']);
        $this->assertSame(1, $summary['failed']);
        //last one is the pending delivery
        $this->assertSame(DeliveryQueue::STATUS_PENDING, $summary['last_status']);
        $this->assertNull($summary['last_code']);
        $this->assertNotNull($summary['last_date']);
        $this->assertGreaterThan($failed, $pending);
    }
}
