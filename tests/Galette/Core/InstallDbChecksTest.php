<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Core;

use PHPUnit\Framework\TestCase;

use function Safe\ob_end_clean;
use function Safe\ob_start;

/**
 * Installer database checks step tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class InstallDbChecksTest extends TestCase
{
    /**
     * Run the database checks step with given SQL operations check results
     *
     * @param array<string, mixed> $grants  SQL operations check results
     * @param bool                 $upgrade Whether Galette is upgraded
     *
     * @return array{0: array<int, array<string, mixed>>, 1: bool} Displayed results, and whether permissions are OK
     */
    private function runStep(array $grants, bool $upgrade = false): array
    {
        //real installer, the step relies on its permissions check
        $install = new class extends \Galette\Core\Install {
            /**
             * Database is always reachable
             */
            public function testDbConnexion(): bool
            {
                return true;
            }
        };
        $install->setMode($upgrade ? \Galette\Core\Install::UPDATE : \Galette\Core\Install::INSTALL);

        $zdb = $this->createStub(\Galette\Core\Db::class);
        $zdb->method('isEngineSUpported')->willReturn(true);
        $zdb->method('grantCheck')->willReturn($grants);

        $i18n = $this->createStub(\Galette\Core\I18n::class);

        //_T() relies on the global translator, that previous tests may have unset
        $translator = $this->createStub(\Galette\Core\Translator::class);
        $translator->method('translationExists')->willReturn(true);
        $translator->method('translate')->willReturnArgument(0);

        $previous_translator = $GLOBALS['translator'] ?? null;
        $GLOBALS['translator'] = $translator;
        try {
            return $this->includeStep($install, $zdb, $i18n);
        } finally {
            $GLOBALS['translator'] = $previous_translator;
        }
    }

    /**
     * Include the database checks step with given stubs
     *
     * @param \Galette\Core\Install $install Installer
     * @param \Galette\Core\Db      $zdb     Database stub
     * @param \Galette\Core\I18n    $i18n    I18n stub
     *
     * @return array{0: array<int, array<string, mixed>>, 1: bool} Displayed results, and whether permissions are OK
     */
    private function includeStep(
        \Galette\Core\Install $install,
        \Galette\Core\Db $zdb,
        \Galette\Core\I18n $i18n
    ): array {
        return (static function (
            \Galette\Core\Install $install,
            \Galette\Core\Db $zdb,
            \Galette\Core\I18n $i18n
        ): array {
            //both set by the step
            $result = [];
            $permsdb_ok = false;

            ob_start();
            try {
                include GALETTE_ROOT . 'install/steps/db_checks.php';
            } finally {
                ob_end_clean();
            }

            return [$result, $permsdb_ok];
        })($install, $zdb, $i18n);
    }

    /**
     * Test any error returned by the SQL operations check is reported
     */
    public function testErrorsAreReported(): void
    {
        $grants = [
            'create' => true,
            'insert' => new \Exception('insert exception'),
            'select' => new \TypeError('select error'),
            'update' => true,
            'delete' => true,
            'drop'   => true
        ];

        [$result, $permsdb_ok] = $this->runStep($grants);

        $this->assertFalse($permsdb_ok);
        $this->assertSame(
            [
                'CREATE operation allowed' => true,
                'INSERT operation not allowed' => false,
                'UPDATE operation allowed' => true,
                'SELECT operation not allowed' => false,
                'DELETE operation allowed' => true,
                'DROP operation allowed' => true
            ],
            array_column($result, 'res', 'message')
        );
        $this->assertSame(
            ['insert exception', 'select error'],
            array_values(array_filter(array_column($result, 'debug')))
        );
    }

    /**
     * Test ALTER operation is checked on upgrade
     */
    public function testUpgrade(): void
    {
        $grants = [
            'create' => true,
            'insert' => true,
            'select' => true,
            'update' => true,
            'delete' => true,
            'drop'   => true,
            'alter'  => new \Exception('alter exception')
        ];

        [$result, $permsdb_ok] = $this->runStep($grants, upgrade: true);

        $this->assertFalse($permsdb_ok);
        $this->assertSame(
            [
                'CREATE operation allowed' => true,
                'INSERT operation allowed' => true,
                'UPDATE operation allowed' => true,
                'SELECT operation allowed' => true,
                'DELETE operation allowed' => true,
                'DROP operation allowed' => true,
                'ALTER operation not allowed' => false
            ],
            array_column($result, 'res', 'message')
        );

        $grants['alter'] = true;
        [$result, $permsdb_ok] = $this->runStep($grants, upgrade: true);
        $this->assertTrue($permsdb_ok);
        $this->assertCount(7, $result);
        $this->assertSame(['message' => 'ALTER operation allowed', 'res' => true], end($result));
    }
}
