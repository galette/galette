<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\MailingQueue;
use Galette\Core\ScheduledTasks\MailingTask;
use Galette\Core\ScheduledTasks\RemindersTask;
use Galette\Core\ScheduledTasks\WebhooksTask;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Scheduled tasks of Galette tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ScheduledTasks extends GaletteTestCase
{
    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->zdb->execute($this->zdb->delete(MailingQueue::TABLE));
        $this->preferences->pref_galette_url = '';
        parent::tearDown();
    }

    /**
     * Queue a pending message
     *
     * @param int $kind One of MailingQueue::KIND_* constants
     */
    private function queue(int $kind): void
    {
        $insert = $this->zdb->insert(MailingQueue::TABLE);
        $insert->values([
            'kind' => $kind,
            'reminder_type' => $kind === MailingQueue::KIND_REMINDER ? 1 : null,
            'recipient_email' => 'someone@example.com',
            'recipient_name' => 'Someone',
            'status' => MailingQueue::STATUS_PENDING,
            'attempts' => 0,
            'scheduled_at' => date('Y-m-d H:i:s'),
        ]);
        $this->zdb->execute($insert);
    }

    /**
     * Nothing to do is no failure, and says nothing unless verbose
     */
    public function testNothingToDo(): void
    {
        $this->preferences->pref_galette_url = '';
        foreach ([RemindersTask::class, MailingTask::class, WebhooksTask::class] as $class) {
            $task = $this->container->make($class);

            $output = new BufferedOutput();
            $this->assertSame(Command::SUCCESS, $task->run($output), $class);
            $this->assertSame('', $output->fetch(), $class);

            $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
            $this->assertSame(Command::SUCCESS, $task->run($output), $class);
            $this->assertNotSame('', $output->fetch(), $class);
        }
    }

    /**
     * Messages are not sent without the instance URL their links need
     */
    public function testNeedsUrl(): void
    {
        $this->preferences->pref_galette_url = '';

        $this->queue(MailingQueue::KIND_MAILING);
        $output = new BufferedOutput();
        $this->assertSame(Command::FAILURE, $this->container->make(MailingTask::class)->run($output));
        $this->assertStringContainsString('instance URL', $output->fetch());

        $this->queue(MailingQueue::KIND_REMINDER);
        $output = new BufferedOutput();
        $this->assertSame(Command::FAILURE, $this->container->make(RemindersTask::class)->run($output));
        $this->assertStringContainsString('instance URL', $output->fetch());

        //nothing has been sent
        $this->assertSame(2, $this->container->make(MailingQueue::class)->getStats()['remaining']);
    }
}
