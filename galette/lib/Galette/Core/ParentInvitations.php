<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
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
    /** Invitations of one parent that can wait at the same time for one child */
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
     * Can invitations be sent? Only when emails are: addresses are confirmed by email
     *
     * @param Preferences $preferences Preferences
     */
    public static function areOpen(Preferences $preferences): bool
    {
        return $preferences->pref_mail_method != GaletteMail::METHOD_DISABLED;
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
        $invitations = $this->zdb->select(self::TABLE);
        $invitations->columns([self::PK])->limit(1);
        $invitations->where->greaterThanOrEqualTo('creation_date', $this->getOldestDate())
            ->isNull('refusal_date')
            ->nest()->equalTo('id_parent', $member_id)->or->equalTo('id_inviter', $member_id)->unnest();
        return $this->zdb->execute($invitations)->count() > 0;
    }

    /**
     * Has a parent already too many invitations waiting for a child?
     *
     * Each parent has their own count: they only see, and cancel, what they have sent.
     *
     * @param int $child_id   Child identifier
     * @param int $inviter_id Identifier of the parent who invites
     */
    public function isFull(int $child_id, int $inviter_id): bool
    {
        return count($this->getList([Adherent::PK => $child_id, 'id_inviter' => $inviter_id])) >= self::MAX_PENDING;
    }

    /**
     * Invite whoever has an email address to become a parent of a child
     *
     * The invitation is kept in every case, and replaces the one that waited
     * for this address when another parent had sent it, or when no member
     * could answer it. Only the active member who has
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
     *              nobody can answer, or they have already been told
     */
    public function invite(Adherent $child, int $inviter_id, string $email, bool $can_edit): ?int
    {
        $child_id = (int)$child->id;
        $email = mb_strtolower(trim($email));
        if ($child_id === 0 || $email === '') {
            return null;
        }

        $this->cleanExpired();
        if ($this->getList([Adherent::PK => $child_id, 'email' => $email], refused: true) !== []) {
            //they said no: they are not asked again before it expires
            return null;
        }
        $existing = $this->getList([Adherent::PK => $child_id, 'email' => $email])[0] ?? null;
        $told = $existing['parent'] ?? null;
        $own = $existing !== null && $existing['inviter'] === $inviter_id;
        $this->setRight($existing, $inviter_id, $can_edit);
        if ($existing === null ? $this->isFull($child_id, $inviter_id) : $own && $told !== null) {
            return null;
        }

        $invited_id = $this->getMemberId($email);
        if ($invited_id !== null) {
            $answerable = $this->canAnswer(
                child: $child,
                inviter_id: $inviter_id,
                invited_id: $invited_id,
                replaced: $existing['id'] ?? 0
            );
            $invited_id = $answerable ? $invited_id : null;
        }
        if ($own && $invited_id === null) {
            //still nobody to answer
            return null;
        }

        $stored = $this->replace(
            $existing['id'] ?? null,
            [
                Adherent::PK    => $child_id,
                'email'         => $email,
                'id_parent'     => $invited_id,
                'id_inviter'    => $inviter_id,
                'can_edit'      => $can_edit,
                'creation_date' => date('Y-m-d H:i:s')
            ]
        );
        if (!$stored) {
            return null;
        }
        //whoever has already been told is not told twice
        return $invited_id === $told ? null : $invited_id;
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
        if ($this->getMemberId($invitation['email']) !== $parent_id) {
            //the invited address is no longer theirs
            $this->remove([self::PK => $id]);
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
     * It is kept, hidden from both sides, as long as an invitation waits:
     * the address is not invited again for this child in the meantime,
     * whoever asks.
     *
     * @param int $id        Invitation identifier
     * @param int $parent_id Identifier of the invited member
     *
     * @return bool Whether there was an invitation
     */
    public function refuse(int $id, int $parent_id): bool
    {
        $this->cleanExpired();
        $now = date('Y-m-d H:i:s');
        $update = $this->zdb->update(self::TABLE);
        $update->set(['refusal_date' => $now, 'creation_date' => $now])
            ->where([self::PK => $id, 'id_parent' => $parent_id, 'refusal_date' => null]);
        return $this->zdb->execute($update)->count() > 0;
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
        return $this->remove([self::PK => $id, 'id_inviter' => $inviter_id, 'refusal_date' => null]);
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
     * @param int      $replaced   Identifier of the invitation that is replaced, if any
     */
    private function canAnswer(Adherent $child, int $inviter_id, int $invited_id, int $replaced = 0): bool
    {
        $child_id = (int)$child->id;
        return $invited_id !== $child_id
            && $invited_id !== $inviter_id
            && !in_array($invited_id, $child->getStoredParentIds(), strict: true)
            && $child->canHaveParent($invited_id)
            //not who has refused, under whatever address
            && $this->getList([Adherent::PK => $child_id, 'id_parent' => $invited_id], refused: true) === []
            //once per member, whatever the case of the address
            && array_filter(
                $this->getList([Adherent::PK => $child_id, 'id_parent' => $invited_id]),
                static fn(array $invitation): bool => $invitation['id'] !== $replaced
            ) === [];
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
     * @param array<string, int|string> $where   Conditions
     * @param bool                      $refused Get those that have been refused instead
     *
     * @phpstan-impure
     *
     * @return list<array{id: int, child: int, email: string, parent: ?int, inviter: int, can_edit: bool, expiration: string}>
     */
    private function getList(array $where, bool $refused = false): array
    {
        //read on every page: expired ones are dropped when invitations are sent or answered
        $select = $this->zdb->select(self::TABLE);
        $select->where($where)->order(['creation_date ASC', self::PK . ' ASC']);
        $select->where->greaterThanOrEqualTo('creation_date', $this->getOldestDate());
        if ($refused) {
            $select->where->isNotNull('refusal_date');
        } else {
            $select->where->isNull('refusal_date');
        }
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
     * Change what the invited member will be allowed to do, when whoever invited has changed their mind
     *
     * @param ?array{id: int, inviter: int, can_edit: bool} $invitation Invitation that waits for the address, if any
     * @param int                                           $inviter_id Identifier of the parent who invites
     * @param bool                                          $can_edit   Whether the invited member will be allowed
     *                                                                  to change the child
     */
    private function setRight(?array $invitation, int $inviter_id, bool $can_edit): void
    {
        if ($invitation === null || $invitation['inviter'] !== $inviter_id || $invitation['can_edit'] === $can_edit) {
            return;
        }
        $update = $this->zdb->update(self::TABLE);
        $update->set(['can_edit' => $can_edit])->where([self::PK => $invitation['id']]);
        $this->zdb->execute($update);
    }

    /**
     * Store an invitation, in place of the one that waited for the same address if any
     *
     * @param ?int                 $replaced Identifier of the invitation that is replaced
     * @param array<string, mixed> $values   Invitation
     *
     * @return bool False when the same address has been invited at the same time: once is enough
     */
    private function replace(?int $replaced, array $values): bool
    {
        $insert = $this->zdb->insert(self::TABLE);
        $insert->values($values);
        $this->zdb->beginTransaction();
        try {
            if ($replaced !== null) {
                //invited again: by another parent, or now that a member has this address
                $this->remove([self::PK => $replaced]);
            }
            $this->zdb->execute($insert);
            $this->zdb->commit();
        } catch (Throwable $e) {
            $this->zdb->rollback();
            if ($this->getList([Adherent::PK => $values[Adherent::PK], 'email' => $values['email']]) !== []) {
                return false;
            }
            throw $e;
        }
        return true;
    }

    /**
     * Remove invitations
     *
     * @param array<string, ?int> $where Conditions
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
        $delete->where->lessThan('creation_date', $this->getOldestDate());
        $this->zdb->execute($delete);
    }

    /**
     * Get the date invitations are too old from
     */
    private function getOldestDate(): string
    {
        return date('Y-m-d H:i:s', time() - self::VALIDITY * 86400);
    }
}
