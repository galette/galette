<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Analog\Analog;
use Galette\Core\Db;
use Galette\Core\I18n;
use Galette\Core\Install;
use Galette\Core\InstallWizard;
use Galette\Core\Login;
use Galette\Tests\BaseGaletteTestCase;
use Galette\Util\Telemetry;

/**
 * Installation wizard tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 *
 * @phpstan-import-type State from InstallWizard
 */
class InstallWizardTest extends BaseGaletteTestCase
{
    private Install $install;
    private string $enable_file;
    /** @var State */
    private array $state = [];
    /** @var list<State> */
    private array $persisted = [];
    /** @var list<string> */
    private array $sent = [];

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->state = [];
        $this->persisted = [];
        $this->sent = [];
        $this->install = $this->getInstaller();
        $this->install->setMode(Install::INSTALL);
        $this->install->atGaletteInitStep();
        $this->enable_file = $this->install->getEnableInstallFilePath();
        \Safe\file_put_contents($this->enable_file, 'a code that is long enough');
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        if (file_exists($this->enable_file)) {
            \Safe\unlink($this->enable_file);
        }
        parent::tearDown();
    }

    /**
     * Get an installer that changes neither the configuration file nor the database
     *
     * @param ?string $error Why data cannot be initialized
     */
    private function getInstaller(?string $error = null): Install
    {
        $install = new class extends Install {
            public ?string $failure = null;

            /**
             * Leave the configuration file as it is
             */
            public function writeConfFile(): bool
            {
                return true;
            }

            /**
             * Leave data as they are
             *
             * @param I18n  $i18n  I18n
             * @param Db    $zdb   Database instance
             * @param Login $login Logged in instance
             */
            public function initObjects(I18n $i18n, Db $zdb, Login $login): bool
            {
                $this->proceedReport('Settings', res: true);
                if ($this->failure !== null) {
                    throw new \RuntimeException($this->failure);
                }
                return true;
            }
        };
        $install->failure = $error;
        return $install;
    }

    /**
     * Run a request, with the state kept from the previous one
     *
     * @param array<string, mixed> $post Posted data
     * @param bool                 $done Whether something is expected to be done
     */
    private function request(array $post = [], bool $done = false): InstallWizard
    {
        $telemetry = $this->createStub(Telemetry::class);
        $telemetry->method('send')->willReturnCallback(function (): void {
            $this->sent[] = 'telemetry';
        });
        $telemetry->method('disable')->willReturnCallback(function (): bool {
            $this->sent[] = 'refusal';
            return true;
        });
        $telemetry->method('isEnabled')->willReturn(true);
        $persist = function (array $state): void {
            $this->persisted[] = $state;
        };
        $wizard = new class (
            install: $this->install,
            i18n: $this->container->get(I18n::class),
            state: $this->state,
            persist: $persist
        ) extends InstallWizard {
            public ?Telemetry $telemetry = null;

            /**
             * Nothing is really sent
             */
            protected function getTelemetry(): Telemetry
            {
                return $this->telemetry ?? throw new \LogicException('No telemetry');
            }
        };
        $wizard->telemetry = $telemetry;
        $this->assertSame($done, $wizard->handle($post));
        $this->state = $wizard->getState();
        return $wizard;
    }

    /**
     * Data are initialized once, the installer is closed, and telemetry is only refused when asked for
     */
    public function testInstall(): void
    {
        $this->request(['install_adminlogin' => 'admin'], done: true);
        $this->assertTrue($this->install->isEndStep());
        $this->assertSame([[]], $this->persisted);
        $this->assertSame(['Settings'], array_column($this->state['report'] ?? [], 'message'));
        $this->assertFalse($this->state['enable_file_left'] ?? true);
        $this->assertFileDoesNotExist($this->enable_file);

        //loading the page again, or posting previous steps, does nothing
        foreach ([[], ['install_adminlogin' => 'admin'], ['install_retry' => '1']] as $post) {
            $this->request($post);
        }
        $this->assertCount(1, $this->persisted);
        $this->assertSame([], $this->sent);

        //nothing is sent from the installer anymore
        $wizard = $this->request(['send_telemetry' => '1']);
        $this->assertSame([], $this->sent);
        $this->assertTrue($wizard->isTelemetryPending());

        $this->request(['refuse_telemetry' => '1'], done: true);
        $this->assertSame(['refusal'], $this->sent);
        $this->assertTrue($this->state['telemetry_refused'] ?? false);
    }

    /**
     * A failure is told, and can be tried again
     */
    public function testFailureThenRetry(): void
    {
        $this->install = $this->getInstaller('Not this time');
        $this->install->setMode(Install::INSTALL);
        $this->install->atGaletteInitStep();

        $this->request(['install_adminlogin' => 'admin'], done: true);
        $this->expectLogEntry(Analog::ERROR, 'Unable to initialize Galette data');
        $this->assertTrue($this->install->isGaletteInitStep());
        $this->assertSame([true, false], array_column($this->state['report'] ?? [], 'res'));
        $this->assertSame(['Not this time'], array_column($this->state['report'] ?? [], 'debug'));
        $this->assertFileExists($this->enable_file);

        //nothing on its own, telemetry neither
        $this->request();
        $this->request(['send_telemetry' => '1']);
        $this->request(['refuse_telemetry' => '1']);
        $this->assertSame([], $this->sent);

        //administrator can be entered again
        $this->install->atPreviousStep();
        $this->assertTrue($this->install->isAdminStep());

        $this->install = $this->getInstaller();
        $this->install->setMode(Install::INSTALL);
        $this->install->atGaletteInitStep();
        $this->request(['install_retry' => '1'], done: true);
        $this->assertTrue($this->install->isEndStep());
        $this->assertSame([true], array_column($this->state['report'] ?? [], 'res'));
    }
}
