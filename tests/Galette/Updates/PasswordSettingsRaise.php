<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Core\Preferences;
use Galette\Enums\PasswordStrength;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Password settings raised to the new defaults (2.00 upgrade script)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class PasswordSettingsRaise extends GaletteTestCase
{
    private AbstractUpdater $updater;

    /**
     * Set up tests
     */
    public function setUp(): void
    {
        parent::setUp();
        include_once GALETTE_BASE_PATH . 'install/scripts/upgrade-to-2.00.php';
        $this->updater = new \Galette\Updates\UpgradeTo200();
        $zdb = new \ReflectionProperty($this->updater, 'zdb');
        $zdb->setValue($this->updater, $this->zdb);
    }

    /**
     * Get stored password settings: length, strength, blacklist
     *
     * @return array<int, string>
     */
    private function getStored(): array
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => ['pref_password_length', 'pref_password_strength', 'pref_password_blacklist']]);
        $stored = [];
        foreach ($this->zdb->execute($select) as $row) {
            $stored[$row->nom_pref] = (string)$row->val_pref;
        }
        return [
            $stored['pref_password_length'],
            $stored['pref_password_strength'],
            $stored['pref_password_blacklist']
        ];
    }

    /**
     * Stored length, strength and blacklist, and the same once updated
     *
     * @return array<string, array{array<int, string>, array<int, string>}>
     */
    public static function settingsProvider(): array
    {
        $none = (string)PasswordStrength::None->value;
        $weak = (string)PasswordStrength::Weak->value;
        $medium = (string)PasswordStrength::Medium->value;
        $strong = (string)PasswordStrength::Strong->value;
        $very_strong = (string)PasswordStrength::VeryStrong->value;

        return [
            'former defaults'              => [['6', $none, ''], ['8', $strong, '1']],
            'former defaults, PostgreSQL'  => [['6', $none, 'f'], ['8', $strong, '1']],
            'former defaults, as numbers'  => [['6', $none, '0'], ['8', $strong, '1']],
            'new defaults'                 => [['8', $strong, '1'], ['8', $strong, '1']],
            'chosen level is kept'         => [['6', $weak, '0'], ['8', $weak, '1']],
            'chosen length is kept'        => [['12', $medium, 't'], ['12', $medium, 't']],
            'only the blacklist was on'    => [['7', $none, '1'], ['8', $strong, '1']],
            //all kinds of characters were required: the highest score is much harder to reach
            'highest level'                => [['10', $very_strong, '1'], ['10', $strong, '1']],
            //over what is hashed: no password would be accepted
            'too long'                     => [['100', $strong, '1'], ['72', $strong, '1']],
            'unknown level'                => [['8', '12', '1'], ['8', $strong, '1']],
        ];
    }

    /**
     * Settings below the new defaults are raised, others are kept
     *
     * @param array<int, string> $stored   Stored length, strength and blacklist
     * @param array<int, string> $expected The same once updated
     */
    #[DataProvider('settingsProvider')]
    public function testRaise(array $stored, array $expected): void
    {
        $names = ['pref_password_length', 'pref_password_strength', 'pref_password_blacklist'];
        $former = $this->getStored();
        try {
            foreach ($names as $index => $name) {
                $update = $this->zdb->update(Preferences::TABLE);
                $update->set(['val_pref' => $stored[$index]])->where(['nom_pref' => $name]);
                $this->zdb->execute($update);
            }

            (new \ReflectionMethod($this->updater, 'raisePasswordSettings'))->invoke($this->updater);
            $this->assertSame($expected, $this->getStored());

            //the administrator is only told about settings that have been changed
            $report = $this->updater->getReport();
            if ($stored === $expected) {
                $this->assertSame([], $report);
            } else {
                $this->assertCount(1, $report);
                $this->assertSame(AbstractUpdater::REPORT_SUCCESS, $report[0]['type']);
                $this->assertStringContainsString(
                    sprintf('at least %1$s characters', $expected[0]),
                    $report[0]['message']
                );
            }
        } finally {
            foreach ($names as $index => $name) {
                $update = $this->zdb->update(Preferences::TABLE);
                $update->set(['val_pref' => $former[$index]])->where(['nom_pref' => $name]);
                $this->zdb->execute($update);
            }
        }
    }
}
