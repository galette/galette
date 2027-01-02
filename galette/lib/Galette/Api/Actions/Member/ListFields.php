<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions\Member;

use Galette\Api\Actions\AbstractAction;
use Galette\Api\Actions\Me;
use Galette\Controllers\Attributes\Route;
use Galette\Core\I18n;
use Galette\Core\Login;
use Galette\Defaults\MembersFields;
use Galette\Webhooks\Payload\MemberNormalizer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use function Safe\preg_replace;

/**
 * Fields of members
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListFields extends AbstractAction
{
    private const string ORIGINAL_LANGUAGE = 'en_US';

    /**
     * Constructor
     *
     * @param Login            $login      Login of the token owner
     * @param MemberNormalizer $normalizer Members normalizer
     * @param I18n             $i18n       I18n
     */
    public function __construct(
        private readonly Login $login,
        private readonly MemberNormalizer $normalizer,
        private readonly I18n $i18n
    ) {
    }

    /**
     * List the fields of a member the token owner may be sent
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.members.fields', pattern: '/members/fields', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        //read again: the ones of the configuration may have been translated before the token owner was known
        $translated = MembersFields::get();
        $language = $this->i18n->getID();
        $this->i18n->changeLanguage(self::ORIGINAL_LANGUAGE);
        $original = MembersFields::get();
        $this->i18n->changeLanguage($language);

        $data = [];
        foreach ($this->normalizer->describe($this->login->getAccessLevel(), Me::DUES) as $field) {
            $column = $field['column'];
            $data[] = [
                'name' => $field['name'],
                'label' => $this->getLabel((string)$original[$column]['label']),
                'translated_label' => $this->getLabel((string)$translated[$column]['label']),
                'type' => $field['type'],
                'category' => [
                    'id' => $field['category']['id'],
                    'label' => $this->getLabel($field['category']['label']),
                    'translated_label' => $this->getLabel(_T($field['category']['label'], nt: false))
                ]
            ];
        }
        return $this->json($response, ['data' => $data]);
    }

    /**
     * Get a label without the colon forms end it with
     *
     * @param string $label Label, as forms display it
     */
    private function getLabel(string $label): string
    {
        return preg_replace('/[\s\x{00A0}\x{202F}]*:$/u', '', trim($label));
    }
}
