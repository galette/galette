<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Controllers;

use Galette\Tests\GaletteRoutingTestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;

use function Safe\json_decode;

/**
 * Mass changes results
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
#[AllowMockObjectsWithoutExpectations]
class MassChangesTest extends GaletteRoutingTestCase
{
    /**
     * Mass change storage routes
     *
     * @return array<string, array{string, string}>
     */
    public static function massChangesProvider(): array
    {
        return [
            'members' => ['massstoremembers', 'ville_adh'],
            'contributions' => ['massstorecontributions', 'info_cotis'],
        ];
    }

    /**
     * Post mass changes
     *
     * @param string              $route Mass change storage route
     * @param array<string,mixed> $post  Posted data
     * @param bool                $ajax  Whether request is an AJAX one
     */
    private function post(string $route, array $post, bool $ajax): ResponseInterface
    {
        $request = $this->createRequest($route, [], 'POST');
        $request = $request->withParsedBody($post);
        if ($ajax) {
            $request = $request->withHeader('X-Requested-With', 'XMLHttpRequest');
        }
        return $this->app->handle($request);
    }

    /**
     * Check the JSON result of an AJAX mass change
     *
     * @param ResponseInterface $response Response
     * @param bool              $success  Expected success
     */
    private function expectJsonResult(ResponseInterface $response, bool $success): void
    {
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['success' => $success], json_decode((string)$response->getBody(), associative: true));
    }

    /**
     * Test mass changes that are not confirmed
     *
     * @param string $route Mass change storage route
     * @param string $field A field that can be changed in mass
     */
    #[DataProvider('massChangesProvider')]
    public function testNotConfirmed(string $route, string $field): void
    {
        $this->logSuperAdmin();

        $response = $this->post($route, ['redirect_uri' => '/somewhere', $field => 'Value'], ajax: false);
        $this->assertSame(301, $response->getStatusCode());
        $this->assertSame(['/somewhere'], $response->getHeader('Location'));
        $this->expectFlashData(['error_detected' => ['Mass changes has not been confirmed!']]);

        $response = $this->post($route, [$field => 'Value'], ajax: true);
        $this->expectJsonResult($response, success: false);
        $this->expectFlashData(['error_detected' => ['Mass changes has not been confirmed!']]);
    }

    /**
     * Test mass changes without any field that can be changed
     *
     * @param string $route Mass change storage route
     * @param string $field A field that can be changed in mass
     */
    #[DataProvider('massChangesProvider')]
    public function testNothingToDo(string $route, string $field): void
    {
        $this->logSuperAdmin();

        $response = $this->post($route, ['confirm' => 1, 'id' => [1], 'unknown_field' => 'Value'], ajax: true);
        $this->expectJsonResult($response, success: false);
        $this->expectFlashData(['error_detected' => ['Nothing to do!']]);
        $this->expectLogEntry(\Analog\Analog::WARNING, 'Permission issue mass editing field unknown_field');
        $this->assertNotSame('unknown_field', $field);
    }

    /**
     * Test mass changes on no entry
     *
     * @param string $route Mass change storage route
     * @param string $field A field that can be changed in mass
     */
    #[DataProvider('massChangesProvider')]
    public function testNothingChanged(string $route, string $field): void
    {
        $this->logSuperAdmin();

        $response = $this->post($route, ['confirm' => 1, 'id' => [], $field => 'Value'], ajax: true);
        $this->expectJsonResult($response, success: false);
        $this->expectFlashData(['error_detected' => ['Something went wrong during mass edition!']]);
    }
}
