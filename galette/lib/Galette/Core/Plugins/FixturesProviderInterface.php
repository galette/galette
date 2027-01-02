<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

/**
 * Fixtures provider interface
 *
 * Lets `dev:seed-fixtures` fill a plugin with sample data, tied to core
 * fixture members and groups - for end-to-end tests and demonstration.
 *
 * Unlike other provider interfaces, it is not implemented by the plugin main
 * class but by a `Fixtures` class in the plugin namespace: a plugin can ship
 * one while still running on a core that does not know this interface, as
 * nothing else than the command ever loads it.
 *
 * Plugin fixtures require core members and groups. They can be seeded or
 * removed alone, from the plugin id: `dev:seed-fixtures plugin-xxx`
 * cleans then seeds the plugin only, keeping core fixtures in place.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface FixturesProviderInterface
{
    /**
     * Create plugin fixtures
     *
     * Called once core fixtures are created; dates should be relative to the
     * current day, so data never looks outdated.
     *
     * @param FixturesContext $context Fixtures context
     *
     * @return string One line summary of what has been created
     */
    public function seedFixtures(FixturesContext $context): string;

    /**
     * Remove plugin fixtures
     *
     * Called before core fixtures (members, groups) are removed. It must only
     * remove what seedFixtures() creates, whatever the dataset was, and work
     * when nothing has been seeded yet.
     *
     * @param FixturesContext $context Fixtures context
     */
    public function cleanFixtures(FixturesContext $context): void;
}
