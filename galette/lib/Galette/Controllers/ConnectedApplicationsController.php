<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use DI\Attribute\Inject;
use Galette\Controllers\Attributes\Route;
use Galette\OAuth\Consents;
use Galette\OAuth\OpenIdProvider;
use Galette\OAuth\ServerFactory;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;

/**
 * Applications a member gave an access to
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ConnectedApplicationsController extends AbstractController
{
    #[Inject]
    protected ServerFactory $server_factory;
    #[Inject]
    protected Consents $consents;

    /**
     * List the applications of the logged in member
     */
    #[Route(
        name: 'connectedApplications',
        pattern: '/oauth/connected',
        methods: ['GET'],
        extensions: [ServerFactory::EXTENSION]
    )]
    public function list(Request $request, Response $response): Response
    {
        $this->view->render(
            $response,
            'pages/connected_applications.html.twig',
            [
                'page_title' => _T('Connected applications'),
                'applications' => $this->consents->getList($this->getMemberId($request)),
                'scopes_labels' => OpenIdProvider::describeScopes()
            ]
        );
        return $response;
    }

    /**
     * Take what an application has been given back
     *
     * @param int $id Application id
     */
    #[Route(
        name: 'doDisconnectApplication',
        pattern: '/oauth/connected/{id:\d+}/disconnect',
        methods: ['POST'],
        extensions: [ServerFactory::EXTENSION]
    )]
    public function disconnect(Request $request, Response $response, int $id): Response
    {
        $id_adh = $this->getMemberId($request);
        foreach ($this->consents->getList($id_adh) as $application) {
            if ($application['client']->getId() === $id) {
                $this->consents->revoke($id, $id_adh);
                $name = $application['client']->getName();
                $this->history->add(_T('Application disconnected'), $name);
                return $this->redirect(
                    response: $response,
                    redirect_url: $this->routeparser->urlFor('connectedApplications'),
                    successes: [
                        //messages are displayed as HTML
                        htmlspecialchars(sprintf(
                            //TRANS: %1$s is the name of an application
                            _T('%1$s no longer has any access to your account.'),
                            $name
                        ))
                    ]
                );
            }
        }
        throw new HttpNotFoundException($request);
    }

    /**
     * Get the id of the logged in member
     *
     * @param Request $request Request
     *
     * @throws HttpNotFoundException When no application can be connected
     */
    private function getMemberId(Request $request): int
    {
        if ($this->login->isSuperAdmin() || $this->login->id === null) {
            throw new HttpNotFoundException($request);
        }
        return (int)$this->login->id;
    }
}
