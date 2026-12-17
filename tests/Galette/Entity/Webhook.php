<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Core\Authentication;
use Galette\Tests\GaletteTestCase;
use Galette\Webhooks\Signer;
use Galette\Webhooks\WebhookEvent;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Webhook entity tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Webhook extends GaletteTestCase
{
    /**
     * Get a valid webhook
     */
    private function getWebhook(): \Galette\Entity\Webhook
    {
        $webhook = $this->container->make(\Galette\Entity\Webhook::class);
        return $webhook
            ->setName('  My <b>receiver</b> ')
            ->setUrl(' https://example.com/hooks/galette ')
            ->setEvents([WebhookEvent::MemberCreated, WebhookEvent::GroupDeleted, WebhookEvent::MemberCreated]);
    }

    /**
     * Test creation, load, update and removal
     */
    public function testCrud(): void
    {
        $webhook = $this->getWebhook();
        $this->assertSame('My receiver', $webhook->getName());
        $this->assertSame('https://example.com/hooks/galette', $webhook->getUrl());
        $this->assertSame([], $webhook->validate());
        $this->assertTrue($webhook->save());

        $id = $webhook->getId();
        $secret = $webhook->getSecret();
        $this->assertStringStartsWith(Signer::SECRET_PREFIX, $secret);
        $this->assertNotNull($webhook->getCreationDate());

        //stored encrypted
        $select = $this->zdb->select(\Galette\Entity\Webhook::TABLE);
        $select->where([\Galette\Entity\Webhook::PK => $id]);
        $stored = (string)self::notNull($this->zdb->execute($select)->current())->secret;
        $this->assertTrue(\Galette\Core\SecretBox::isSealed($stored));
        $this->assertStringNotContainsString($secret, $stored);
        $this->assertSame($stored, $webhook->getStoredSecret());

        $loaded = $this->container->make(\Galette\Entity\Webhook::class, ['args' => $id]);
        $this->assertSame('My receiver', $loaded->getName());
        $this->assertSame($secret, $loaded->getSecret());
        $this->assertSame([WebhookEvent::MemberCreated, WebhookEvent::GroupDeleted], $loaded->getEvents());
        $this->assertTrue($loaded->subscribesTo(WebhookEvent::GroupDeleted));
        $this->assertFalse($loaded->subscribesTo(WebhookEvent::MemberUpdated));
        $this->assertSame(Authentication::ACCESS_STAFF, $loaded->getAccessLevel());
        $this->assertTrue($loaded->isActive());
        $this->assertFalse($loaded->isInsecure());

        //update keeps secret and creation date
        $loaded
            ->setActive(active: false)
            ->setAccessLevel(Authentication::ACCESS_ADMIN)
            ->setUrl('http://localhost:5678/webhook');
        $this->assertTrue($loaded->save());

        $reloaded = $this->container->make(\Galette\Entity\Webhook::class, ['args' => $id]);
        $this->assertFalse($reloaded->isActive());
        $this->assertSame(Authentication::ACCESS_ADMIN, $reloaded->getAccessLevel());
        $this->assertTrue($reloaded->isInsecure());
        $this->assertSame($secret, $reloaded->getSecret());
        $this->assertSame($webhook->getCreationDate(), $reloaded->getCreationDate());

        //regenerated secret is stored
        $stale = $this->container->make(\Galette\Entity\Webhook::class, ['args' => $id]);
        $this->assertTrue($reloaded->regenerateSecret());
        $this->assertNotSame($secret, $reloaded->getSecret());
        $this->assertSame($reloaded->getSecret(), $this->container->make(\Galette\Entity\Webhook::class, ['args' => $id])->getSecret());

        //an edit loaded before the rotation does not restore the revoked secret
        $this->assertTrue($stale->setName('Renamed')->save());
        $this->assertSame($reloaded->getSecret(), $this->container->make(\Galette\Entity\Webhook::class, ['args' => $id])->getSecret());
        //nor does an edit loaded after it
        $this->assertTrue($reloaded->setActive(active: true)->save());
        $this->assertSame($reloaded->getSecret(), $this->container->make(\Galette\Entity\Webhook::class, ['args' => $id])->getSecret());

        $this->assertTrue($reloaded->delete());
        $this->assertSame([], (new \Galette\Repository\Webhooks($this->zdb))->getList());
    }

    /**
     * A secret that cannot be encrypted is not replaced
     */
    public function testRegenerateSecretWithoutKey(): void
    {
        $webhook = $this->getWebhook();
        $this->assertTrue($webhook->save());
        $stored = $webhook->getStoredSecret();

        $key_file = \Galette\Core\SecretBox::fromConfig()->getKeyFile();
        $instances = new \ReflectionProperty(\Galette\Core\SecretBox::class, 'instances');
        $original = $instances->getValue();
        $instances->setValue(
            objectOrValue: null,
            value: [$key_file => new \Galette\Core\SecretBox('/nonexistent-galette/encryption.key')]
        );
        try {
            $this->assertFalse($webhook->regenerateSecret());
        } finally {
            $instances->setValue(objectOrValue: null, value: $original);
        }
        $this->expectLogEntry(\Analog\Analog::ERROR, 'cannot be stored');
        $this->assertSame($stored, $webhook->getStoredSecret());
        $this->assertTrue($webhook->delete());
    }

    /**
     * Test validation errors
     */
    public function testValidate(): void
    {
        $webhook = $this->container->make(\Galette\Entity\Webhook::class);
        $this->assertSame(
            [
                'Name is mandatory.',
                'URL must be a valid http or https address, without credentials.',
                'Select at least one event.',
            ],
            $webhook->validate()
        );

        $webhook = $this->getWebhook()
            ->setName(str_repeat('a', \Galette\Entity\Webhook::NAME_MAX_LENGTH + 1))
            ->setAccessLevel(Authentication::ACCESS_SUPERADMIN);
        $this->assertSame(
            ['Name must not exceed 100 characters.', 'Invalid access level.'],
            $webhook->validate()
        );

        //the test event cannot be subscribed to
        $webhook = $this->getWebhook()->setEvents([WebhookEvent::Ping]);
        $this->assertSame([], $webhook->getEvents());
        $this->assertSame(['Select at least one event.'], $webhook->validate());

        //no group manager level: a webhook is not bound to groups
        $webhook = $this->getWebhook()->setAccessLevel(Authentication::ACCESS_MANAGER);
        $this->assertSame(['Invalid access level.'], $webhook->validate());

        $webhook = $this->getWebhook()
            ->setAccessLevel(Authentication::ACCESS_STAFF)
            ->setEvents([WebhookEvent::TransactionDeleted]);
        $this->assertSame([], $webhook->validate());
    }

    /**
     * Test access levels are bound to the one of who edits the webhook
     */
    public function testAccessLevelBound(): void
    {
        $this->assertSame(
            [Authentication::ACCESS_STAFF, Authentication::ACCESS_ADMIN],
            array_keys(\Galette\Entity\Webhook::getAccessLevels())
        );
        $this->assertSame(
            [Authentication::ACCESS_STAFF, Authentication::ACCESS_ADMIN],
            array_keys(\Galette\Entity\Webhook::getAccessLevels(Authentication::ACCESS_SUPERADMIN))
        );
        $this->assertSame(
            [Authentication::ACCESS_STAFF],
            array_keys(\Galette\Entity\Webhook::getAccessLevels(Authentication::ACCESS_STAFF))
        );
        $this->assertSame([], \Galette\Entity\Webhook::getAccessLevels(Authentication::ACCESS_MANAGER));

        $webhook = $this->getWebhook()->setAccessLevel(Authentication::ACCESS_ADMIN);
        $this->assertTrue($webhook->isManageableBy(Authentication::ACCESS_SUPERADMIN));
        $this->assertTrue($webhook->isManageableBy(Authentication::ACCESS_ADMIN));
        $this->assertFalse($webhook->isManageableBy(Authentication::ACCESS_STAFF));
        $webhook->setAccessLevel(Authentication::ACCESS_STAFF);
        $this->assertTrue($webhook->isManageableBy(Authentication::ACCESS_STAFF));
        $this->assertFalse($webhook->isManageableBy(Authentication::ACCESS_MANAGER));
    }

    /**
     * URLs provider
     *
     * @return array<string, array{string, bool}>
     */
    public static function urlsProvider(): array
    {
        return [
            'https' => ['https://example.com/hook', true],
            'http with port' => ['http://localhost:5678/webhook/abc', true],
            'query string' => ['https://example.com/hook?token=abc', true],
            'empty' => ['', false],
            'no scheme' => ['example.com/hook', false],
            'ftp' => ['ftp://example.com/hook', false],
            'file' => ['file:///etc/passwd', false],
            'javascript' => ['javascript:alert(1)', false],
            'credentials' => ['https://user:pass@example.com/hook', false],
            'user only' => ['https://user@example.com/hook', false],
            'too long' => ['https://example.com/' . str_repeat('a', 2048), false],
        ];
    }

    /**
     * Test URL validation
     */
    #[DataProvider('urlsProvider')]
    public function testIsValidUrl(string $url, bool $expected): void
    {
        $this->assertSame($expected, \Galette\Entity\Webhook::isValidUrl($url));
    }
}
