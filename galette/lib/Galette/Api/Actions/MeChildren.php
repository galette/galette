<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Api\Actions;

use ArrayObject;
use Galette\Controllers\Attributes\Route;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Preferences;
use Galette\Access\Ownership;
use Galette\Entity\Adherent;
use Galette\Filters\MembersList;
use Galette\Webhooks\Payload\MemberNormalizer;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Predicate\In;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Children of the token owner
 *
 * As on their cards in the web interface, members see the state of the dues
 * of their children.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MeChildren extends AbstractAction
{
    /**
     * Constructor
     *
     * @param Db               $zdb         Database
     * @param Login            $login       Login of the token owner
     * @param Preferences      $preferences Preferences
     * @param MemberNormalizer $normalizer  Members normalizer
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly Login $login,
        private readonly Preferences $preferences,
        private readonly MemberNormalizer $normalizer
    ) {
    }

    /**
     * List children of the token owner, by name
     *
     * Query parameters: page, per_page (up to 100).
     *
     * @param Request  $request  Request
     * @param Response $response Response
     */
    #[Route(name: 'api.me.children', pattern: '/me/children', methods: ['GET'])]
    public function __invoke(Request $request, Response $response): Response
    {
        $pagination = $this->getPagination($request);
        if ($pagination === null) {
            return $this->invalidPagination($response);
        }
        [$page, $per_page] = $pagination;
        $known = [...$this->normalizer->getFields(), 'can_edit'];
        $fields = $this->getFields($request, $known);
        if ($fields === false) {
            return $this->invalidFields($response, $known);
        }

        $filters = new MembersList($this->preferences);
        $this->paginate($filters, $page, $per_page);
        $where = new In(
            Adherent::PK,
            (new Ownership($this->zdb))->childrenOf((int)$this->login->id)
        );

        $count = $this->zdb->select(Adherent::TABLE);
        $count->columns(['count' => new Expression('COUNT(*)')])->where($where);
        $total = (int)$this->zdb->executeRow($count)->count;
        //brings a page past the last one back to the last one
        $filters->setCounter($total);

        $select = $this->zdb->select(Adherent::TABLE);
        $select->where($where)->order(['nom_adh', 'prenom_adh', Adherent::PK]);
        $filters->setLimits($select);

        /** @var iterable<ArrayObject<string, mixed>> $rows */
        $rows = $this->zdb->execute($select);
        //a parent sees each of their children; whether they can change it depends on the link
        $editable = array_fill_keys(
            (new Ownership($this->zdb))->childrenIds((int)$this->login->id, write: true),
            value: true
        );
        $data = [];
        foreach ($this->normalizer->normalizeList($rows, $this->login->getAccessLevel(), Me::DUES) as $child) {
            $child['can_edit'] = isset($editable[$child['id']]);
            $data[] = $this->only($child, $fields);
        }

        return $this->listPage(
            response: $response,
            filters: $filters,
            data: $data,
            total: $total,
            page: $page,
            per_page: $per_page
        );
    }
}
