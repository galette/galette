<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Helpers;

use Galette\Tests\Fixtures\ExposedChecks;
use Galette\Tests\GaletteTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Shared checks helper tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ChecksHelperTest extends GaletteTestCase
{
    /**
     * Test posted values reading
     */
    public function testGetPostedValue(): void
    {
        $checked = new ExposedChecks();
        $values = [
            'name' => '  Durand ',
            'count' => 3,
            'list' => [' a '],
            'empty' => '',
            'null' => null,
        ];

        $this->assertSame('Durand', $checked->getPostedValue('name', $values));
        $this->assertSame(3, $checked->getPostedValue('count', $values));
        $this->assertSame([' a '], $checked->getPostedValue('list', $values));
        $this->assertSame('', $checked->getPostedValue('empty', $values));
        $this->assertNull($checked->getPostedValue('null', $values));
        $this->assertNull($checked->getPostedValue('missing', $values));
    }

    /**
     * Test posted amounts reading
     */
    public function testGetPostedAmount(): void
    {
        $checked = new ExposedChecks();
        $this->assertSame('12.5', $checked->getPostedAmount('12,5'));
        $this->assertSame('12.5', $checked->getPostedAmount('12.5'));
        $this->assertSame('42', $checked->getPostedAmount(42));
        $this->assertSame('', $checked->getPostedAmount(value: null));
    }

    /**
     * Positive numbers
     *
     * @return array<string, array{mixed, bool}>
     */
    public static function positiveNumbersProvider(): array
    {
        return [
            'integer' => [3, true],
            'numeric string' => ['3', true],
            'decimal' => ['0.5', true],
            'zero' => [0, false],
            'zero string' => ['0', false],
            'negative' => [-1, false],
            'empty' => ['', false],
            'text' => ['three', false],
            'null' => [null, false],
        ];
    }

    /**
     * Test positive numbers
     *
     * @param mixed $value    Posted value
     * @param bool  $expected Expected result
     */
    #[DataProvider('positiveNumbersProvider')]
    public function testIsPositiveNumber(mixed $value, bool $expected): void
    {
        $this->assertSame($expected, (new ExposedChecks())->isPositiveNumber($value));
    }

    /**
     * Test mandatory field error
     */
    public function testMandatoryFieldError(): void
    {
        $this->assertSame(
            '- Mandatory field <a href="#photo_new">Picture</a> empty.',
            (new ExposedChecks())->mandatoryFieldError('Picture', 'photo_new')
        );
    }

    /**
     * Test check result
     */
    public function testGetCheckResult(): void
    {
        $checked = new ExposedChecks();

        $this->assertTrue($checked->getCheckResult(quiet: false, errors_log: 'Thing has errors', success_log: 'Thing checked.'));
        $this->expectNoLogEntry();

        $checked->errors = ['- First error', '- Second error'];
        $this->assertSame(
            ['- First error', '- Second error'],
            $checked->getCheckResult(quiet: false, errors_log: 'Thing has errors', success_log: 'Thing checked.')
        );
        $this->expectLogEntry(\Analog\Analog::ERROR, 'Thing has errors');

        //errors of values checked again are only an information
        $this->assertSame(
            ['- First error', '- Second error'],
            $checked->getCheckResult(quiet: true, errors_log: 'Thing has errors', success_log: 'Thing checked.')
        );
        $this->expectLogEntry(\Analog\Analog::INFO, 'Thing has errors');
        $this->expectNoLogEntry();
    }
}
