<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\IO;

use Galette\Tests\GaletteTestCase;

/**
 * File tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class File extends GaletteTestCase
{
    /**
     * Test mime type guess
     */
    public function testGetMimeType(): void
    {
        $this->assertSame('text/x-php', \Galette\IO\File::getMimeType(__FILE__));

        //mime type of a file that cannot be read falls back to a generic one
        $missing = GALETTE_TESTS_PATH . '/does-not-exist.txt';
        $this->assertSame('application/octet-stream', \Galette\IO\File::getMimeType($missing));
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[Galette\IO\File] Unable to find mimetype for file ' . $missing . ', using a generic one'
        );
    }
}
