<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Console\Command;

use Galette\Console\Command\WebhooksSuspend as WebhooksSuspendCommand;
use Galette\Tests\GaletteTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * WebhooksSuspend command tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class WebhooksSuspend extends GaletteTestCase
{
    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->preferences->updateWebhooksSuspension(0);
        parent::tearDown();
    }

    /**
     * Run the command, and check it succeeds
     *
     * @param bool   $resume  Resume instead of suspending
     * @param string $display Text expected in its output
     */
    private function runCommand(bool $resume, string $display): void
    {
        $tester = new CommandTester(
            $this->container->make(WebhooksSuspendCommand::class, ['basepath' => GALETTE_ROOT])
        );
        $tester->execute($resume ? ['--resume' => true] : []);
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString($display, $tester->getDisplay());
        //stored, not only set on the instance at hand
        $this->preferences->load();
    }

    /**
     * Webhooks are suspended until they are resumed
     */
    public function testSuspendAndResume(): void
    {
        $this->runCommand(resume: true, display: 'are not suspended');

        $before = time();
        $this->runCommand(resume: false, display: 'Webhooks are suspended');
        $since = $this->preferences->pref_webhooks_suspended_since;
        $this->assertGreaterThanOrEqual($before, $since);

        $this->assertTrue($this->preferences->updateWebhooksSuspension($since - 60));
        $this->runCommand(resume: false, display: 'already suspended');
        $this->assertSame($since - 60, $this->preferences->pref_webhooks_suspended_since);

        $this->runCommand(resume: true, display: 'Webhooks are resumed');
        $this->assertSame(0, $this->preferences->pref_webhooks_suspended_since);

        $actions = [];
        foreach ($this->zdb->execute($this->zdb->select(\Galette\Core\History::TABLE)) as $entry) {
            $actions[] = $entry->action_log;
        }
        $this->assertContains('Webhooks suspended', $actions);
        $this->assertContains('Webhooks resumed', $actions);
    }
}
