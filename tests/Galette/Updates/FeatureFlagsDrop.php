<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Core\Preferences;
use Galette\Core\TwoFactorAuth;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Feature flags removal (2.00 upgrade script)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class FeatureFlagsDrop extends GaletteTestCase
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
     * Get a stored preference, null when there is none
     *
     * @param string $name Preference name
     */
    private function getStored(string $name): ?string
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => $name]);
        $row = $this->zdb->execute($select)->current();
        return $row === null ? null : (string)$row->val_pref;
    }

    /**
     * Stored policy, stored flags (null for none), environment, and the policy once updated
     *
     * @return array<string, array{int, ?string, array<string, string>, int}>
     */
    public static function policiesProvider(): array
    {
        $optional = TwoFactorAuth::MODE_OPTIONAL;
        $staff = TwoFactorAuth::MODE_REQUIRED_STAFF;
        $all = TwoFactorAuth::MODE_REQUIRED_ALL;

        return [
            'optional'                    => [$optional, '', [], $optional],
            'optional, flag on'           => [$optional, 'two-factor-required', [], $optional],
            'staff, no flag'              => [$staff, '', [], $optional],
            'everyone, flags never known' => [$all, null, [], $optional],
            'everyone, other flag'        => [$all, 'acls', [], $optional],
            'staff, flag on'              => [$staff, 'two-factor-required', [], $staff],
            'everyone, among flags'       => [$all, 'acls, Two-Factor-Required', [], $all],
            'everyone, environment'       => [$all, '', ['GALETTE_FEATURE_TWO_FACTOR_REQUIRED' => '1'], $all],
            'everyone, environment off'   => [$all, '', ['GALETTE_FEATURE_TWO_FACTOR_REQUIRED' => '0'], $optional],
        ];
    }

    /**
     * The policy that applied is kept, and flags are removed
     *
     * @param int                   $policy      Stored policy
     * @param ?string               $flags       Stored flags
     * @param array<string, string> $environment Environment variables
     * @param int                   $expected    Policy once updated
     */
    #[DataProvider('policiesProvider')]
    public function testDrop(int $policy, ?string $flags, array $environment, int $expected): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => (string)$policy])->where(['nom_pref' => 'pref_2fa_mode']);
        $this->zdb->execute($update);
        if ($flags !== null) {
            $insert = $this->zdb->insert(Preferences::TABLE);
            $insert->values(['nom_pref' => 'pref_feature_flags', 'val_pref' => $flags]);
            $this->zdb->execute($insert);
        }

        $former = $_ENV;
        $_ENV = array_merge($_ENV, $environment);
        try {
            (new \ReflectionMethod($this->updater, 'dropFeatureFlags'))->invoke($this->updater);
        } finally {
            $_ENV = $former;
        }

        $this->assertSame((string)$expected, $this->getStored('pref_2fa_mode'));
        $this->assertNull($this->getStored('pref_feature_flags'));

        //the administrator is only told about a policy that has been changed
        $types = array_column($this->updater->getReport(), 'type');
        $this->assertSame($policy === $expected ? [] : [AbstractUpdater::REPORT_WARNING], $types);
    }
}
