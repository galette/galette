<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Galette\DynamicFields\Date;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Texts;
use Galette\Repository\Members;
use Galette\Repository\PdfModels;

/**
 * Galette main controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class AdminToolsController extends AbstractController
{
    /**
     * Administration tools page
     */
    #[Route(
        name: 'adminTools',
        pattern: '/admin-tools',
        methods: ['GET']
    )]
    public function adminTools(Response $response): Response
    {
        $params = [
            'page_title'        => _T('Administration tools'),
            'documentation'     => 'usermanual/avancee.html#administration-tools'
        ];

        // display page
        $this->view->render(
            $response,
            'pages/admintools.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Process Administration tools
     */
    #[Route(
        name: 'doAdminTools',
        pattern: '/admin-tools',
        methods: ['POST']
    )]
    public function process(
        Request $request,
        Response $response,
        Texts $texts,
        PdfModels $models,
        Members $members,
    ): Response {
        $post = $this->getPostedData($request);

        $error_detected = [];
        $success_detected = [];

        if (isset($post['inittexts'])) {
            //proceed emails texts reinitialization
            $this->addResult(
                res: $texts->installInit(check_first: false),
                success: _T("Texts has been successfully reinitialized."),
                error: _T("An error occurred reinitializing texts :("),
                successes: $success_detected,
                errors: $error_detected
            );
        }

        if (isset($post['initfields'])) {
            //proceed fields configuration reinitialization
            $this->addResult(
                res: $this->fields_config->installInit(),
                success: _T("Fields configuration has been successfully reinitialized."),
                error: _T("An error occurred reinitializing fields configuration :("),
                successes: $success_detected,
                errors: $error_detected
            );
        }

        if (isset($post['initpdfmodels'])) {
            //proceed emails texts reinitialization
            $this->addResult(
                res: $models->installInit(check_first: false),
                success: _T("PDF models has been successfully reinitialized."),
                error: _T("An error occurred reinitializing PDF models :("),
                successes: $success_detected,
                errors: $error_detected
            );
        }

        if (isset($post['emptylogins'])) {
            //proceed empty logins and passwords
            //those cannot be null
            $res = $members->emptylogins();
            if ($res === true) {
                $success_detected[] = sprintf(
                    //TRANS: parameter is the number of processed members
                    _T('Logins and passwords have been successfully filled (%1$s processed).'),
                    $members->getCount()
                );
            } else {
                $error_detected[] = _T("An error occurred filling empty logins and passwords :(");
            }
        }

        if (isset($post['dynamicdates'])) {
            //proceed dynamic dates fix
            $this->addResult(
                res: Date::resetLocalizedFormats($this->zdb),
                success: _T("Dynamic dates has been fixed."),
                error: _T("An error occurred fixing dynamic dates :("),
                successes: $success_detected,
                errors: $error_detected
            );
        }

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('adminTools'),
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Add the message matching a tool result
     *
     * @param bool          $res       Tool result
     * @param string        $success   Success message
     * @param string        $error     Error message
     * @param array<string> $successes Success messages
     * @param array<string> $errors    Error messages
     */
    private function addResult(bool $res, string $success, string $error, array &$successes, array &$errors): void
    {
        if ($res === true) {
            $successes[] = $success;
        } else {
            $errors[] = $error;
        }
    }
}
