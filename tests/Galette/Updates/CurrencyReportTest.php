<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Updates;

use Galette\Core\Preferences;
use Galette\Tests\GaletteTestCase;
use Galette\Updater\AbstractUpdater;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Request to choose a currency in the update report (2.00 upgrade script)
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class CurrencyReportTest extends GaletteTestCase
{
    /**
     * Stored currencies, null when there is no such preference yet
     *
     * @return array<string, array{stored: ?string, asked: bool}>
     */
    public static function currenciesProvider(): array
    {
        return [
            'no preference' => ['stored' => null, 'asked' => true],
            'not set' => ['stored' => '', 'asked' => true],
            'set' => ['stored' => 'CHF', 'asked' => false],
        ];
    }

    /**
     * The currency is asked for when it is not set
     *
     * @param ?string $stored Stored currency
     * @param bool    $asked  Is the currency asked for?
     */
    #[DataProvider('currenciesProvider')]
    public function testReport(?string $stored, bool $asked): void
    {
        $delete = $this->zdb->delete(Preferences::TABLE);
        $delete->where(['nom_pref' => 'pref_currency']);
        $this->zdb->execute($delete);
        if ($stored !== null) {
            $insert = $this->zdb->insert(Preferences::TABLE);
            $insert->values(['nom_pref' => 'pref_currency', 'val_pref' => $stored]);
            $this->zdb->execute($insert);
        }

        include_once GALETTE_BASE_PATH . 'install/scripts/upgrade-to-2.00.php';
        $updater = new \Galette\Updates\UpgradeTo200();
        $zdb = new \ReflectionProperty($updater, 'zdb');
        $zdb->setValue($updater, $this->zdb);
        $post_update = new \ReflectionMethod($updater, 'postUpdate');
        $this->assertTrue($post_update->invoke($updater));

        $warnings = array_filter(
            $updater->getReport(),
            fn(array $entry): bool => $entry['type'] === AbstractUpdater::REPORT_WARNING
                && str_contains($entry['message'], 'currency')
        );
        $this->assertCount($asked ? 1 : 0, $warnings);
    }
}
