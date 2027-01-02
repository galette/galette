<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core\Plugins;

/**
 * REST API provider interface
 *
 * A plugin implementing it on its main class adds its endpoints to the REST
 * API, under /api/v1/plugins/{route}: actions are looked for in the
 * Api\Actions namespace of the plugin. Applications learn the plugin is there,
 * and which version of its answers it serves, from /api/v1/plugins.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
interface ApiProviderInterface
{
    /**
     * Get the version of the plugin endpoints
     *
     * A positive integer, raised when answers change in a way applications
     * written for the previous one cannot cope with; adding an endpoint or a
     * property does not need it.
     *
     * @return int<1, max>
     */
    public function getApiVersion(): int;
}
