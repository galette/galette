<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Galette\Entity\Adherent;
use Laminas\Db\Sql\Predicate\Expression as PredicateExpression;
use Throwable;

use function Safe\strtotime;

/**
 * Invitations a parent sends to an email address, for its member to become a parent of their child
 *
 * An invitation grants nothing: no access rule reads this table. The invited
 * member becomes a parent when they accept, if whoever invited them still can
 * change the child.
 *
 * Whoever invites is never told whether a member has the address: an
 * invitation is kept the same way when nobody can answer it, and is listed by
 * its address only.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ParentInvitations
{
    public const string TABLE = 'members_parents_invitations';
    public const string PK = 'id_invitation';

    /** How long an invitation waits for an answer, in days */
    public const int VALIDITY = 30;
    /** Invitations that can wait at the same time for one child */
    public const int MAX_PENDING = 5;
    /** Prefix of the cookie that hides an invitation from the pages it is announced on */
    public const string COOKIE = 'galette_parent_invitation_';

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private readonly Db $zdb)
    {
    }

    /**
     * Does a member have a family to look at: children, or invitations received or sent?
     *
     * @param int $member_id Member identifier
     */
    public function concerns(int $member_id): bool
    {
        if ($member_id === 0) {
            return false;
        }
        $children = $this->zdb->select(Adherent::PARENTS_TABLE);
        $children->columns(['id_parent'])->where(['id_parent' => $member_id])->limit(1);
        if ($this->zdb->execute($children)->count() > 0) {
            return true;
        }
        return $this->getReceived($member_id) !== [] || $this->getSent($member_id) !== [];
    }

    /**
     * Are there already too many invitations waiting for a child?
     *
     * @param int $child_id Child identifier
     */
    public function isFull(int $child_id): bool
    {
        return count($this->getList([Adherent::PK => $child_id])) >= self::MAX_PENDING;
    }

    /**
     * Invite whoever has an email address to become a parent of a child
     *
     * The invitation is kept in every case. Only the active member who has
     * this address can answer it, if there is exactly one and if they can be a
     * parent of the child: not one already, not attached to a parent
     * themselves... The caller answers the same in every case, and checks that
     * the inviter is allowed to invite.
     *
     * @param Adherent $child      Child
     * @param int      $inviter_id Identifier of the parent who invites
     * @param string   $email      Exact email address of the invited member
     * @param bool     $can_edit   Whether the invited member will be allowed to change the child
     *
     * @return ?int Identifier of the invited member, to tell them; null when nobody is to be told:
     *              nobody can answer, or the address is already invited for this child
     */
    public function invite(Adherent $child, int $inviter_id, string $email, bool $can_edit): ?int
    {
        $child_id = (int)$child->id;
        $email = mb_strtolower(trim($email));
        if ($child_id === 0 || $email === '' || $this->isFull($child_id)) {
            return null;
        }
        if ($this->getList([Adherent::PK => $child_id, 'email' => $email]) !== []) {
            return null;
        }

        $invited_id = $this->getMemberId($email);
        if ($invited_id !== null && !$this->canAnswer($child, $inviter_id, $invited_id)) {
            $invited_id = null;
        }

        $insert = $this->zdb->insert(self::TABLE);
        $insert->values([
            Adherent::PK    => $child_id,
            'email'         => $email,
            'id_parent'     => $invited_id,
            'id_inviter'    => $inviter_id,
            'can_edit'      => $can_edit,
            'creation_date' => date('Y-m-d H:i:s')
        ]);
        $this->zdb->execute($insert);
        return $invited_id;
    }

    /**
     * Get invitations a member has received, the oldest first
     *
     * @param int $parent_id Identifier of the invited member
     *
     * @return list<array{id: int, child: int, email: string, parent: ?int, inviter: int, can_edit: bool, expiration: string}>
     */
    public function getReceived(int $parent_id): array
    {
        return $this->getList(['id_parent' => $parent_id]);
    }

    /**
     * Get invitations to tell the logged in member about, the oldest first
     *
     * Members are named: this is all the invited member learns about them.
     *
     * @param Login                $login     Logged in member
     * @param array<string, mixed> $dismissed Cookies: an invitation that has been hidden has its own
     *
     * @return list<array{id: int, child: string, inviter: string, can_edit: bool, expiration: string}>
     */
    public function getAnnounced(Login $login, array $dismissed = []): array
    {
        if (!$login->isLogged() || $login->isSuperAdmin() || (int)$login->id <= 0) {
            return [];
        }

        $received = array_filter(
            $this->getReceived((int)$login->id),
            static fn(array $invitation): bool => !isset($dismissed[self::COOKIE . $invitation['id']])
        );
        if ($received === []) {
            return [];
        }

        $names = Adherent::getSNames(
            $this->zdb,
            array_merge(array_column($received, 'child'), array_column($received, 'inviter'))
        );
        $announced = [];
        foreach ($received as $invitation) {
            $announced[] = [
                'id'         => $invitation['id'],
                'child'      => trim($names[$invitation['child']] ?? ''),
                'inviter'    => trim($names[$invitation['inviter']] ?? ''),
                'can_edit'   => $invitation['can_edit'],
                'expiration' => $invitation['expiration']
            ];
        }
        return $announced;
    }

    /**
     * Get invitations a member has sent and that are still waiting, the oldest first
     *
     * @param int $inviter_id Identifier of the parent who invited
     *
     * @return list<array{id: int, child: int, email: string, parent: ?int, inviter: int, can_edit: bool, expiration: string}>
     */
    public function getSent(int $inviter_id): array
    {
        return $this->getList(['id_inviter' => $inviter_id]);
    }

    /**
     * Accept an invitation: the invited member becomes a parent of the child
     *
     * The invitation is dropped in any case. It is refused when whoever sent
     * it can no longer change the child, or when members cannot be attached
     * anymore.
     *
     * @param int      $id        Invitation identifier
     * @param int      $parent_id Identifier of the invited member
     * @param Adherent $child     Member to load the child into
     *
     * @return bool Whether the member is now a parent of the child
     */
    public function accept(int $id, int $parent_id, Adherent $child): bool
    {
        $invitation = $this->getList([self::PK => $id, 'id_parent' => $parent_id])[0] ?? null;
        if ($invitation === null || !$child->load($invitation['child'])) {
            return false;
        }

        $this->zdb->beginTransaction();
        try {
            //only once: an invitation answered twice at the same time attaches nothing more
            $accepted = $this->remove([self::PK => $id, 'id_parent' => $parent_id])
                && ($child->getStoredParentsRights()[$invitation['inviter']] ?? false)
                && $child->addParent($parent_id, $invitation['can_edit']);
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            throw $e;
        }
        return $accepted;
    }

    /**
     * Refuse an invitation
     *
     * @param int $id        Invitation identifier
     * @param int $parent_id Identifier of the invited member
     *
     * @return bool Whether there was an invitation
     */
    public function refuse(int $id, int $parent_id): bool
    {
        $this->cleanExpired();
        return $this->remove([self::PK => $id, 'id_parent' => $parent_id]);
    }

    /**
     * Cancel an invitation, for whoever sent it
     *
     * @param int $id         Invitation identifier
     * @param int $inviter_id Identifier of the parent who invited
     *
     * @return bool Whether there was an invitation
     */
    public function cancel(int $id, int $inviter_id): bool
    {
        $this->cleanExpired();
        return $this->remove([self::PK => $id, 'id_inviter' => $inviter_id]);
    }

    /**
     * Get the date an invitation expires on
     *
     * @param ?string $creation_date When it has been sent, now per default
     */
    public static function getExpirationDate(?string $creation_date = null): string
    {
        return date('Y-m-d', strtotime($creation_date ?? 'now') + self::VALIDITY * 86400);
    }

    /**
     * Can a member answer an invitation to become a parent of a child?
     *
     * @param Adherent $child      Child
     * @param int      $inviter_id Identifier of the parent who invites
     * @param int      $invited_id Identifier of the member who has the invited address
     */
    private function canAnswer(Adherent $child, int $inviter_id, int $invited_id): bool
    {
        $child_id = (int)$child->id;
        return $invited_id !== $child_id
            && $invited_id !== $inviter_id
            && !in_array($invited_id, $child->getStoredParentIds(), strict: true)
            && $child->canHaveParent($invited_id)
            //once per member, whatever the case of the address
            && $this->getList([Adherent::PK => $child_id, 'id_parent' => $invited_id]) === [];
    }

    /**
     * Get the identifier of the only active member who has an email address
     *
     * @param string $email Email address, in lower case
     */
    private function getMemberId(string $email): ?int
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->columns([Adherent::PK, 'activite_adh'])
            ->where(new PredicateExpression('LOWER(email_adh) = ?', [$email]));
        $rows = iterator_to_array($this->zdb->execute($select), preserve_keys: false);
        if (count($rows) !== 1 || !$rows[0]->activite_adh) {
            return null;
        }
        return (int)$rows[0]->{Adherent::PK};
    }

    /**
     * Get invitations that are still waiting, the oldest first
     *
     * @param array<string, int|string> $where Conditions
     *
     * @return list<array{id: int, child: int, email: string, parent: ?int, inviter: int, can_edit: bool, expiration: string}>
     */
    private function getList(array $where): array
    {
        $this->cleanExpired();
        $select = $this->zdb->select(self::TABLE);
        $select->where($where)->order(['creation_date ASC', self::PK . ' ASC']);
        $list = [];
        foreach ($this->zdb->execute($select) as $row) {
            $list[] = [
                'id'         => (int)$row->{self::PK},
                'child'      => (int)$row->{Adherent::PK},
                'email'      => (string)$row->email,
                'parent'     => $row->id_parent === null ? null : (int)$row->id_parent,
                'inviter'    => (int)$row->id_inviter,
                'can_edit'   => $row->can_edit == 1,
                'expiration' => self::getExpirationDate((string)$row->creation_date)
            ];
        }
        return $list;
    }

    /**
     * Remove invitations
     *
     * @param array<string, int> $where Conditions
     *
     * @return bool Whether some have been removed
     */
    private function remove(array $where): bool
    {
        $delete = $this->zdb->delete(self::TABLE);
        $delete->where($where);
        return $this->zdb->execute($delete)->count() > 0;
    }

    /**
     * Drop invitations that have not been answered in time
     */
    private function cleanExpired(): void
    {
        $delete = $this->zdb->delete(self::TABLE);
        $delete->where->lessThan('creation_date', date('Y-m-d H:i:s', time() - self::VALIDITY * 86400));
        $this->zdb->execute($delete);
    }
}
