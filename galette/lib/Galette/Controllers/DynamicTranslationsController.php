<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Throwable;
use Galette\Controllers\Attributes\Route;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Analog\Analog;
use Galette\Core\L10n;
use Galette\Core\Logs;

/**
 * Galette dynamic translations controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class DynamicTranslationsController extends AbstractController
{
    /**
     * Dynamic fields translations
     *
     * @param ?string $text_orig Original text
     */
    #[Route(
        name: 'dynamicTranslations',
        pattern: '/dynamic-translations[/{text_orig}]',
        methods: ['GET']
    )]
    public function dynamicTranslations(Request $request, Response $response, ?string $text_orig = null): Response
    {
        if ($text_orig == null) {
            $text_orig = $request->getQueryParams()['text_orig'] ?? null;
        }

        return $this->dynamicTranslation($request, $response, $text_orig ?? '');
    }

    /**
     * Dynamic fields translations
     *
     * @param string $text_orig_sum Original text key, or the text itself
     */
    #[Route(
        name: 'dynamicTranslation',
        pattern: '/dynamic-translation/{text_orig_sum}',
        methods: ['GET']
    )]
    public function dynamicTranslation(Request $request, Response $response, string $text_orig_sum): Response
    {
        $params = [
            'page_title'    => _T("Labels translation"),
            'documentation' => 'usermanual/configuration.html#labels-translation'
        ];

        //a single label has been requested
        $requested = $text_orig_sum !== '';

        try {
            $orig = $this->l10n->getStringsToTranslate();
            $text_exists = false;

            if ($text_orig_sum === '') {
                $text_orig_sum = (string)array_key_first($orig);
            }

            $is_core = false;
            if ($text_orig_sum === '') {
                //nothing to translate yet
                $text_trans = [];
                $text_orig = '';
            } elseif (isset($orig[$text_orig_sum]) || isset($orig[L10n::sum($text_orig_sum)])) {
                $sum = isset($orig[$text_orig_sum]) ? $text_orig_sum : L10n::sum($text_orig_sum);
                $text_exists = true;
                $text_trans = $this->l10n->getDynamicTranslations($sum);
                $text_orig = $orig[$sum];
            } else {
                $text_orig = (string)$text_orig_sum;
                $is_core = $this->l10n->isCoreString($text_orig);
                $text_trans = $is_core
                    ? $this->l10n->getCoreTranslations($text_orig)
                    : $this->l10n->getDynamicTranslations(L10n::sum($text_orig));
            }

            if ($requested && $text_orig !== '') {
                $params['page_title'] = str_replace('%s', $text_orig, _T("Translate '%s'"));
            }

            $params['exists'] = $text_exists;
            $params['core'] = $is_core;
            $params['orig'] = $orig;
            $params['trans'] = $text_trans;
            $params['text_orig'] = $text_orig;
        } catch (Throwable $e) {
            Logs::exception($e, 'An error occurred retrieving l10n entries', Analog::WARNING);
        }

        $params['mode'] = $this->isAjax($request) ? 'ajax' : '';

        // display page
        $this->view->render(
            $response,
            'pages/configuration_dynamic_translations.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Do dynamic fields translations
     */
    #[Route(
        name: 'editDynamicTranslation',
        pattern: '/dynamic-translations',
        methods: ['POST']
    )]
    public function doDynamicTranslations(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        if (isset($post['redirect_uri'])) {
            $redirect_url = $post['redirect_uri'];
            unset($post['redirect_uri']);
        } else {
            $redirect_url = $this->routeparser->urlFor(
                'dynamicTranslations',
                [],
                ['text_orig' => $post['text_orig']]
            );
        }
        $error_detected = [];
        $success_detected = [];

        if (isset($post['trans']) && isset($post['text_orig']) && $this->l10n->isCoreString($post['text_orig'])) {
            $error_detected[] = sprintf(
                //TRANS: parameter is the label
                _T('Label `%1$s` is translated by Galette, it cannot be translated here.'),
                $post['text_orig']
            );
        } elseif (isset($post['trans']) && isset($post['text_orig'])) {
            $error_detected = $this->storeTranslations($post);

            if (count($error_detected) === 0) {
                $success_detected[] = _T("Labels has been successfully translated!");
            }
        }

        return $this->redirect(
            response: $response,
            redirect_url: $redirect_url,
            successes: $success_detected,
            errors: $error_detected
        );
    }

    /**
     * Store dynamic translations of a label
     *
     * @param array<string,mixed> $post Posted data
     *
     * @return array<string> Errors
     */
    private function storeTranslations(array $post): array
    {
        $error_detected = [];
        if (isset($post['new']) && $post['new'] == 'true') {
            //create translation if it does not exist yet
            $res = $this->l10n->addDynamicTranslation(
                $post['text_orig']
            );
            if (!$res) {
                $error_detected[] = sprintf(
                    //TRANS: first parameter is the label, second parameter is the language ID
                    _T('An error occurred saving label `%1$s` for language `%2$s`'),
                    $post['text_orig'],
                    $this->i18n->getLongID()
                );
            }
        }

        // Validate form
        foreach ($post as $key => $value) {
            if (str_starts_with((string)$key, 'text_trans_')) {
                $trans_lang = substr((string)$key, 11);
                $trans_lang = str_replace('_utf8', '.utf8', $trans_lang);
                $res = $this->l10n->updateDynamicTranslation(
                    $post['text_orig'],
                    $trans_lang,
                    $value
                );
                if (!$res) {
                    $error_detected[] = sprintf(
                        //TRANS: first parameter is the label, second parameter is the language ID
                        _T('An error occurred saving label `%1$s` for language `%2$s`'),
                        $post['text_orig'],
                        $trans_lang
                    );
                }
            }
        }

        return $error_detected;
    }
}
