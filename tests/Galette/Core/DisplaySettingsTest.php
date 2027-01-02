<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\DisplaySettings;
use Galette\Tests\BaseGaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Display settings tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class DisplaySettingsTest extends BaseGaletteTestCase
{
    /**
     * Cookies, and the attributes they give
     *
     * @return array<string, array{?string, array<string, string>}>
     */
    public static function cookiesProvider(): array
    {
        return [
            'no cookie' => [null, []],
            'empty' => ['', []],
            'everything' => [
                'text-size=130&motion=reduce&links=underline',
                ['data-text-size' => '130', 'data-motion' => 'reduce', 'data-links' => 'underline'],
            ],
            'one setting' => ['text-size=115', ['data-text-size' => '115']],
            'unknown values' => ['text-size=500&motion=1&links=underline', ['data-links' => 'underline']],
            'unknown setting' => ['onclick=reduce', []],
            'markup' => ['text-size=130"><script>&motion=reduce', ['data-motion' => 'reduce']],
            'arrays' => ['text-size[]=130&links=underline', ['data-links' => 'underline']],
            'not a query string' => ['{"text-size": 130}', []],
        ];
    }

    /**
     * Test attributes of the html element: only known values get there
     *
     * @param array<string, string> $attributes
     */
    #[DataProvider('cookiesProvider')]
    public function testAttributes(?string $cookie, array $attributes): void
    {
        $settings = new DisplaySettings($cookie);
        $this->assertSame($attributes, $settings->getAttributes());
        $this->assertSame($attributes['data-text-size'] ?? null, $settings->get('text-size'));
    }

    /**
     * Test settings of current request
     */
    public function testFromCookies(): void
    {
        $cookies = $_COOKIE;
        try {
            unset($_COOKIE[DisplaySettings::COOKIE]);
            $this->assertSame([], DisplaySettings::fromCookies()->getAttributes());

            $_COOKIE[DisplaySettings::COOKIE] = 'motion=reduce';
            $this->assertSame('reduce', DisplaySettings::fromCookies()->get('motion'));
            $this->assertNull(DisplaySettings::fromCookies()->get('links'));

            $_COOKIE[DisplaySettings::COOKIE] = ['motion=reduce'];
            $this->assertSame([], DisplaySettings::fromCookies()->getAttributes());
        } finally {
            $_COOKIE = $cookies;
        }
    }
}
