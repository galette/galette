<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\tests\units;

use Galette\Core\EmailCheck;
use Galette\Tests\GaletteTestCase;

/**
 * Codes sent to email addresses tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class EmailCheckTest extends GaletteTestCase
{
    protected int $seed = 20261219101112;
    private EmailCheck $check;
    private int $id;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        $this->check = new EmailCheck($this->zdb);
        $this->id = (int)$this->getMemberOne()->id;
    }

    /**
     * Get a code that is not the expected one
     *
     * @param string $code Expected code
     */
    private function wrong(string $code): string
    {
        return $code === '000000' ? '000001' : '000000';
    }

    /**
     * A code gives the address it has been sent to, once
     */
    public function testConfirm(): void
    {
        $this->assertNull($this->check->getEmail($this->id));
        $this->assertNull($this->check->confirm($this->id, '000000'));

        $code = $this->check->start($this->id, 'new@example.com');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertSame('new@example.com', $this->check->getEmail($this->id));

        //not readable from the database
        $row = $this->zdb->executeRow($this->zdb->select(EmailCheck::TABLE));
        $this->assertNotSame($code, $row->code);

        $this->assertNull($this->check->confirm($this->id, $this->wrong($code)));
        $this->assertNull($this->check->confirm($this->id, ''));
        $this->assertSame('new@example.com', $this->check->confirm($this->id, ' ' . substr($code, 0, 3) . ' ' . substr($code, 3)));
        $this->assertNull($this->check->confirm($this->id, $code));
        $this->assertNull($this->check->getEmail($this->id));
    }

    /**
     * A code is for one member only
     */
    public function testOtherMember(): void
    {
        $code = $this->check->start($this->id, 'new@example.com');
        $other = (int)$this->getMemberTwo()->id;
        $this->assertNull($this->check->confirm($other, $code));
        $this->assertNull($this->check->getEmail($other));
    }

    /**
     * Asking for another code drops the previous one
     */
    public function testReplaced(): void
    {
        $first = $this->check->start($this->id, 'first@example.com');
        do {
            $second = $this->check->start($this->id, 'second@example.com');
        } while ($second === $first);

        $this->assertNull($this->check->confirm($this->id, $first));
        $this->assertSame('second@example.com', $this->check->confirm($this->id, $second));
    }

    /**
     * Even the right code is refused after too many tries
     */
    public function testAttempts(): void
    {
        $code = $this->check->start($this->id, 'new@example.com');
        for ($i = 0; $i < EmailCheck::MAX_ATTEMPTS; ++$i) {
            $this->assertFalse($this->check->isExhausted($this->id));
            $this->assertNull($this->check->confirm($this->id, $this->wrong($code)));
        }
        $this->assertTrue($this->check->isExhausted($this->id));
        $this->assertNull($this->check->confirm($this->id, $code));

        $code = $this->check->start($this->id, 'new@example.com');
        $this->assertFalse($this->check->isExhausted($this->id));
        $this->assertSame('new@example.com', $this->check->confirm($this->id, $code));
    }

    /**
     * Codes expire, and can be given up
     */
    public function testExpiredAndCancelled(): void
    {
        $code = $this->check->start($this->id, 'new@example.com');
        $update = $this->zdb->update(EmailCheck::TABLE);
        $update->set(['creation_date' => date('Y-m-d H:i:s', time() - EmailCheck::VALIDITY - 5)]);
        $this->zdb->execute($update);
        $this->assertNull($this->check->getEmail($this->id));
        $this->assertNull($this->check->confirm($this->id, $code));

        $code = $this->check->start($this->id, 'new@example.com');
        $this->check->cancel($this->id);
        $this->assertNull($this->check->confirm($this->id, $code));
    }
}
