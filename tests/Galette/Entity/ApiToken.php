<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Entity;

use Galette\Tests\GaletteTestCase;
use Safe\DateTimeImmutable;

/**
 * API token entity tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ApiToken extends GaletteTestCase
{
    protected int $seed = 20261217101500;

    /**
     * Get a valid, unsaved, token
     */
    private function getToken(): \Galette\Entity\ApiToken
    {
        return (new \Galette\Entity\ApiToken($this->zdb))
            ->setMemberId((int)$this->getMemberOne()->id)
            ->setName('  My script ');
    }

    /**
     * Test creation, lookup and removal
     */
    public function testCrud(): void
    {
        $token = $this->getToken();
        $this->assertSame('My script', $token->getName());
        $this->assertSame([\Galette\Entity\ApiToken::SCOPE_READ], $token->getScopes());
        $this->assertSame([], $token->validate());
        $this->assertNull($token->getToken());
        $this->assertTrue($token->save());

        $plain = self::notNull($token->getToken());
        $this->assertMatchesRegularExpression('/^gal_[A-Za-z0-9_-]{43}$/', $plain);

        //only a hash is stored
        $select = $this->zdb->select(\Galette\Entity\ApiToken::TABLE);
        $select->where([\Galette\Entity\ApiToken::PK => $token->getId()]);
        $row = self::notNull($this->zdb->execute($select)->current());
        $this->assertSame(hash('sha256', $plain), trim((string)$row->token_hash));
        $this->assertStringNotContainsString($plain, implode('|', $row->getArrayCopy()));

        $found = self::notNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $plain));
        $this->assertSame($token->getId(), $found->getId());
        $this->assertSame((int)$this->adh->id, $found->getMemberId());
        $this->assertNull($found->getToken());
        $this->assertTrue($found->hasScope(\Galette\Entity\ApiToken::SCOPE_READ));
        $this->assertFalse($found->hasScope('write'));
        $this->assertNull($found->getLastUsedDate());
        $this->assertNull($found->getExpirationDate());

        $this->assertSame([$token->getId()], array_keys(\Galette\Entity\ApiToken::getList($this->zdb)));
        $this->assertSame(
            [$token->getId()],
            array_keys(\Galette\Entity\ApiToken::getList($this->zdb, (int)$this->adh->id))
        );
        $this->assertSame([], \Galette\Entity\ApiToken::getList($this->zdb, (int)$this->adh->id + 1000));

        $this->assertTrue($found->delete());
        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $plain));
    }

    /**
     * Unknown, malformed and expired tokens are not found
     */
    public function testFindByTokenRefuses(): void
    {
        $token = $this->getToken();
        $this->assertTrue($token->save());
        $plain = self::notNull($token->getToken());

        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, ''));
        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $plain . 'x'));
        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, strtoupper($plain)));
        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, hash('sha256', $plain)));
        $this->assertNull(
            \Galette\Entity\ApiToken::findByToken($this->zdb, 'gal_' . str_repeat('a', 43))
        );

        //expired since the last second
        $update = $this->zdb->update(\Galette\Entity\ApiToken::TABLE);
        $update->set(['expiration_date' => date('Y-m-d H:i:s', time() - 1)])
            ->where([\Galette\Entity\ApiToken::PK => $token->getId()]);
        $this->zdb->execute($update);
        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $plain));

        $update->set(['expiration_date' => date('Y-m-d H:i:s', time() + 3600)]);
        $this->zdb->execute($update);
        $this->assertNotNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $plain));
    }

    /**
     * The expiration date is the same instant, whatever its time zone
     */
    public function testExpirationTimeZone(): void
    {
        $expiration = (new \Safe\DateTimeImmutable('+1 day'))->setTime(12, 0);
        foreach (['UTC', 'Pacific/Auckland', '-05:30'] as $zone) {
            $token = $this->getToken()->setExpirationDate($expiration->setTimezone(new \DateTimeZone($zone)));
            $this->assertSame($expiration->format('Y-m-d H:i:s'), $token->getExpirationDate(), $zone);
        }
        $this->assertNull($token->setExpirationDate(date: null)->getExpirationDate());
    }

    /**
     * Markup is not kept in the name
     */
    public function testNameIsPlainText(): void
    {
        $token = $this->getToken()->setName(' <b>Backup</b> & <script>alert(1)</script>co ');
        $this->assertSame('Backup & co', $token->getName());
        $this->assertSame('Backup', $token->setName('<![CDATA[<b>Backup</b>]]>')->getName());
        $this->assertNotSame([], $token->setName('<b></b>')->validate());
    }

    /**
     * Test validation
     */
    public function testValidate(): void
    {
        $token = new \Galette\Entity\ApiToken($this->zdb);
        $this->assertSame(
            ['A token must belong to a member.', 'Name is mandatory.'],
            $token->validate()
        );

        $token = $this->getToken()->setName(str_repeat('a', \Galette\Entity\ApiToken::NAME_MAX_LENGTH + 1));
        $this->assertSame(['Name must not exceed 100 characters.'], $token->validate());

        $token = $this->getToken()->setScopes([]);
        $this->assertSame(['Invalid scopes.'], $token->validate());
        $token->setScopes(['read', 'admin']);
        $this->assertSame(['Invalid scopes.'], $token->validate());
        $token->setScopes(['read', 'read']);
        $this->assertSame([], $token->validate());
        $this->assertSame(['read'], $token->getScopes());

        $token->setExpirationDate(new DateTimeImmutable('-1 day'));
        $this->assertSame(['Expiration date must be in the future.'], $token->validate());
        $this->assertTrue($token->isExpired());
        $token->setExpirationDate(new DateTimeImmutable('+1 day'));
        $this->assertSame([], $token->validate());
        $this->assertFalse($token->isExpired());
        $token->setExpirationDate(date: null);
        $this->assertFalse($token->isExpired());
    }

    /**
     * Tokens can be limited to addresses
     */
    public function testAllowedAddresses(): void
    {
        $token = $this->getToken()->setAllowedAddresses(" 192.0.2.10,198.51.100.7/24\r\n2001:DB8:0::/32 192.0.2.10\n");
        $expected = ['192.0.2.10', '198.51.100.0/24', '2001:db8::/32'];
        $this->assertSame($expected, $token->getAllowedAddresses());
        $this->assertSame([], $token->validate());
        $this->assertTrue($token->save());

        $loaded = new \Galette\Entity\ApiToken($this->zdb, $token->getId());
        $this->assertSame($expected, $loaded->getAllowedAddresses());
        foreach (['192.0.2.10', '198.51.100.200', '2001:db8:1::5'] as $address) {
            $this->assertTrue($loaded->isAllowedFrom($address), $address);
        }
        foreach (['192.0.2.11', '198.51.101.1', '2001:db9::1', ''] as $address) {
            $this->assertFalse($loaded->isAllowedFrom($address), $address);
        }
    }

    /**
     * Without any limit, an unknown address does not matter
     */
    public function testAnyAddress(): void
    {
        foreach ([$this->getToken(), $this->getToken()->setAllowedAddresses(" \n ")] as $token) {
            $this->assertSame([], $token->getAllowedAddresses());
            $this->assertTrue($token->isAllowedFrom('192.0.2.10'));
            $this->assertTrue($token->isAllowedFrom(''));
        }
    }

    /**
     * Invalid allowed addresses are reported
     */
    public function testValidateAllowedAddresses(): void
    {
        $token = $this->getToken()->setAllowedAddresses('192.0.2.10 example.org 192.0.2.0/33');
        $this->assertSame(
            [
                '"example.org" is not a valid IP address or range.',
                '"192.0.2.0/33" is not a valid IP address or range.'
            ],
            $token->validate()
        );

        $max = \Galette\Entity\ApiToken::MAX_ALLOWED_ADDRESSES;
        $addresses = array_map(fn(int $i): string => '192.0.2.' . $i, range(1, $max + 1));
        $token->setAllowedAddresses(implode("\n", $addresses));
        $this->assertSame(['A token cannot have more than 50 allowed addresses.'], $token->validate());
        array_pop($addresses);
        $token->setAllowedAddresses(implode("\n", $addresses));
        $this->assertSame([], $token->validate());
    }

    /**
     * Last use date is written at most once a minute
     */
    public function testTouch(): void
    {
        $token = $this->getToken();
        $this->assertTrue($token->save());

        $token->touch();
        $first = self::notNull($token->getLastUsedDate());
        $loaded = new \Galette\Entity\ApiToken($this->zdb, $token->getId());
        $this->assertSame($first, $loaded->getLastUsedDate());

        //within the minute: nothing written
        $update = $this->zdb->update(\Galette\Entity\ApiToken::TABLE);
        $update->set(['last_used_date' => '2020-01-01 00:00:00'])
            ->where([\Galette\Entity\ApiToken::PK => $token->getId()]);
        $this->zdb->execute($update);
        $token->touch();
        $loaded = new \Galette\Entity\ApiToken($this->zdb, $token->getId());
        $this->assertSame('2020-01-01 00:00:00', $loaded->getLastUsedDate());

        //a minute later, written again
        $loaded->touch();
        $this->assertNotSame('2020-01-01 00:00:00', $loaded->getLastUsedDate());
        $reloaded = new \Galette\Entity\ApiToken($this->zdb, $token->getId());
        $this->assertSame($loaded->getLastUsedDate(), $reloaded->getLastUsedDate());
    }

    /**
     * Tokens go along with their member
     */
    public function testRemovedWithMember(): void
    {
        $token = $this->getToken();
        $this->assertTrue($token->save());
        $plain = self::notNull($token->getToken());

        $delete = $this->zdb->delete(\Galette\Entity\Adherent::TABLE);
        $delete->where([\Galette\Entity\Adherent::PK => $token->getMemberId()]);
        $this->zdb->execute($delete);

        $this->assertNull(\Galette\Entity\ApiToken::findByToken($this->zdb, $plain));
    }
}
