<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Migrations;

use Galette\Core\Db\Migrations\AbstractMigration;
use Galette\Core\Db\Schema\TableBuilder;
use Galette\Core\Preferences;
use Galette\Core\TwoFactorAuth;

/**
 * Make room for encrypted second factors, and drop the policy and the flags that no longer exist
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Version202612231100 extends AbstractMigration
{
    /**
     * What the migration does
     */
    protected function getTitle(): string
    {
        return _T('Two-factor authentication');
    }

    /**
     * Change the database
     */
    protected function migrate(): void
    {
        $this->changeColumn('twofactor', static fn(TableBuilder $table) => $table->string('secret', 255));

        //the "disabled" policy is gone: "optional" is the lowest one
        $update = $this->zdb->update(Preferences::TABLE);
        $update
            ->set(['val_pref' => (string)TwoFactorAuth::MODE_OPTIONAL])
            ->where(['nom_pref' => 'pref_2fa_mode', 'val_pref' => ['0', '']]);
        $this->zdb->execute($update);

        $this->dropFeatureFlags();
    }

    /**
     * Drop feature flags, and keep the two-factor policy that applied
     *
     * Mandatory policies were held back by a flag: stored without it, they read
     * as "optional" and must not start to apply because of the upgrade.
     */
    private function dropFeatureFlags(): void
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => ['pref_feature_flags', 'pref_2fa_mode']]);
        $stored = [];
        foreach ($this->zdb->execute($select) as $row) {
            $stored[$row->nom_pref] = (string)$row->val_pref;
        }

        $mandatory = (int)($stored['pref_2fa_mode'] ?? 0) > TwoFactorAuth::MODE_OPTIONAL;
        if ($mandatory && !$this->hadMandatoryTwoFactor($stored['pref_feature_flags'] ?? '')) {
            $update = $this->zdb->update(Preferences::TABLE);
            $update
                ->set(['val_pref' => (string)TwoFactorAuth::MODE_OPTIONAL])
                ->where(['nom_pref' => 'pref_2fa_mode']);
            $this->zdb->execute($update);
            $this->report->warning(_T('Two-factor authentication remains optional: the mandatory policy that was stored did not apply. It can be chosen from the security settings.'));
        }

        //last: an interrupted upgrade still knows which flags were on
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_feature_flags']);
        $this->zdb->execute($delete);
    }

    /**
     * Was the flag allowing mandatory two-factor policies on?
     *
     * It came from the environment, from the GALETTE_FEATURE_FLAGS constant, or
     * from the database when that constant was not declared.
     *
     * @param string $stored Flags stored in database, comma separated
     */
    private function hadMandatoryTwoFactor(string $stored): bool
    {
        $environment = array_merge(getenv(), $_ENV);
        foreach (['GALETTE_FEATURE_TWO_FACTOR_REQUIRED', 'GALETTE_FEATURE_TWO-FACTOR-REQUIRED'] as $name) {
            if (in_array($environment[$name] ?? null, ['1', 'true', 'on'], strict: true)) {
                return true;
            }
        }

        $flags = defined('GALETTE_FEATURE_FLAGS') ? constant('GALETTE_FEATURE_FLAGS') : explode(',', $stored);
        return is_array($flags)
            && in_array(
                'two-factor-required',
                array_map(static fn(mixed $flag): string => strtolower(trim((string)$flag)), $flags),
                strict: true
            );
    }
}
