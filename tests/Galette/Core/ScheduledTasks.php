<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\GaletteMail;
use Galette\Core\MailingQueue;
use Galette\Core\ScheduledTasks\MailingTask;
use Galette\Core\ScheduledTasks\RemindersTask;
use Galette\Core\ScheduledTasks\SendingHour;
use Galette\Core\ScheduledTasks\WebhooksTask;
use Galette\Entity\Reminder;
use Galette\Tests\Fixtures\RecordsMails;
use Galette\Tests\GaletteTestCase;
use Psr\Clock\ClockInterface;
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
    use RecordsMails;

    protected int $seed = 20261222081500;

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->zdb->execute($this->zdb->delete(MailingQueue::TABLE));
        $this->zdb->execute($this->zdb->delete(Reminder::TABLE));
        $this->cleanMembers();
        $this->preferences->pref_galette_url = '';
        $this->preferences->pref_reminders_hour = 8;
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

    /**
     * The cron command sends no membership reminder before the hour set in preferences
     */
    public function testRemindersHour(): void
    {
        $this->logSuperAdmin();
        $this->recordMails();
        $mail_method = $this->preferences->pref_mail_method;
        $this->preferences->pref_mail_method = GaletteMail::METHOD_PHPMAIL;
        $this->preferences->pref_galette_url = 'https://galette.example.org/';
        $this->assertSame(8, $this->preferences->pref_reminders_hour);

        $reminder = $this->container->make(Reminder::class);
        $reminder->type = Reminder::LATE;
        $reminder->dest = $this->getMemberOne();
        $queue = $this->container->make(MailingQueue::class);
        $this->assertSame(1, $queue->enqueueReminders([$reminder]));
        $remaining = fn(): int => (int)$queue->getStats(kind: MailingQueue::KIND_REMINDER)['remaining'];

        try {
            //first cron run after midnight
            $output = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
            $this->assertSame(Command::SUCCESS, $this->getRemindersTask('00:05')->run($output));
            $this->assertStringContainsString('not sent before 08:00', $output->fetch());

            $output = new BufferedOutput();
            $this->assertSame(Command::SUCCESS, $this->getRemindersTask('07:59')->run($output));
            $this->assertSame('', $output->fetch());
            $this->assertSame([], $this->getRecordedMails());
            $this->assertSame(1, $remaining());

            //a missing instance URL is reported whatever the hour
            $this->preferences->pref_galette_url = '';
            $output = new BufferedOutput();
            $this->assertSame(Command::FAILURE, $this->getRemindersTask('00:05')->run($output));
            $this->assertStringContainsString('instance URL', $output->fetch());
            $this->preferences->pref_galette_url = 'https://galette.example.org/';

            $output = new BufferedOutput();
            $this->assertSame(Command::SUCCESS, $this->getRemindersTask('08:00')->run($output), $output->fetch());
            $this->assertSame(0, $remaining());
            $mails = $this->getRecordedMails();
            $this->assertNotSame([], $mails);
            $this->assertSame([$this->getMemberOne()->getEmail()], $mails[0]['recipients']);

            //an earlier hour from preferences
            $this->assertSame(1, $queue->enqueueReminders([$reminder]));
            $this->preferences->pref_reminders_hour = 0;
            $this->assertSame(Command::SUCCESS, $this->getRemindersTask('00:05')->run(new BufferedOutput()));
            $this->assertSame(0, $remaining());

            //cron --now does not wait for the hour
            $this->preferences->pref_reminders_hour = 23;
            $this->assertSame(1, $queue->enqueueReminders([$reminder]));
            $task = $this->getRemindersTask('00:05', now: true);
            $this->assertSame(Command::SUCCESS, $task->run(new BufferedOutput()));
            $this->assertSame(0, $remaining());
        } finally {
            $this->preferences->pref_mail_method = $mail_method;
        }
    }

    /**
     * Get the reminders task, with a clock stopped at a time of today
     *
     * @param string $time Time, as HH:MM
     * @param bool   $now  Whatever the hour, as with cron --now
     */
    private function getRemindersTask(string $time, bool $now = false): RemindersTask
    {
        $clock = new readonly class (new \Safe\DateTimeImmutable('today ' . $time)) implements ClockInterface {
            /**
             * Constructor
             *
             * @param \DateTimeImmutable $now Stopped time
             */
            public function __construct(private \DateTimeImmutable $now)
            {
            }

            /**
             * Current point in time
             */
            public function now(): \DateTimeImmutable
            {
                return $this->now;
            }
        };
        $hour = new SendingHour($clock);
        if ($now) {
            $hour->ignore();
        }
        return $this->container->make(RemindersTask::class, ['sendingHour' => $hour]);
    }
}
