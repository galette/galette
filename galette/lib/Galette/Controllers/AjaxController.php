<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Controllers;

use Analog\Analog;
use Galette\Core\Logs;
use Galette\Core\Password as RecoveryPassword;
use Galette\Controllers\Attributes\Route;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Filters\MembersList;
use Galette\Navigation\NewsFeed;
use Galette\Repository\Members;
use Galette\Util\Password;
use Galette\Util\Telemetry;
use Laminas\Db\Sql\Select;
use Slim\Psr7\Request;
use Slim\Psr7\Response;
use Throwable;

/**
 * Galette ajax controller
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */

class AjaxController extends AbstractController
{
    /**
     * Messages as JSON array
     */
    #[Route(
        name: 'ajaxMessages',
        pattern: '/ajax/messages',
        methods: ['GET'],
        requiresAuth: false
    )]
    public function messages(Response $response): Response
    {
        $messages = [];

        $errors = $this->flash->getMessage('loginfault') ?? [];
        $errors = array_merge($errors, $this->flash->getMessage('error_detected') ?? []);
        $errors = array_merge($errors, $this->flash->getMessage('error') ?? []);

        if (count($errors) > 0) {
            $messages['error'] = [
                'title' => _T('- ERROR -'),
                'icon' => 'exclamation circle',
                'messages' => $errors
            ];
        }

        $warnings = $this->flash->getMessage('warning_detected') ?? [];
        $warnings = array_merge($warnings, $this->flash->getMessage('warning') ?? []);

        if (count($warnings) > 0) {
            $messages['warning'] = [
                'title' => _T('- WARNING -'),
                'icon' => 'exclamation triangle',
                'messages' => $warnings
            ];
        }

        $info = $this->flash->getMessage('info_detected') ?? [];
        $info = array_merge($info, $this->flash->getMessage('info') ?? []);

        if (count($info) > 0) {
            $messages['info'] = [
                'title' => '',
                'icon' => 'info',
                'messages' => $info
            ];
        }

        $success = $this->flash->getMessage('success_detected') ?? [];
        $success = array_merge($success, $this->flash->getMessage('succes') ?? []);

        if (count($success) > 0) {
            $messages['success'] = [
                'title' => '',
                'icon' => 'check circle outline',
                'messages' => $success
            ];
        }

        return $this->withJson($response, $messages);
    }

    /**
     * News as an HTML fragment for the dashboard
     *
     * Feeds are loaded from the network; the dashboard asks for them once it has
     * been displayed, so that an unreachable feed never delays the page itself.
     * An empty response means there is nothing to display.
     */
    #[Route(
        name: 'ajaxNews',
        pattern: '/ajax/news',
        methods: ['GET']
    )]
    public function news(Response $response, NewsFeed $news): Response
    {
        $this->view->render(
            $response,
            'elements/news.html.twig',
            [
                'news' => $news->getEntries()
            ]
        );
        return $response;
    }

    /**
     * Ajax town suggestion
     *
     * @param string $term Search term
     */
    #[Route(
        name: 'suggestTown',
        pattern: '/ajax/suggest/towns/{term}',
        methods: ['POST']
    )]
    public function suggestTowns(Response $response, string $term): Response
    {
        $ret = [];

        try {
            $select1 = $this->zdb->select(Adherent::TABLE);
            $select1->columns(['ville_adh']);
            $select1->where->like('ville_adh', '%' . html_entity_decode($term) . '%');

            //birth places are only suggested to those who can see every member
            if ($this->accessControl->getGroupScope('member:read') === null) {
                $select2 = $this->zdb->select(Adherent::TABLE);
                $select2->columns(['lieu_naissance']);
                $select2->where->like('lieu_naissance', '%' . html_entity_decode($term) . '%');

                $select1->combine($select2);
            } else {
                $select1->quantifier(Select::QUANTIFIER_DISTINCT);
            }

            $select = $this->zdb->sql->select();
            $select->from(['sub' => $select1])
                ->order('ville_adh ASC')
                ->limit(10);

            $towns = $this->zdb->execute($select);

            $ret['success'] = true;
            $ret['results'] = [];
            foreach ($towns as $town) {
                $ret['results'][] = [
                    'title' => $town->ville_adh
                ];
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Something went wrong in towns suggestion', Analog::WARNING);
            throw $e;
        }

        return $this->withJson($response, $ret);
    }

    /**
     * Ajax countries suggestion
     *
     * @param string $term Search term
     */
    #[Route(
        name: 'suggestCountry',
        pattern: '/ajax/suggest/countries/{term}',
        methods: ['POST']
    )]
    public function suggestCountries(Response $response, string $term): Response
    {
        $ret = [];

        try {
            $select = $this->zdb->select(Adherent::TABLE);
            $select->columns(['pays_adh']);
            $select->where->like('pays_adh', '%' . html_entity_decode($term) . '%');
            $select->limit(10);
            $select->order(['pays_adh ASC']);

            $countries = $this->zdb->execute($select);

            $ret['success'] = true;
            $ret['results'] = [];
            foreach ($countries as $country) {
                $ret['results'][] = [
                    'title' => $country->pays_adh
                ];
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Something went wrong in countries suggestion', Analog::WARNING);
            throw $e;
        }

        return $this->withJson($response, $ret);
    }

    /**
     * Ajax regions suggestion
     *
     * @param string $term Search term
     */
    #[Route(
        name: 'suggestRegion',
        pattern: '/ajax/suggest/regions/{term}',
        methods: ['POST']
    )]
    public function suggestRegions(Response $response, string $term): Response
    {
        $ret = [];

        try {
            $select = $this->zdb->select(Adherent::TABLE);
            $select->columns(['region_adh']);
            $select->where->like('region_adh', '%' . html_entity_decode($term) . '%');
            $select->limit(10);
            $select->order(['region_adh ASC']);

            $regions = $this->zdb->execute($select);

            $ret['success'] = true;
            $ret['results'] = [];
            foreach ($regions as $region) {
                $ret['results'][] = [
                    'title' => $region->region_adh
                ];
            }
        } catch (Throwable $e) {
            Logs::exception($e, 'Something went wrong in regions suggestion', Analog::WARNING);
            throw $e;
        }

        return $this->withJson($response, $ret);
    }

    /**
     * Telemetry info preview
     */
    #[Route(
        name: 'telemetryInfos',
        pattern: '/ajax/telemetry/infos',
        methods: ['GET']
    )]
    public function telemetryInfos(Response $response): Response
    {
        $telemetry = new Telemetry(
            $this->zdb,
            $this->preferences,
            $this->plugins
        );
        return $this->withJson($response, $telemetry->getTelemetryInfos());
    }

    /**
     * Send telemetry info
     */
    #[Route(
        name: 'telemetrySend',
        pattern: '/ajax/telemetry/send',
        methods: ['POST']
    )]
    public function telemetrySend(Response $response): Response
    {
        $telemetry = new Telemetry(
            $this->zdb,
            $this->preferences,
            $this->plugins
        );
        try {
            $telemetry->send();
            $message = _T('Telemetry information has been sent. Thank you!');
            $result = [
                'success'   => true,
                'message'   => $message,
                //the preferences page shows it
                'date'      => $this->preferences->getTelemetryDate()
            ];
        } catch (Throwable $e) {
            Logs::exception($e, 'Unable to send telemetry data', Analog::WARNING);
            $result = [
                'success'   => false,
                'message'   => $e->getMessage()
            ];
        }
        return $this->withJson($response, $result);
    }

    /**
     * Refuse telemetry: it is sent on its own otherwise
     */
    #[Route(
        name: 'telemetryRefuse',
        pattern: '/ajax/telemetry/refuse',
        methods: ['POST']
    )]
    public function telemetryRefuse(Response $response): Response
    {
        $telemetry = new Telemetry(
            $this->zdb,
            $this->preferences,
            $this->plugins
        );

        $refused = $telemetry->disable();
        return $this->withJson(
            $response,
            [
                'success'   => $refused,
                'message'   => $refused ? _T('Telemetry is disabled.') : _T('An error occurred :(')
            ]
        );
    }

    /**
     * Check whether the registration form has been sent on the telemetry server
     */
    #[Route(
        name: 'telemetryRegistration',
        pattern: '/ajax/telemetry/registration',
        methods: ['POST']
    )]
    public function telemetryRegistration(Response $response): Response
    {
        $telemetry = new Telemetry(
            $this->zdb,
            $this->preferences,
            $this->plugins
        );

        $result = ['registered' => $telemetry->checkRegistration()];
        if ($result['registered']) {
            $result['message'] = _T('Thank you for registering!');
            $result['date'] = $this->preferences->getRegistrationDate();
        }
        return $this->withJson($response, $result);
    }

    /**
     * Contributions dates
     */
    #[Route(
        name: 'contributionDates',
        pattern: '/ajax/contribution/dates',
        methods: ['POST']
    )]
    public function contributionDates(Request $request, Response $response): Response
    {
        $post = $this->getPostedData($request);

        $args = ['type' => (int)$post['fee_id']];
        //dates depend on member due date, that must not be disclosed
        $member = $this->factory->make(Adherent::class, ['args' => (int)$post['member_id'], 'deps' => false]);
        if ($member->canShow($this->login)) {
            $args['adh'] = (int)$post['member_id'];
        }
        $contrib = $this->factory->make(Contribution::class, ['args' => $args]);

        return $this->withJson(
            $response,
            [
                'date_debut_cotis'  => $contrib->begin_date,
                'date_fin_cotis'    => $contrib->end_date
            ]
        );
    }

    /**
     * Contributions dates
     *
     * @param int|null    $page   Page number
     * @param string|null $search Search string
     */
    #[Route(
        name: 'contributionMembers',
        pattern: '/ajax/contribution/members[/{page:\d+}[/{search}]]',
        methods: ['POST']
    )]
    public function contributionMembers(Request $request, Response $response, ?int $page = null, ?string $search = null): Response
    {
        $post = $this->getPostedData($request);
        $filters = new MembersList($this->preferences);
        if (isset($post['page'])) {
            $filters->current_page = (int)$post['page'];
        } elseif ($page !== null) {
            $filters->current_page = $page;
        }

        if (isset($post['search'])) {
            $search = $post['search'];
        }
        if ($search !== null) {
            $filters->filter_str = $search;
            if (is_numeric($search)) {
                $filters->field_filter = Members::FILTER_ID;
            }
        }

        $m = $this->factory->make(Members::class, ['filters' => $filters]);
        //parents dropdown only proposes members another one can be attached to,
        //children one those that can be attached
        $parents = isset($post['parent_for']);
        $children = isset($post['child_for']);
        $list_members = $m->getDropdownMembers(
            parents: $parents,
            child: $parents && (int)$post['parent_for'] > 0 ? (int)$post['parent_for'] : null,
            children: $children,
            parent: $children && (int)$post['child_for'] > 0 ? (int)$post['child_for'] : null
        );

        $members = [];
        if (count($list_members) > 0) {
            foreach ($list_members as $pk => $member) {
                $members[] = [
                    'name'  => $member,
                    'value' => $pk
                ];
            }
        }

        return $this->withJson(
            $response,
            [
                'results'   => $members,
                'pages'     => $filters->pages
            ]
        );
    }

    /**
     * Password strength
     */
    #[Route(
        name: 'checkPassword',
        pattern: '/ajax/password/strength',
        methods: ['POST'],
        requiresAuth: false
    )]
    public function passwordStrength(Request $request, Response $response, RecoveryPassword $recovery): Response
    {
        //post params may be passed from security tab test password
        $post = $this->getPostedData($request);
        $value = is_string($post['value'] ?? null) ? $post['value'] : '';

        if (isset($post['pref_password_length'])) {
            $this->preferences->pref_password_length = $post['pref_password_length'];
        }

        if (isset($post['pref_password_strength'])) {
            $this->preferences->pref_password_strength = $post['pref_password_strength'];
        }

        if (isset($post['pref_password_blacklist'])) {
            $this->preferences->pref_password_blacklist = $post['pref_password_blacklist'];
        }

        $password = new Password($this->preferences);
        //what the form knows about the account: a password built on it is as easy to guess here as it is once sent
        if (is_array($post['personal'] ?? null)) {
            $password->addPersonalInformation(
                array_values(array_filter(array_slice($post['personal'], 0, 10), is_string(...)))
            );
        }

        //same checks as when the member is stored
        $member = array_filter(is_array($post['member'] ?? null) ? $post['member'] : [], is_string(...));
        $stored = $this->getEditedMember($post['id_adh'] ?? null);
        $password->setMemberInformation(
            name: $member['name'] ?? $stored?->name,
            surname: $member['surname'] ?? $stored?->surname,
            nickname: $member['nickname'] ?? $stored?->nickname,
            login: $member['login'] ?? $stored?->login,
            email: $member['email'] ?? $stored?->email,
            town: $member['town'] ?? $stored?->town,
            birthdate: $member['birthdate'] ?? $stored?->rbirthdate
        );

        //recovery page does not tell who the member is, but their information is refused there as well
        if (is_string($post['hash'] ?? null) && $id_adh = $recovery->isTokenValid($post['hash'])) {
            $password->setAdherent($this->factory->make(Adherent::class, ['args' => $id_adh, 'deps' => false]));
        }

        return $this->withJson($response, $password->getReport($value));
    }

    /**
     * Get the member whose password is being changed, to know what the form does not display
     *
     * Anyone can check a password: a member is only known to those who can change their password,
     * others would guess personal information from what is refused.
     *
     * @param mixed $id Member identifier, as sent
     */
    private function getEditedMember(mixed $id): ?Adherent
    {
        //larger values are not supported by the database
        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($id === false || !$this->login->isLogged()) {
            return null;
        }

        $member = $this->factory->make(Adherent::class, ['args' => $id, 'deps' => false]);
        return isset($member->id) && $member->canEditCredentials($this->login) ? $member : null;
    }
}
