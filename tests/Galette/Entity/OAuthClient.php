<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Entity\OAuthClient as Client;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Applications tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OAuthClient extends GaletteTestCase
{
    protected int $seed = 20261218231500;

    /**
     * Markup is not kept in the name, that members are shown
     */
    public function testNameIsPlainText(): void
    {
        $client = (new Client($this->zdb))->setName(' <b>Calendar</b> & co ');
        $this->assertSame('Calendar & co', $client->getName());
        $this->assertSame('Calendar', $client->setName('<![CDATA[<b>Calendar</b>]]>')->getName());
    }

    /**
     * Redirect URIs, and where they lead
     *
     * @return array<string, array{string, ?string}>
     */
    public static function redirectUris(): array
    {
        return [
            'https' => ['https://app.example.org/cb?x=1', 'https://app.example.org'],
            'https port' => ['https://app.example.org:8443/cb', 'https://app.example.org:8443'],
            'loopback' => ['http://127.0.0.1/cb', 'http://127.0.0.1:*'],
            'private scheme' => ['eu.galette:/oauth', 'eu.galette:'],
            'private scheme, authority' => ['org.example.app://cb', 'org.example.app:'],
            'http' => ['http://app.example.org/cb', null],
            'loopback look-alike' => ['http://127.0.0.1.example.org/', null],
            'user' => ['https://app.example.org@evil.example.org/', null],
            'fragment' => ['https://app.example.org/#cb', null],
            'javascript' => ['javascript:alert(1)', null],
            'javascript, path' => ['javascript:/alert(1)', null],
            'data' => ['data:text/html,x', null],
            'no dot' => ['myapp:/cb', null],
            'policy injection' => ['https://app.example.org;script-src/cb', null],
            'relative' => ['/cb', null],
            'not ascii' => ['https://exämple.org/', null],
        ];
    }

    /**
     * Only safe redirect URIs are accepted
     *
     * @param string  $uri    URI
     * @param ?string $origin Expected origin
     */
    #[DataProvider('redirectUris')]
    public function testRedirectOrigin(string $uri, ?string $origin): void
    {
        $this->assertSame($origin, Client::getRedirectOrigin($uri));
        $client = (new Client($this->zdb))->setName('Application')->setRedirectUris($uri);
        $this->assertCount($origin === null ? 1 : 0, $client->validate());
    }

    /**
     * Validation
     */
    public function testValidate(): void
    {
        $client = new Client($this->zdb);
        $this->assertSame(
            ['Name is mandatory.', 'At least one redirect URI is mandatory.'],
            $client->validate()
        );
        $client = (new Client($this->zdb))->setName(str_repeat('a', 101))->setRedirectUris(
            implode("\n", array_map(static fn(int $i): string => 'https://example.org/' . $i, range(1, 11)))
        );
        $this->assertCount(2, $client->validate());

        $client = (new Client($this->zdb))->setName('Application')->setRedirectUris('https://example.org/');
        $this->assertSame([], $client->validate());
        $this->assertSame(['Invalid scopes.'], $client->setScopes([])->validate());
        $this->assertSame(['Invalid scopes.'], $client->setScopes(['read', 'write'])->validate());
    }

    /**
     * The secret is only known at creation, and cannot be added later
     */
    public function testSecret(): void
    {
        $client = (new Client($this->zdb))
            ->setName('Server')
            ->setRedirectUris("https://example.org/a\r\nhttps://example.org/b")
            ->setConfidential(confidential: true);
        $this->assertTrue($client->save());
        $secret = self::notNull($client->getSecret());

        $loaded = self::notNull(Client::findByClientId($this->zdb, $client->getClientId()));
        $this->assertNull($loaded->getSecret());
        $this->assertTrue($loaded->isConfidential());
        $this->assertTrue($loaded->isSecretValid($secret));
        $this->assertFalse($loaded->isSecretValid(''));
        $this->assertSame(['https://example.org/a', 'https://example.org/b'], $loaded->getRedirectUris());

        $public = (new Client($this->zdb))->setName('Phone')->setRedirectUris('org.example.app:/cb');
        $this->assertTrue($public->save());
        $this->assertNull($public->getSecret());
        $this->assertFalse($public->setConfidential(confidential: true)->isConfidential());
        $this->assertFalse($public->isSecretValid(''));
    }
}
