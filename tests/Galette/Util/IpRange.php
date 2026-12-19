<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Util;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * IP ranges tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class IpRange extends TestCase
{
    /**
     * Ranges provider
     *
     * @return array<string, array{string, ?string}>
     */
    public static function rangesProvider(): array
    {
        return [
            'IPv4' => ['192.0.2.10', '192.0.2.10'],
            'IPv4 network' => ['192.0.2.0/24', '192.0.2.0/24'],
            'host part is cleared' => ['192.0.2.213/28', '192.0.2.208/28'],
            'single address network' => ['192.0.2.10/32', '192.0.2.10'],
            'everything' => ['192.0.2.10/0', '0.0.0.0/0'],
            'IPv6' => ['2001:DB8:0:0::1', '2001:db8::1'],
            'IPv6 network' => ['2001:db8:ffff::/33', '2001:db8:8000::/33'],
            'IPv6 single address network' => ['::1/128', '::1'],
            'mapped IPv4' => ['::ffff:192.0.2.10', '192.0.2.10'],
            'mapped IPv4 network' => ['::ffff:192.0.2.0/120', null],
            'empty' => ['', null],
            'name' => ['example.org', null],
            'incomplete' => ['192.0.2', null],
            'out of bounds' => ['192.0.2.256', null],
            'IPv4 prefix too long' => ['192.0.2.0/33', null],
            'IPv6 prefix too long' => ['2001:db8::/129', null],
            'no prefix' => ['192.0.2.0/', null],
            'negative prefix' => ['192.0.2.0/-1', null],
            'netmask' => ['192.0.2.0/255.255.255.0', null],
            'two prefixes' => ['192.0.2.0/24/24', null],
            'zone' => ['fe80::1%eth0', null]
        ];
    }

    /**
     * Test normalization
     *
     * @param string  $range    Range
     * @param ?string $expected Expected form, null if not valid
     */
    #[DataProvider('rangesProvider')]
    public function testNormalize(string $range, ?string $expected): void
    {
        $this->assertSame($expected, \Galette\Util\IpRange::normalize($range));
    }

    /**
     * Addresses provider
     *
     * @return array<string, array{string, string, bool}>
     */
    public static function addressesProvider(): array
    {
        return [
            'same address' => ['192.0.2.10', '192.0.2.10', true],
            'other address' => ['192.0.2.10', '192.0.2.11', false],
            'first of network' => ['192.0.2.208/28', '192.0.2.208', true],
            'last of network' => ['192.0.2.208/28', '192.0.2.223', true],
            'before network' => ['192.0.2.208/28', '192.0.2.207', false],
            'after network' => ['192.0.2.208/28', '192.0.2.224', false],
            'any IPv4' => ['0.0.0.0/0', '198.51.100.1', true],
            'any IPv4 is not any IPv6' => ['0.0.0.0/0', '2001:db8::1', false],
            'any IPv6 is not any IPv4' => ['::/0', '192.0.2.10', false],
            'mapped address' => ['192.0.2.0/24', '::ffff:192.0.2.10', true],
            'same IPv6, written otherwise' => ['2001:db8::1', '2001:DB8:0:0:0:0:0:1', true],
            'in IPv6 network' => ['2001:db8:8000::/33', '2001:db8:ffff::1', true],
            'out of IPv6 network' => ['2001:db8:8000::/33', '2001:db8:7fff::1', false],
            'unknown address' => ['192.0.2.0/24', '', false],
            'invalid range' => ['example.org', '192.0.2.10', false]
        ];
    }

    /**
     * Test whether an address is in a range
     *
     * @param string $range    Range
     * @param string $address  Address
     * @param bool   $expected Expected result
     */
    #[DataProvider('addressesProvider')]
    public function testContains(string $range, string $address, bool $expected): void
    {
        $this->assertSame($expected, \Galette\Util\IpRange::contains($range, $address));
    }
}
