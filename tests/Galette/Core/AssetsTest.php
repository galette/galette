<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\Assets;
use Galette\Tests\BaseGaletteTestCase;

use function Safe\file_put_contents;
use function Safe\tempnam;
use function Safe\touch;
use function Safe\unlink;

/**
 * Public files tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class AssetsTest extends BaseGaletteTestCase
{
    /**
     * Test version changes with the file, and only with it
     */
    public function testVersion(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'asset');
        try {
            file_put_contents($file, 'one');
            touch($file, 1_700_000_000);
            clearstatcache();
            $version = Assets::version($file);
            $this->assertMatchesRegularExpression('/^\?v=[0-9a-f]{10}$/', $version);
            $this->assertSame($version, Assets::version($file));

            //newer file
            touch($file, 1_700_000_001);
            clearstatcache();
            $this->assertNotSame($version, Assets::version($file));

            //same date, other contents
            file_put_contents($file, 'three');
            touch($file, 1_700_000_000);
            clearstatcache();
            $this->assertNotSame($version, Assets::version($file));
        } finally {
            unlink($file);
        }
    }

    /**
     * Test files which do not exist, and directories, have no version
     */
    public function testNoVersion(): void
    {
        $this->assertSame('', Assets::version(GALETTE_ROOT . 'webroot/assets/js/missing.js'));
        $this->assertSame('', Assets::version(GALETTE_ROOT . 'webroot'));
        $this->assertSame('assets/js/missing.js', Assets::url('js/missing.js'));
        $this->assertSame('assets/js/missing.js', Assets::url('/js/missing.js'));
    }
}
