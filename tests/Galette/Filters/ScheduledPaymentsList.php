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
 * Scheduled payments filters tests class
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ScheduledPaymentsList extends GaletteTestCase
{
    /**
     * Test the selected scheduled payments are reduced to positive integers
     */
    public function testSelectedSanitized(): void
    {
        $filters = new \Galette\Filters\ScheduledPaymentsList($this->preferences);
        $this->assertSame([], $filters->selected);

        $filters->selected = [4, 5];
        $this->assertSame([4, 5], $filters->selected);

        //a posted selection is reduced to positive integers; crafted array
        //elements, duplicates and non-positive ids are dropped so nothing but
        //identifiers can reach a query
        $filters->selected = ['5', 0, -1, ['(SELECT 1)' => 'literal'], 5, 6]; //@phpstan-ignore assign.propertyType
        $this->assertSame([5, 6], $filters->selected);

        //a non-array value yields an empty selection
        $filters->selected = 'not-an-array'; //@phpstan-ignore assign.propertyType
        $this->assertSame([], $filters->selected);
    }
}
