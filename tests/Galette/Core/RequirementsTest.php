<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use Galette\Core\Requirements;
use Galette\Tests\BaseGaletteTestCase;

/**
 * Installation requirements tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class RequirementsTest extends BaseGaletteTestCase
{
    /**
     * All requirements are met to run tests
     */
    public function testMet(): void
    {
        $requirements = new Requirements();
        $this->assertTrue($requirements->isPhpOk());
        $this->assertTrue($requirements->isDateOk());
        $this->assertTrue($requirements->getModules()->isValid());
        $this->assertTrue($requirements->areFilesOk());
        $this->assertCount(11, $requirements->getFiles());
        $this->assertTrue($requirements->isKeyOk());
        $this->assertStringStartsWith(GALETTE_CONFIG_PATH, $requirements->getKeyFile());
        $this->assertTrue($requirements->areMet());
    }

    /**
     * A missing directory is reported, and the encryption key is not looked for
     */
    public function testMissingDirectory(): void
    {
        $requirements = new class extends Requirements {
            /**
             * One directory is there, not the other
             *
             * @return array<string, string>
             */
            protected function getPaths(): array
            {
                return [
                    'There' => GALETTE_CONFIG_PATH,
                    'Missing' => GALETTE_DATA_PATH . 'does-not-exist/'
                ];
            }
        };
        $this->assertFalse($requirements->areFilesOk());
        $this->assertFalse($requirements->isKeyOk());
        $this->assertFalse($requirements->areMet());
        $this->assertSame(
            ['path' => GALETTE_DATA_PATH . 'does-not-exist/', 'exists' => false, 'writable' => false],
            $requirements->getFiles()['Missing']
        );
        $this->assertTrue($requirements->getFiles()['There']['writable']);
    }
}
