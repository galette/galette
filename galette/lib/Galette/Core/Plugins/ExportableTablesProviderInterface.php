<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

/**
 * Exportable tables provider interface
 *
 * Tables of plugins cannot be exported from the exports page, unless the
 * plugin declares them.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface ExportableTablesProviderInterface
{
    /**
     * Get the tables of the plugin that can be exported
     *
     * Only declare management data; never settings, tokens nor credentials.
     * Core tables are ignored: Galette has its own rules for them.
     *
     * @return array<ExportableTable>
     */
    public function getExportableTables(): array;
}
