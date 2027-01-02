<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Plugin;

use Galette\Api\Actions\AbstractAction;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Plugins;
use Galette\Core\Plugins\ApiProviderInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Plugins that have endpoints
 *
 * What applications read to know which plugins they can rely on: the others
 * are not listed, whether they are installed or not.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListPlugins extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Plugins $plugins Plugins
     */
    public function __construct(private readonly Plugins $plugins)
    {
    }

    /**
     * List plugins that have endpoints, with the version of their answers
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.plugins', pattern: '/plugins', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $data = [];
        foreach ($this->plugins->getProviders(ApiProviderInterface::class) as $module_id => $plugin) {
            $module = $this->plugins->getModule($module_id);
            if ($module['route'] === null) {
                continue;
            }
            $data[] = [
                //what their endpoints are served under: /plugins/{id}
                'id' => $module['route'],
                'name' => $module['name'],
                'version' => $module['version'],
                'api' => $plugin->getApiVersion()
            ];
        }
        return $this->json($response, ['data' => $data]);
    }
}
