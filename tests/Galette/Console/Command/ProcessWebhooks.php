<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\ProcessWebhooks as ProcessWebhooksCommand;
use Galette\Entity\Webhook;
use Galette\Tests\GaletteTestCase;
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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Webhooks processing command tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ProcessWebhooks extends GaletteTestCase
{
    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: true));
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
     * Run the command
     *
     * @param array<string, mixed> $input Command input
     */
    private function runCommand(array $input = []): CommandTester
    {
        $commandTester = new CommandTester(
            //built from the container, as the console application does, for its dependencies to be injected
            $this->container->make(ProcessWebhooksCommand::class, ['basepath' => GALETTE_ROOT])
        );
        $commandTester->execute($input);
        return $commandTester;
    }

    /**
     * Queue deliveries, and have their receiver answer given responses
     *
     * @param int             $count     Number of deliveries
     * @param array<Response> $responses Receiver answers
     */
    private function queue(int $count, array $responses): MockHandler
    {
        $webhook = $this->container->make(Webhook::class)
            ->setName('console')
            ->setUrl('https://example.com/hook')
            ->setEvents([WebhookEvent::GroupCreated]);
        $this->assertTrue($webhook->save());
        $queue = new DeliveryQueue($this->zdb);
        for ($id = 1; $id <= $count; ++$id) {
            $queue->enqueue(
                $webhook,
                new Envelope(WebhookEvent::GroupCreated, ['id' => $id]),
                DeliveryQueue::generateMessageId()
            );
        }

        $mock = new MockHandler($responses);
        $this->container->set(
            Dispatcher::class,
            new Dispatcher(
                zdb: $this->zdb,
                clock: $this->container->get(ClockInterface::class),
                guard: new TargetGuard(allow_local: false, resolver: fn(string $host): array => ['93.184.215.14']),
                client: new Client(['handler' => HandlerStack::create($mock)])
            )
        );
        return $mock;
    }

    /**
     * Test pending deliveries are sent
     */
    public function testProcess(): void
    {
        $mock = $this->queue(2, [new Response(200), new Response(500)]);

        $commandTester = $this->runCommand(['--limit' => 5]);
        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString(
            'Webhooks processed: 1 delivered, 1 to be retried, 0 failed.',
            $commandTester->getDisplay()
        );
        $this->assertCount(0, $mock);
    }

    /**
     * Test nothing is sent while webhooks are disabled
     */
    public function testDisabled(): void
    {
        $mock = $this->queue(1, [new Response(200)]);
        $this->assertTrue($this->preferences->updateWebhooksEnabled(enabled: false));
        $commandTester = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Webhooks are disabled', $commandTester->getDisplay());
        $this->assertCount(1, $mock);
    }

    /**
     * Test command fails when a delivery has been given up on
     */
    public function testProcessFailed(): void
    {
        $this->queue(1, [new Response(410)]);

        $commandTester = $this->runCommand();
        $this->assertSame(Command::FAILURE, $commandTester->getStatusCode());
        $this->assertStringContainsString(
            'Webhooks processed: 0 delivered, 0 to be retried, 1 failed.',
            $commandTester->getDisplay()
        );
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Webhook "console" has been disabled');
        $this->expectLogEntry(\Analog\Analog::WARNING, 'failed, attempt 1/6: HTTP 410: ');
    }

    /**
     * Test invalid limit
     */
    public function testInvalidLimit(): void
    {
        $commandTester = $this->runCommand(['--limit' => 0]);
        $this->assertSame(Command::INVALID, $commandTester->getStatusCode());
        $this->assertStringContainsString('Limit must be a positive number.', $commandTester->getDisplay());
    }
}
