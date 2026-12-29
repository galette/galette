<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Access;

use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Entity\Adherent;
use Laminas\Db\Sql\Predicate\In;
use Laminas\Db\Sql\Predicate\Operator;
use Laminas\Db\Sql\Predicate\PredicateSet;
use Laminas\Db\Sql\Select;

/**
 * Members a user owns: themselves, and their children.
 *
 * This is the only place that knows how a child is attached to a parent.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class Ownership
{
    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Does login own a stored member?
     *
     * @param Login $login     Login
     * @param int   $member_id Member identifier
     */
    public function owns(Login $login, int $member_id): bool
    {
        $login_id = (int)$login->id;
        if ($login_id <= 0 || $member_id <= 0) {
            return false;
        }
        if ($member_id === $login_id) {
            return true;
        }

        $select = $this->childrenOf($login_id);
        $select->where([Adherent::PK => $member_id]);
        return $this->zdb->execute($select)->count() > 0;
    }

    /**
     * Does login own a member, as it is in memory?
     *
     * To use rather than owns() on a member that is being created or edited:
     * its parent may not be stored yet.
     *
     * @param Login    $login  Login
     * @param Adherent $member Member
     */
    public function ownsMember(Login $login, Adherent $member): bool
    {
        $login_id = (int)$login->id;
        if ($login_id <= 0) {
            return false;
        }
        if ($member->id !== null && (int)$member->id === $login_id) {
            return true;
        }
        return in_array($login_id, $member->getParentIds(), strict: true);
    }

    /**
     * Get identifiers of the members login owns
     *
     * @param Login $login Login
     *
     * @return array<int>
     */
    public function ownedIds(Login $login): array
    {
        $login_id = (int)$login->id;
        if ($login_id <= 0) {
            return [];
        }
        return [$login_id, ...$this->childrenIds($login_id)];
    }

    /**
     * Get identifiers of the children of a member
     *
     * @param int $parent_id Parent identifier
     *
     * @return array<int>
     */
    public function childrenIds(int $parent_id): array
    {
        $ids = [];
        foreach ($this->zdb->execute($this->childrenOf($parent_id)) as $row) {
            $ids[] = (int)$row->{Adherent::PK};
        }
        return $ids;
    }

    /**
     * Identifiers of the children of a member, to use as a subquery
     *
     * @param int $parent_id Parent identifier
     */
    public function childrenOf(int $parent_id): Select
    {
        $select = $this->zdb->select(Adherent::PARENTS_TABLE, 'children');
        $select->columns([Adherent::PK])->where(['children.id_parent' => $parent_id]);
        return $select;
    }

    /**
     * Restriction of a query to the members login owns
     *
     * @param Login  $login  Login
     * @param string $column Member identifier column, with its table alias
     */
    public function predicate(Login $login, string $column): PredicateSet
    {
        $login_id = (int)$login->id;
        return new PredicateSet(
            [
                new Operator($column, Operator::OPERATOR_EQUAL_TO, $login_id),
                new In($column, $this->childrenOf($login_id))
            ],
            PredicateSet::OP_OR
        );
    }
}
