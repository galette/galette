<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers\Crud;

use Throwable;
use Galette\Controllers\Attributes\Route;
use Galette\Controllers\CrudController;
use Slim\Exception\HttpForbiddenException;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Galette\Entity\Adherent;
use Galette\Entity\Group;
use Galette\Repository\Groups;
use Galette\Repository\Members;
use Analog\Analog;
use Galette\Core\Logs;

/**
 * Galette groups controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

#[Route(
    name: 'removeGroup',
    pattern: '/group/remove/{id:\d+}',
    methods: ['GET'],
    handler: 'confirmDelete'
)]
#[Route(
    name: 'doRemoveGroup',
    pattern: '/group/remove/{id:\d+}',
    methods: ['POST'],
    handler: 'delete'
)]
class GroupsController extends CrudController
{
    // CRUD - Create

    /**
     * Add page
     */
    public function add(Request $request, Response $response): Response
    {
        //no new page (included on list), just to satisfy inheritance
        return $response;
    }

    /**
     * Add action
     */
    #[Route(
        name: 'doAddGroup',
        pattern: '/group/add',
        methods: ['POST']
    )]
    public function doAdd(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $refuse = fn(string $message): Response => $this->withJson(
            $response,
            [
                'success' => false,
                'message' => htmlentities($message)
            ]
        );

        $group = $this->factory->make(Group::class);
        $group
            ->setLogin($this->login)
            ->setName((string)($post['gname'] ?? ''));
        if ($group->getName() === '') {
            return $refuse(_T("Group name is missing!"));
        }

        $parent_id = (int)($post['parent_group'] ?? 0);
        if (!$this->canMoveUnder($group, $parent_id)) {
            return $refuse(_T("The selected parent group is not allowed."));
        }

        //check group name uniqueness
        if (!Groups::isUnique($this->zdb, (string)$group->getName(), $parent_id ?: null)) {
            return $refuse(_T("Group name already exists!"));
        }

        if ($parent_id !== 0) {
            $group->setParentGroup($parent_id);
        }
        $group->store();
        if (!$this->login->isSuperAdmin()) {
            $group->setManagers([$this->factory->make(Adherent::class, ['args' => $this->login->id])]);
        }
        $id = $group->getId();

        $redirect = $this->routeparser->urlFor('doEditGroup', ['id' => (string)$id]);
        if ($this->isAjax($request)) {
            $this->flash->addMessage(
                'success_detected',
                _T("Group added")
            );
            return $this->withJson(
                $response,
                [
                    'success' => true,
                    'redirect' => $redirect
                ]
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $redirect);
    }

    // /CRUD - Create
    // CRUD - Read

    /**
     * List page
     *
     * @param string|null     $option One of 'page' or 'order'
     * @param int|string|null $value  Value of the option
     */
    #[Route(
        name: 'groups',
        pattern: '/groups',
        methods: ['GET']
    )]
    public function list(
        Request $request,
        Response $response,
        ?string $option = null,
        int|string|null $value = null
    ): Response {
        $tree = $this->factory->make(Groups::class)->getTree();

        // display page
        $this->view->render(
            $response,
            'pages/groups_list.html.twig',
            [
                'page_title'            => _T("Groups"),
                'tree'                  => $tree,
                'is_paginated'          => false,
                'form'                  => true,
                'table'                 => [
                    'class' => 'unstackable',
                    'tbody' => [
                        'id'    => 'listed_groups',
                        'class' => 'sortable-items'
                    ]
                ],
                'nb'                    => count(array_filter($tree, fn(array $node): bool => $node['in_scope']))
            ]
        );
        return $response;
    }

    /**
     * List reorder
     */
    #[Route(
        name: 'reorderGroups',
        pattern: '/groups/reorder',
        methods: ['POST']
    )]
    public function reorderList(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $list = '<ul>';
        if (isset($post['reordered']) && !empty($post['reordered'])) {
            foreach ($post['reordered'] as $value) {
                $item = explode('|', (string)$value);
                $id = $item[0];
                $parentId = $item[1];
                $group = $this->factory->make(Group::class, ['args' => (int)$id]);
                if (!$group->canEdit($this->login)) {
                    Analog::log(
                        'Trying to reorder group ' . $id . ' without appropriate permissions',
                        Analog::WARNING
                    );
                    continue;
                }
                if (!$this->canMoveUnder($group, (int)$parentId)) {
                    continue;
                }
                $parentGroup = $this->factory->make(Group::class, ['args' => (int)$parentId]);
                if ($parentId != '0') {
                    $group->setParentGroup((int)$parentId);
                    $change = sprintf(
                        _T('New parent is %1$s'),
                        $parentGroup->getName()
                    );
                } else {
                    $group->detach();
                    $change = _T("Parent removed");
                }
                $group->store();
                $list .= '<li>' . $group->getName() . ' (' . $change . ')</li>';
            }
            $list .= '</ul>';
            $this->flash->addMessage(
                'success_detected',
                sprintf(
                    _T('The parent of the following groups has been successfully modified : %1$s'),
                    $list
                )
            );
        }
        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('groups'));
    }

    /**
     * Group person row ajax loader, for a person added from the group page
     */
    #[Route(
        name: 'ajaxGroupMembers',
        pattern: '/ajax/group/members',
        methods: ['POST']
    )]
    public function ajaxMembers(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), (array)($post['id_adh'] ?? [])),
            fn(int $id): bool => $id > 0
        )));
        $persons = false;
        if (count($ids) > 0) {
            $m = $this->factory->make(Members::class);
            $persons = $m->getArrayList($ids, ['nom_adh', 'prenom_adh']);
        }
        if (!is_array($persons) || count($persons) === 0) {
            Analog::log(
                'Missing or unknown person for ajaxGroupMembers',
                Analog::INFO
            );
            return $response->withStatus(404);
        }

        $can_edit_managers = $this->accessControl->can(
            'member:manage',
            $this->factory->make(Group::class, ['args' => (int)($post['id_group'] ?? 0)])
        );
        $role = $can_edit_managers ? ($post['role'] ?? 'member') : 'member';

        // display page
        foreach ($persons as $person) {
            $this->view->render(
                $response,
                'elements/group_person_row.html.twig',
                [
                    'person'            => $person,
                    'is_member'         => $role !== 'manager',
                    'is_manager'        => in_array($role, ['manager', 'both'], strict: true),
                    'linked'            => false,
                    'can_edit_persons'  => true,
                    'can_edit_managers' => $can_edit_managers
                ]
            );
        }
        return $response;
    }

    /**
     * Filtering
     */
    public function filter(Request $request, Response $response): Response
    {
        //no filters
        return $response;
    }

    // /CRUD - Read
    // CRUD - Update

    /**
     * Edit page
     *
     * @param int $id Record id
     */
    #[Route(
        name: 'editGroup',
        pattern: '/group/edit/{id:\d+}',
        methods: ['GET']
    )]
    public function edit(Request $request, Response $response, int $id): Response
    {
        $groups = $this->factory->make(Groups::class);
        $group = $this->factory->make(Group::class);
        $group->setLogin($this->login);

        $groups_list = $groups->getList();

        if (!$group->load($id) || !$group->canShow($this->login)) {
            Analog::log(
                'Trying to display group ' . $id . ' without appropriate permissions',
                Analog::INFO
            );
            throw new HttpForbiddenException($request);
        }

        $parent_groups = [];
        foreach ($groups_list as $parent_group) {
            if ($group->canSetParentGroup($parent_group)) {
                $parent_groups[] = $parent_group;
            }
        }

        $params = [
            'page_title'            => sprintf('%1$s - %2$s', _T('Group'), $group->getName()),
            'parent_groups'         => $parent_groups,
            'group'                 => $group
        ];

        // display page
        $this->view->render(
            $response,
            'pages/group_form.html.twig',
            $params
        );
        return $response;
    }

    /**
     * Edit action
     *
     * @param int $id Group id
     */
    #[Route(
        name: 'doEditGroup',
        pattern: '/group/edit/{id:\d+}',
        methods: ['POST']
    )]
    public function doEdit(Request $request, Response $response, int $id): Response
    {
        $post = $this->getPostedData($request);
        $group = $this->factory->make(Group::class, ['args' => $id]);
        if (!$group->canEdit($this->login)) {
            throw new \RuntimeException('Trying to edit group without appropriate permissions');
        }

        $group->setName($post['group_name']);
        try {
            if (!$this->canMoveUnder($group, (int)$post['parent_group'])) {
                throw new \RuntimeException(
                    sprintf(
                        _T('Group `%1$s` cannot be set as parent!'),
                        $this->factory->make(Group::class, ['args' => (int)$post['parent_group']])->getName() ?? $post['parent_group']
                    )
                );
            }
            if ($post['parent_group'] !== '') {
                $group->setParentGroup((int)$post['parent_group']);
            } else {
                $group->detach();
            }

            //handle group managers
            if (isset($post['managers'])) {
                $managers = $this->getPostedPersons($group, $post['managers'], Group::MANAGER_TYPE);
                if (is_array($managers)) {
                    $group->setManagers($managers);
                }
            }

            //handle group members
            if (isset($post['members'])) {
                $members = $this->getPostedPersons($group, $post['members'], Group::MEMBER_TYPE);
                if (is_array($members)) {
                    $group->setMembers($members);
                }
            }

            $store = $group->store();
            if ($store === true) {
                $this->flash->addMessage(
                    'success_detected',
                    sprintf(
                        _T('Group `%1$s` has been successfully saved.'),
                        $group->getName(),
                    )
                );
            } else {
                //something went wrong :'(
                $this->flash->addMessage(
                    'error_detected',
                    _T("An error occurred while saving the group.")
                );
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to store group #' . $id, Analog::INFO);
            $this->flash->addMessage(
                'error_detected',
                $e->getMessage()
            );
        }

        return $response
            ->withStatus(301)
            ->withHeader('Location', $this->routeparser->urlFor('groups', ['id' => (string)$group->getId()]));
    }

    /**
     * Reorder action
     *
     * Moves a group under another one, or at the top. Answers with its previous
     * parent (null at the top), so that the move can be undone; messages are plain
     * text, to be escaped if inserted as HTML.
     */
    #[Route(
        name: 'ajax_groups_reorder',
        pattern: '/ajax/groups/reorder',
        methods: ['POST']
    )]
    public function reorder(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);
        $refuse = fn(string $message): Response => $this->withJson(
            $response,
            [
                'success' => false,
                'message' => $message
            ]
        );

        if (!isset($post['to']) || !isset($post['id_group']) || $post['id_group'] == '') {
            Analog::log(
                'Trying to reorder without required parameters!',
                Analog::INFO
            );
            return $refuse(_T("An error occurred :("));
        }

        $group = $this->factory->make(Group::class, ['args' => (int)$post['id_group']]);
        if ($group->getId() === null) {
            return $refuse(_T("Requested group does not exist."));
        }
        if (!$group->canEdit($this->login)) {
            throw new \RuntimeException('Trying to reorder groups without appropriate permissions');
        }

        $previous_parent = $group->getParentGroup()?->getId();
        $parent_id = (int)$post['to'];
        if (!$this->canMoveUnder($group, $parent_id)) {
            return $refuse(_T("The selected parent group is not allowed."));
        }
        $parent = $parent_id !== 0 ? $this->factory->make(Group::class, ['args' => $parent_id]) : null;
        if ($parent !== null && !$group->canSetParentGroup($parent)) {
            return $refuse(_T("A group cannot be moved under itself or one of its subgroups."));
        }
        //to be checked first: detaching the group is stored right away
        $is_unique = Groups::isUnique(
            zdb: $this->zdb,
            name: (string)$group->getName(),
            parent: $parent?->getId(),
            current: $group->getId()
        );
        if (!$is_unique) {
            return $refuse(
                sprintf(
                    _T('There is already a group named `%1$s` there.'),
                    $group->getName()
                )
            );
        }

        if ($parent !== null) {
            $group->setParentGroup($parent_id);
            $message = sprintf(
                _T('Group `%1$s` has been moved under `%2$s`.'),
                $group->getName(),
                $parent->getName()
            );
        } else {
            $group->detach();
            $message = sprintf(
                _T('Group `%1$s` has been moved to the top level.'),
                $group->getName()
            );
        }
        $group->store();

        return $this->withJson(
            $response,
            [
                'success'           => true,
                'message'           => $message,
                'previous_parent'   => $previous_parent
            ]
        );
    }

    // /CRUD - Update
    // CRUD - Delete

    /**
     * Get redirection URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function redirectUri(array $args): string
    {
        return $this->routeparser->urlFor('groups');
    }

    /**
     * Get form URI
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function formUri(array $args): string
    {
        return $this->routeparser->urlFor(
            'doRemoveGroup',
            ['id' => (string)$args['id']]
        );
    }

    /**
     * Get confirmation removal page title
     *
     * @param array<string,mixed> $args Route arguments
     */
    public function confirmRemoveTitle(array $args): string
    {
        $group = $this->factory->make(Group::class, ['args' => (int)$args['id']]);
        return sprintf(
            _T('Remove group %1$s'),
            $group->getFullName()
        );
    }

    /**
     * Remove object
     *
     * @param array<string,mixed> $args Route arguments
     * @param array<string,mixed> $post POST values
     */
    protected function doDelete(array $args, array $post): bool
    {
        $group = $this->factory->make(Group::class, ['args' => (int)$post['id']]);
        $group->setLogin($this->login);
        $cascade = isset($post['cascade']);
        if (!$this->canDeleteGroup($group, $cascade)) {
            throw new \RuntimeException('Removal requires group:delete permission');
        }
        $is_deleted = $group->remove($cascade);

        if ($is_deleted !== true) {
            $blockers = $group->getRemovalBlockers();
            foreach ($blockers as $blocker) {
                $this->flash->addMessage('error_detected', $blocker);
            }
            if (count($blockers) === 0 && $group->isEmpty() === false) {
                $this->flash->addMessage(
                    'error_detected',
                    _T("Group is not empty, it cannot be deleted. Use cascade delete instead.")
                );
            }
        }

        return $is_deleted;
    }

    /**
     * Removal confirmation parameters, can be overridden
     *
     * @return array<string,mixed>
     */
    protected function getconfirmDeleteParams(Request $request): array
    {
        return parent::getconfirmDeleteParams($request) + ['with_cascade' => true];
    }

    /**
     * Can current user delete a group, and its subgroups when cascading?
     *
     * Delete permission may be granted on some groups only.
     *
     * @param Group $group   Group to delete
     * @param bool  $cascade Whether subgroups are deleted as well
     */
    private function canDeleteGroup(Group $group, bool $cascade): bool
    {
        if (!$this->accessControl->can('group:delete', $group)) {
            Analog::log(
                'Trying to remove group ' . $group->getId() . ' without appropriate permissions',
                Analog::WARNING
            );
            return false;
        }

        if ($cascade) {
            foreach ($group->getGroups() as $subgroup) {
                if (!$this->canDeleteGroup($subgroup, cascade: true)) {
                    return false;
                }
            }
        }

        return true;
    }

    // CRUD - Delete

    /**
     * Can current user move a group under given parent?
     *
     * As on the groups list, group managers can only move a group under a group
     * they manage. Moving at the top, or keeping current parent, is always allowed;
     * a parent that cannot be loaded never is.
     *
     * @param Group $group     Group to move
     * @param int   $parent_id Parent group id, 0 for none
     */
    private function canMoveUnder(Group $group, int $parent_id): bool
    {
        if ($parent_id === 0 || $parent_id === $group->getParentGroup()?->getId()) {
            return true;
        }

        $parent = $this->factory->make(Group::class, ['args' => $parent_id]);
        if ($parent->getId() !== null && $parent->canEdit($this->login)) {
            return true;
        }

        Analog::log(
            'Trying to move group ' . ($group->getId() ?? '(new)') . ' under group ' . $parent_id
                . ' without appropriate permissions',
            Analog::WARNING
        );
        return false;
    }

    /**
     * Get persons posted for a group.
     *
     * Only those who can read every member can change managers and members from
     * the group page, as the user interface does. Others, like group managers,
     * change members of their groups from member pages. For the former, the
     * group form always posts an empty value, so that an emptied list is stored;
     * a warning is logged only if someone else tries to change them.
     * Managers also require member:manage on the group, as on member pages.
     *
     * @param Group        $group Group instance, before changes
     * @param array<mixed> $ids   Posted persons ids
     * @param int          $type  Either Group::MEMBER_TYPE or Group::MANAGER_TYPE
     *
     * @return array<int, Adherent>|false
     */
    private function getPostedPersons(Group $group, array $ids, int $type): array|false
    {
        $ids = array_values(array_unique(array_filter(
            array_map(intval(...), $ids),
            fn(int $id): bool => $id > 0
        )));

        if (
            $this->accessControl->getGroupScope('member:read') === null
            && ($type !== Group::MANAGER_TYPE || $this->accessControl->can('member:manage', $group))
        ) {
            if (count($ids) === 0) {
                return [];
            }
            $m = $this->factory->make(Members::class);
            return $m->getArrayList($ids);
        }

        $current = $type === Group::MANAGER_TYPE ? $group->getManagers() : $group->getMembers();
        $current = array_map(fn(Adherent $person): int => (int)$person->id, $current);
        sort($current);
        sort($ids);
        if ($ids !== $current) {
            Analog::log(
                sprintf(
                    'Trying to change %1$s of group %2$s without appropriate permissions',
                    $type === Group::MANAGER_TYPE ? 'managers' : 'members',
                    $group->getId()
                ),
                Analog::WARNING
            );
        }

        return false;
    }
}
