<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

/**
 * A plugin table that can be exported from the exports page
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class ExportableTable
{
    /**
     * Constructor
     *
     * @param string        $name             Table name, without Galette prefix
     * @param string        $permission       Permission required to export the table, "domain:action";
     *                                        it must be granted on all groups, as the table is
     *                                        exported as a whole
     * @param array<string> $excluded_columns Columns that must not be exported
     */
    public function __construct(
        public string $name,
        public string $permission,
        public array $excluded_columns = []
    ) {
    }
}
