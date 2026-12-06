<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Webhooks;

use Galette\Webhooks\TargetGuard;
use Galette\Webhooks\UnsafeTargetException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Webhooks target addresses tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class TargetGuardTest extends TestCase
{
    /**
     * Get a guard resolving names from a fixed list
     *
     * @param bool $allow_local Allow local addresses
     */
    private function getGuard(bool $allow_local = false): TargetGuard
    {
        $names = [
            'example.com' => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
            'intranet.example.com' => ['93.184.215.14', '192.168.1.10'],
            'localhost' => ['127.0.0.1'],
        ];
        return new TargetGuard(
            allow_local: $allow_local,
            resolver: fn(string $host): array => $names[$host] ?? []
        );
    }

    /**
     * Refused URLs provider
     *
     * @return array<string, array{string, string}>
     */
    public static function refusedProvider(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:8080/internal', '127.0.0.1 is a local or private address.'],
            'private' => ['https://10.1.2.3/hook', '10.1.2.3 is a local or private address.'],
            'link-local' => [
                'http://169.254.169.254/latest/meta-data/',
                '169.254.169.254 is a local or private address.'
            ],
            'ipv6 loopback' => ['http://[::1]:5678/hook', '::1 is a local or private address.'],
            'ipv4 mapped' => ['https://[::ffff:127.0.0.1]/hook', '::ffff:127.0.0.1 is a local or private address.'],
            'unspecified' => ['https://0.0.0.0/hook', '0.0.0.0 is a local or private address.'],
            'ipv6 site-local' => ['https://[fec0::1]/hook', 'fec0::1 is a local or private address.'],
            'ipv6 site-local, end of range' => [
                'https://[feff:ffff::1]/hook',
                'feff:ffff::1 is a local or private address.'
            ],
            'local name' => ['http://localhost:5678/hook', 'localhost resolves to a local or private address.'],
            'one private address' => [
                'https://intranet.example.com/hook',
                'intranet.example.com resolves to a local or private address.'
            ],
            'unknown name' => ['https://nowhere.example.com/hook', 'nowhere.example.com cannot be resolved.'],
            'no host' => ['not an url', 'URL has no host.'],
        ];
    }

    /**
     * Test local and private targets are refused
     *
     * @param string $url     URL
     * @param string $message Expected reason
     */
    #[DataProvider('refusedProvider')]
    public function testRefused(string $url, string $message): void
    {
        $this->expectException(UnsafeTargetException::class);
        $this->expectExceptionMessage($message);
        $this->getGuard()->check($url);
    }

    /**
     * Test public targets are pinned to their checked addresses
     */
    public function testAllowed(): void
    {
        $guard = $this->getGuard();
        $this->assertSame(
            ['example.com:443:93.184.215.14,[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'],
            $guard->check('https://example.com/hook')
        );
        $this->assertSame(
            ['example.com:8080:93.184.215.14,[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'],
            $guard->check('http://example.com:8080/hook')
        );
        //nothing to resolve
        $this->assertSame([], $guard->check('https://93.184.215.14/hook'));
        $this->assertSame([], $guard->check('https://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]/hook'));
    }

    /**
     * Test local targets are accepted when the instance allows them
     */
    public function testAllowLocal(): void
    {
        $guard = $this->getGuard(allow_local: true);
        $this->assertSame([], $guard->check('http://localhost:5678/hook'));
        $this->assertSame([], $guard->check('https://192.168.1.10/hook'));
        $this->assertSame([], $guard->check('https://[fec0::1]/hook'));
    }
}
