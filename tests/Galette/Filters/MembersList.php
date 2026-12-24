<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Filters;

use Galette\Tests\GaletteTestCase;

/**
 * Members filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MembersList extends GaletteTestCase
{
    /**
     * Test the selected members are reduced to positive integers
     */
    public function testSelectedSanitized(): void
    {
        $filters = new \Galette\Filters\MembersList();
        $this->assertSame([], $filters->selected);

        $filters->selected = [1, 2, 3];
        $this->assertSame([1, 2, 3], $filters->selected);

        //a posted selection is reduced to positive integers; crafted array
        //elements, duplicates and non-positive ids are dropped so nothing but
        //identifiers can reach a query
        $filters->selected = ['2', 0, -1, ['(SELECT 1)' => 'literal'], 2, 3]; //@phpstan-ignore assign.propertyType
        $this->assertSame([2, 3], $filters->selected);

        //a non-array value is refused and the previous selection kept
        $filters->selected = 'not-an-array'; //@phpstan-ignore assign.propertyType
        $this->assertSame([2, 3], $filters->selected);
        $this->expectLogEntry(
            \Analog\Analog::WARNING,
            '[MembersList] Value for property `selected` should be an array (string given)'
        );
    }
}
