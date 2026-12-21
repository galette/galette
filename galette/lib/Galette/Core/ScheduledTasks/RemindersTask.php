<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\ScheduledTasks;

use Galette\Core\MailingQueue;
use Galette\Core\ObjectFactory;
use Galette\Core\Preferences;
use Galette\Repository\Reminders;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Queue due membership reminders, and send them
 *
 * Nothing is sent before the hour set in preferences: the cron command runs
 * every few minutes, and members are not to be emailed right after midnight.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class RemindersTask implements ScheduledTaskInterface
{
    /**
     * Constructor
     *
     * @param ObjectFactory  $factory     Objects factory
     * @param Preferences    $preferences Preferences
     * @param ClockInterface $clock       Clock to read the hour from
     */
    public function __construct(
        private ObjectFactory $factory,
        private Preferences $preferences,
        private ClockInterface $clock
    ) {
    }

    /**
     * Name
     */
    public function getName(): string
    {
        return 'reminders';
    }

    /**
     * Description
     */
    public function getDescription(): string
    {
        return 'Send due membership reminders';
    }

    /**
     * Run the task
     *
     * @param OutputInterface $output Output
     */
    public function run(OutputInterface $output): int
    {
        $reminders = $this->factory->make(Reminders::class)->getList(nomail: false);
        $queue = $this->factory->make(MailingQueue::class, ['preferences' => $this->preferences]);
        if ($reminders === [] && $queue->getStats(kind: MailingQueue::KIND_REMINDER)['remaining'] === 0) {
            $output->writeln('No reminder is due.', OutputInterface::VERBOSITY_VERBOSE);
            return Command::SUCCESS;
        }

        //messages carry links back to the instance, there is no request to
        //guess its URL from
        if (empty($this->preferences->getConfigValue('pref_galette_url'))) {
            $output->writeln(
                'Reminders cannot be sent: set the instance URL from the advanced configuration,'
                . ' or define the "GALETTE_URI" constant.'
            );
            return Command::FAILURE;
        }

        $hour = (int)$this->preferences->pref_reminders_hour;
        if ((int)$this->clock->now()->format('G') < $hour) {
            $output->writeln(
                sprintf('Reminders are not sent before %02d:00.', $hour),
                OutputInterface::VERBOSITY_VERBOSE
            );
            return Command::SUCCESS;
        }

        $queue->enqueueReminders($reminders);
        //a reached rate limit is no failure: the rest goes on next runs
        $result = $queue->drain(kind: MailingQueue::KIND_REMINDER);
        $message = sprintf('Reminders processed: %1$d sent, %2$d failed.', $result['sent'], $result['failed']);
        if ($result['failed'] > 0) {
            $output->writeln($message);
            return Command::FAILURE;
        }
        $output->writeln($message, OutputInterface::VERBOSITY_VERBOSE);
        return Command::SUCCESS;
    }
}
