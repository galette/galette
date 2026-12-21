<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api;

use Galette\Tests\GaletteApiTestCase;

use function Safe\json_decode;
use function Safe\preg_match;

/**
 * API explorer tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Explorer extends GaletteApiTestCase
{
    protected int $seed = 20261217200000;

    /**
     * Explorer page is served without any token
     */
    public function testServed(): void
    {
        $this->buildApi();

        $response = $this->apiRequest('/explorer');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));

        $page = (string)$response->getBody();
        $this->assertStringContainsString('data-url="openapi.json"', $page);
        $this->assertStringContainsString('<script src="' . \Galette\Api\Actions\Explorer::SCRIPT . '">', $page);

        //nothing leaves the instance
        $this->assertSame(1, preg_match('/data-configuration="([^"]+)"/', $page, $matches));
        $this->assertArrayHasKey(1, $matches);
        $configuration = json_decode(html_entity_decode($matches[1]), associative: true);
        $this->assertFalse($configuration['telemetry']);
        $this->assertTrue($configuration['agent']['disabled']);
        $this->assertTrue($configuration['mcp']['disabled']);
        $this->assertTrue($configuration['hideClientButton']);
        $this->assertArrayNotHasKey('proxyUrl', $configuration);
    }

    /**
     * Explorer page is not served while the API is disabled
     */
    public function testDisabled(): void
    {
        $this->buildApi(setting: false);
        $this->assertProblem($this->apiRequest('/explorer'), 403);
    }
}
