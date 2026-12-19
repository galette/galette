<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteTest1Plugin;

use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Interfaces\DynamicsInterface;

/**
 * An object of the test plugin getting dynamic fields from a trait of the plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class NestedThing implements DynamicsInterface
{
    use ThingFields;

    /** @var array<string> */
    private array $errors = [];

    /**
     * Constructor
     *
     * @param Db          $zdb         Database instance
     * @param Login       $login       Login instance
     * @param Preferences $preferences Preferences instance
     * @param ?int        $id          Thing identifier
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly ?int $id = null
    ) {
    }

    /**
     * Get login dynamic fields are checked against
     */
    private function getDynamicsLogin(): Login
    {
        return $this->login;
    }

    /**
     * Get preferences uploaded files are checked against
     */
    private function getDynamicsPreferences(): Preferences
    {
        return $this->preferences;
    }
}
