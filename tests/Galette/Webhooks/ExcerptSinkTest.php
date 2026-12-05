<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Webhooks;

use Galette\Webhooks\ExcerptSink;
use PHPUnit\Framework\TestCase;

/**
 * Webhooks answers excerpt tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ExcerptSinkTest extends TestCase
{
    /**
     * Test only the start of an answer is kept
     */
    public function testExcerpt(): void
    {
        $sink = new ExcerptSink(10);
        //every byte is reported as received, or the transfer would be aborted
        $this->assertSame(6, $sink->write('abcdef'));
        $this->assertSame(6, $sink->write('ghijkl'));
        $this->assertSame(3, $sink->write('mno'));
        $this->assertSame(10, $sink->getSize());

        $sink->rewind();
        $this->assertSame('abcdefghij', $sink->getContents());
        $this->assertSame('abcdefghij', (string)$sink);
    }
}
