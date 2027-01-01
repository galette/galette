<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Middleware;

use Analog\Analog;
use Galette\Core\Preferences;
use Galette\Middleware\Telemetry;
use Galette\Tests\GaletteTestCase;
use Galette\Util\Telemetry as TelemetryData;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use function Safe\json_decode;
use function Safe\touch;
use function Safe\unlink;

/**
 * Telemetry middleware tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TelemetryTest extends GaletteTestCase
{
    private const string CACHE_FILE = GALETTE_CACHE_DIR . 'telemetry.cache';

    /** @var list<string> */
    private array $sent = [];
    /** Answer of the telemetry server, an exception when it cannot be reached */
    private string|\Throwable $answer = '{"message": "OK"}';
    private TelemetryData $telemetry;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->sent = [];
        $this->answer = '{"message": "OK"}';
        $this->removeCacheFile();

        $this->telemetry = new class (
            zdb: $this->zdb,
            prefs: $this->preferences,
            plugins: $this->plugins,
            test: $this
        ) extends TelemetryData {
            /**
             * @param \Galette\Core\Db      $zdb     Database instance
             * @param Preferences           $prefs   Preferences instance
             * @param \Galette\Core\Plugins $plugins Plugins instance
             * @param TelemetryTest         $test    Test case, that plays the telemetry server
             */
            public function __construct(
                \Galette\Core\Db $zdb,
                Preferences $prefs,
                \Galette\Core\Plugins $plugins,
                private readonly TelemetryTest $test
            ) {
                parent::__construct($zdb, $prefs, $plugins);
            }

            /**
             * Nothing is really sent
             *
             * @param string $infos Data to send, as JSON
             */
            protected function requestSending(string $infos): string
            {
                return $this->test->receive($infos);
            }
        };
    }

    /**
     * Tear down tests
     */
    public function tearDown(): void
    {
        $this->removeCacheFile();
        parent::tearDown();
    }

    /**
     * Remove the file that records the last attempt
     */
    private function removeCacheFile(): void
    {
        if (file_exists(self::CACHE_FILE)) {
            unlink(self::CACHE_FILE);
        }
    }

    /**
     * Play the telemetry server
     *
     * @param string $infos Received data, as JSON
     */
    public function receive(string $infos): string
    {
        $this->sent[] = json_decode($infos, associative: true)['data']['galette']['trigger'];
        if ($this->answer instanceof \Throwable) {
            throw $this->answer;
        }
        return $this->answer;
    }

    /**
     * Serve a page
     */
    private function request(): void
    {
        $handler = new class implements RequestHandlerInterface {
            /**
             * Handle request
             *
             * @param ServerRequestInterface $request PSR7 request
             */
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://galette.example.org/');
        $response = (new Telemetry($this->telemetry))($request, $handler);
        $this->assertSame(200, $response->getStatusCode());
        $this->preferences->load();
    }

    /**
     * Set a stored date, relative to now
     *
     * @param string $name Preference name
     * @param string $date Date, relative to now
     */
    private function setDate(string $name, string $date): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update
            ->set(['val_pref' => (new \Safe\DateTime($date))->format('Y-m-d H:i:s')])
            ->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
        $this->preferences->load();
    }

    /**
     * Telemetry is sent from the first page served, then every week
     */
    public function testSentOnItsOwn(): void
    {
        $this->assertFileDoesNotExist(self::CACHE_FILE);

        //first page served once installed or updated
        $this->request();
        $this->assertSame([TelemetryData::TRIGGER_AUTO], $this->sent);
        $this->assertTrue($this->telemetry->isSent());
        $this->assertFileExists(self::CACHE_FILE);

        //not again until next week
        $this->request();
        $this->assertCount(1, $this->sent);

        $this->setDate('pref_telemetry_date', '-8 days');
        touch(self::CACHE_FILE, time() - 8 * 86400);
        $this->request();
        $this->assertCount(2, $this->sent);
        $this->assertStringStartsWith(date('Y-m-d'), $this->preferences->pref_telemetry_date);
    }

    /**
     * A sending that fails is not tried again on each page
     */
    public function testOneAttemptAWeek(): void
    {
        $this->answer = new \RuntimeException('Telemetry server cannot be reached');

        $this->request();
        $this->expectLogEntry(Analog::INFO, 'Unable to send telemetry data');
        $this->assertCount(1, $this->sent);
        $this->assertFalse($this->telemetry->isSent());

        $this->request();
        $this->assertCount(1, $this->sent);

        //tried again a week later
        touch(self::CACHE_FILE, time() - 8 * 86400);
        $this->answer = '{"message": "OK"}';
        $this->request();
        $this->assertCount(2, $this->sent);
        $this->assertTrue($this->telemetry->isSent());
    }

    /**
     * Nothing is sent once telemetry has been refused
     */
    public function testRefused(): void
    {
        $this->assertTrue($this->telemetry->disable());
        $this->request();

        //refused after it has been sent
        $this->setDate('pref_telemetry_date', '-8 days');
        $this->request();
        $this->assertSame([], $this->sent);
        $this->assertFileDoesNotExist(self::CACHE_FILE);
    }
}
