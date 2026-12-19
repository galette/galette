<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Galette\Controllers\Attributes\Route;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Texts;

/**
 * Galette texts controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class TextController extends AbstractController
{
    /**
     * List texts
     *
     * @param ?string $lang Language
     */
    #[Route(
        name: 'texts',
        pattern: '/texts[/{lang}]',
        methods: ['GET']
    )]
    public function list(
        Request $request,
        Response $response,
        Texts $texts,
        ?string $lang = null
    ): Response {
        $lang ??= $this->i18n->getID();
        $this->checkLang($request, $lang);

        // display page
        $this->view->render(
            $response,
            'pages/configuration_texts.html.twig',
            [
                'page_title'        => _T("Emails content"),
                'reflist'           => $texts->getRefs($lang),
                'langlist'          => $this->i18n->getList(),
                'cur_lang'          => $lang,
                'cur_lang_name'     => $this->i18n->getNameFromId($lang),
                'documentation'     => 'usermanual/configuration.html#emails-contents'
            ]
        );
        return $response;
    }

    /**
     * Change language of listed texts
     */
    #[Route(
        name: 'changeText',
        pattern: '/texts/change',
        methods: ['POST']
    )]
    public function change(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('texts', ['lang' => $post['sel_lang']])
        );
    }

    /**
     * Text edition page
     *
     * @param string $lang Language
     * @param string $ref  Ref code
     */
    #[Route(
        name: 'editText',
        pattern: '/texts/{lang}/{ref}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, Texts $texts, string $lang, string $ref): Response
    {
        $default = $this->getDefault(request: $request, texts: $texts, lang: $lang, ref: $ref);

        $texts->setCurrent($ref);

        // display page
        $this->view->render(
            $response,
            'pages/configuration_text_form.html.twig',
            [
                'page_title'        => $this->getLabel($texts, $ref),
                'texts'             => $texts,
                'cur_lang'          => $lang,
                'cur_lang_name'     => $this->i18n->getNameFromId($lang),
                'cur_ref'           => $ref,
                'mtxt'              => $texts->getTexts($ref, $lang),
                'default'           => [
                    'tsubject'  => $default['tsubject'],
                    'tbody'     => Texts::normalize($default['tbody'])
                ],
                'documentation'     => 'usermanual/configuration.html#emails-contents'
            ]
        );
        return $response;
    }

    /**
     * Store text
     */
    #[Route(
        name: 'storeText',
        pattern: '/texts',
        methods: ['POST']
    )]
    public function store(Request $request, Response $response, Texts $texts): Response
    {
        $post = $this->getPostedData($request);
        $lang = $post['cur_lang'];
        $ref = $post['cur_ref'];
        $this->getDefault(request: $request, texts: $texts, lang: $lang, ref: $ref);

        $texts->setTexts(
            ref: $ref,
            lang: $lang,
            subject: $post['text_subject'],
            body: $post['text_body']
        );

        $message = $texts->getTexts($ref, $lang)->state === Texts::STATE_DEFAULT
            //TRANS: %1$s is the label of an email
            ? _T('Email \'%1$s\' is the same as the default one, and will follow its updates.')
            : _T('Email: \'%1$s\' has been successfully modified.');

        return $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('editText', ['lang' => $lang, 'ref' => $ref]),
            successes: [sprintf($message, $this->getLabel($texts, $ref))]
        );
    }

    /**
     * Confirmation page to go back to the default text
     *
     * @param string $lang Language
     * @param string $ref  Ref code
     */
    #[Route(
        name: 'confirmResetText',
        pattern: '/texts/{lang}/{ref}/reset',
        methods: ['GET']
    )]
    public function confirmReset(
        Request $request,
        Response $response,
        Texts $texts,
        string $lang,
        string $ref
    ): Response {
        $this->getDefault(request: $request, texts: $texts, lang: $lang, ref: $ref);

        $args = ['lang' => $lang, 'ref' => $ref];
        // display page
        $this->view->render(
            $response,
            'modals/confirm_removal.html.twig',
            [
                'mode'          => $this->isAjax($request) ? 'ajax' : '',
                'page_title'    => _T('Back to the default text'),
                'message'       => sprintf(
                    //TRANS: %1$s is the label of an email, %2$s the name of a language
                    _T('Your text for \'%1$s\' (%2$s) will be lost, and the default one used instead.'),
                    $this->getLabel($texts, $ref),
                    $this->i18n->getNameFromId($lang)
                ),
                'approve_text'  => _T('Use the default text'),
                'form_url'      => $this->routeparser->urlFor('resetText', $args),
                'cancel_uri'    => $this->routeparser->urlFor('editText', $args),
                'data'          => ['redirect_uri' => $this->routeparser->urlFor('editText', $args)]
            ]
        );
        return $response;
    }

    /**
     * Go back to the default text
     *
     * @param string $lang Language
     * @param string $ref  Ref code
     */
    #[Route(
        name: 'resetText',
        pattern: '/texts/{lang}/{ref}/reset',
        methods: ['POST']
    )]
    public function reset(
        Request $request,
        Response $response,
        Texts $texts,
        string $lang,
        string $ref
    ): Response {
        $this->getDefault(request: $request, texts: $texts, lang: $lang, ref: $ref);

        $post = $this->getPostedData($request);
        $success = isset($post['confirm']) && $texts->reset($ref, $lang);
        $successes = $success
            //TRANS: %1$s is the label of an email
            ? [sprintf(_T('The default text is used again for email \'%1$s\'.'), $this->getLabel($texts, $ref))]
            : [];
        $errors = $success ? [] : [_T("Removal has not been confirmed!")];

        $redirect = $this->redirect(
            response: $response,
            redirect_url: $this->routeparser->urlFor('editText', ['lang' => $lang, 'ref' => $ref]),
            successes: $successes,
            errors: $errors
        );
        if (($post['ajax'] ?? null) === 'true') {
            return $this->withJson($response, ['success' => $success]);
        }
        return $redirect;
    }

    /**
     * Check a language exists
     *
     * @param string $lang Language
     *
     * @throws HttpNotFoundException
     */
    private function checkLang(Request $request, string $lang): void
    {
        if (!isset($this->i18n->getArrayList()[$lang])) {
            throw new HttpNotFoundException($request);
        }
    }

    /**
     * Get the default text
     *
     * @param string $lang Language
     * @param string $ref  Ref code
     *
     * @return array{tref: string, tsubject: string, tbody: string, tlang: string, tcomment: string}
     *
     * @throws HttpNotFoundException if there is no such text
     */
    private function getDefault(Request $request, Texts $texts, string $lang, string $ref): array
    {
        $this->checkLang($request, $lang);
        return $texts->getDefault($ref, $lang) ?? throw new HttpNotFoundException($request);
    }

    /**
     * Get label of a text, in the language of the user
     *
     * @param string $ref Ref code
     */
    private function getLabel(Texts $texts, string $ref): string
    {
        return $texts->getDefault($ref, $this->i18n->getID())['tcomment'] ?? $ref;
    }
}
