<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions\Member;

use Galette\Tests\GaletteApiTestCase;
use Galette\Tests\OpenApiSpecification;

/**
 * API members list tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListMembers extends GaletteApiTestCase
{
    protected int $seed = 20261217121500;

    /**
     * Get ids of listed members
     *
     * @param array<string, mixed> $body Decoded response
     *
     * @return array<int>
     */
    private function getIds(array $body): array
    {
        $this->assertIsArray($body['data']);
        $ids = array_map(fn(array $member): int => $member['id'], $body['data']);
        sort($ids);
        return $ids;
    }

    /**
     * Get ids of all members, in database
     *
     * @return array<int>
     */
    private function getAllIds(): array
    {
        $select = $this->zdb->select(\Galette\Entity\Adherent::TABLE);
        $select->columns([\Galette\Entity\Adherent::PK]);
        $ids = [];
        foreach ($this->zdb->execute($select) as $row) {
            $ids[] = (int)$row->{\Galette\Entity\Adherent::PK};
        }
        sort($ids);
        return $ids;
    }

    /**
     * Get ids of members listed with filters
     *
     * @param string                $token Token
     * @param array<string, string> $query Query parameters
     *
     * @return array<int>
     */
    private function getFiltered(string $token, array $query): array
    {
        $response = $this->apiRequest('/members', $token, query: $query);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        return $this->getIds($this->decode($response));
    }

    /**
     * Set values of a member, in database
     *
     * @param int                  $id     Member id
     * @param array<string, mixed> $values Values
     */
    private function updateMember(int $id, array $values): void
    {
        $update = $this->zdb->update(\Galette\Entity\Adherent::TABLE);
        $update->set(array_map(
            fn(mixed $value): mixed => $value === false
                ? new \Laminas\Db\Sql\Expression('false')
                : $value,
            $values
        ))->where([\Galette\Entity\Adherent::PK => $id]);
        $this->zdb->execute($update);
    }

    /**
     * Members cannot list other members
     */
    public function testMemberRefused(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getMemberOne()->id);

        $problem = $this->assertProblem($this->apiRequest('/members', $token), 403);
        $this->assertSame('You are not allowed to list members.', $problem['detail']);
    }

    /**
     * Staff members list everyone, paginated and filtered
     */
    public function testStaffList(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $staff = $this->getStaffMember($one);
        $token = $this->createToken((int)$staff->id);

        $all = $this->getAllIds();
        $this->assertContains((int)$one->id, $all);
        $this->assertContains((int)$two->id, $all);

        $body = $this->decode($this->apiRequest('/members', $token));
        $this->assertSame($all, $this->getIds($body));
        $this->assertSame(['total' => count($all), 'page' => 1, 'per_page' => 20], $body['meta']);
        //staff see staff fields, never passwords
        $this->assertArrayHasKey('status', $body['data'][0]);
        $this->assertArrayNotHasKey('mdp_adh', $body['data'][0]);

        $body = $this->decode($this->apiRequest('/members', $token, query: ['per_page' => '1', 'page' => '2']));
        $this->assertCount(1, $body['data']);
        $this->assertSame(['total' => count($all), 'page' => 2, 'per_page' => 1], $body['meta']);

        //a page past the last one is empty, not the last one again
        $page = (string)(count($all) + 1);
        $body = $this->decode($this->apiRequest('/members', $token, query: ['per_page' => '1', 'page' => $page]));
        $this->assertSame([], $body['data']);
        $this->assertSame(['total' => count($all), 'page' => (int)$page, 'per_page' => 1], $body['meta']);

        $body = $this->decode($this->apiRequest('/members', $token, query: ['q' => 'Hoarau']));
        $this->assertSame([(int)$two->id], $this->getIds($body));
    }

    /**
     * Accounts filter defaults to the one of the web list
     */
    public function testAccountFilter(): void
    {
        $this->buildApi();
        $one = (int)$this->getMemberOne()->id;
        $two = (int)$this->getMemberTwo()->id;
        $token = $this->createToken((int)$this->getStaffMember($this->getMemberOne())->id);
        $this->updateMember($two, ['activite_adh' => false]);

        $all = $this->getAllIds();
        $active = array_values(array_diff($all, [$two]));
        $this->assertSame($all, $this->getFiltered($token, []));
        $this->assertSame($active, $this->getFiltered($token, ['account' => 'active']));
        $this->assertSame([$two], $this->getFiltered($token, ['account' => 'inactive']));

        $preferences = $this->api_container->get(\Galette\Core\Preferences::class);
        $preferences->pref_filter_account = \Galette\Repository\Members::ACTIVE_ACCOUNT;
        $this->assertSame($active, $this->getFiltered($token, []));
        $this->assertContains($one, $active);
        $this->assertSame($all, $this->getFiltered($token, ['account' => 'all']));
    }

    /**
     * Members are filtered on their membership, email and group
     */
    public function testFilters(): void
    {
        $this->buildApi();
        $one = (int)$this->getMemberOne()->id;
        $two = (int)$this->getMemberTwo()->id;
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$this->getMemberTwo()]));
        $this->login->logOut();
        $token = $this->createToken((int)$this->getStaffMember($this->getMemberOne())->id);
        $others = array_values(array_diff($this->getAllIds(), [$two]));

        $this->updateMember($one, ['date_echeance' => null, 'bool_exempt_adh' => false]);
        $this->updateMember($two, [
            'date_echeance' => (new \Safe\DateTime('-1 month'))->format('Y-m-d'),
            'bool_exempt_adh' => false,
            'email_adh' => ''
        ]);
        $this->assertSame([$two], $this->getFiltered($token, ['membership' => 'late']));
        $this->assertContains($one, $this->getFiltered($token, ['membership' => 'never']));
        $this->assertNotContains($two, $this->getFiltered($token, ['membership' => 'never']));
        $this->assertNotContains($two, $this->getFiltered($token, ['membership' => 'up_to_date']));
        $this->assertContains($two, $this->getFiltered($token, ['email' => 'without']));
        $this->assertNotContains($two, $this->getFiltered($token, ['email' => 'with']));
        $this->assertContains($one, $this->getFiltered($token, ['email' => 'with']));

        $this->assertSame([$two], $this->getFiltered($token, ['group' => (string)$group->getId()]));
        $this->assertSame($others, $this->getFiltered($token, ['group' => 'none']));
        $this->assertSame([], $this->getFiltered($token, ['group' => 'none', 'membership' => 'late']));

        $this->assertSame([$two], $this->getFiltered($token, ['q' => (string)$two, 'field' => 'id']));
        $this->assertSame([], $this->getFiltered($token, ['q' => 'Hoarau', 'field' => 'company_name']));
        $this->assertSame([$two], $this->getFiltered($token, ['q' => 'Hoarau', 'field' => 'name']));
    }

    /**
     * Invalid filters are refused, not ignored: it would widen the list
     */
    public function testInvalidFilters(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getStaffMember($this->getMemberOne())->id);

        $invalid = [
            ['account' => 'abc'],
            ['account' => '1'],
            ['membership' => ''],
            ['email' => 'yes'],
            ['field' => 'password'],
            //former name
            ['field' => 'infos'],
            ['group' => 'abc'],
            ['group' => '0'],
            ['group' => '99999999999'],
            ['q' => 'abc', 'field' => 'id']
        ];
        foreach ($invalid as $query) {
            $this->assertProblem($this->apiRequest('/members', $token, query: $query), 400);
        }
        $this->assertProblem($this->apiRequest('/members?account[]=all', $token), 400);
        $this->assertProblem($this->apiRequest('/members?group[]=1', $token), 400);
        $this->assertProblem($this->apiRequest('/members?q[]=a', $token), 400);
        $problem = $this->assertProblem($this->apiRequest('/members', $token, query: ['group' => '999999']), 404);
        $this->assertSame('Group not found.', $problem['detail']);
    }

    /**
     * Documented values of filters are the known ones
     */
    public function testDocumentedFilters(): void
    {
        $this->buildApi();
        $token = $this->createToken((int)$this->getStaffMember($this->getMemberOne())->id);

        $checked = [];
        foreach (self::notNull(OpenApiSpecification::findOperation('GET', '/members'))['parameters'] as $parameter) {
            if (!isset($parameter['schema']['enum'])) {
                continue;
            }
            $name = $parameter['name'];
            $checked[] = $name;
            foreach ($parameter['schema']['enum'] as $value) {
                $this->getFiltered($token, [$name => $value]);
            }
            $problem = $this->assertProblem($this->apiRequest('/members', $token, query: [$name => 'unknown']), 400);
            $this->assertSame(
                sprintf('%s must be one of: %s.', $name, implode(', ', $parameter['schema']['enum'])),
                $problem['detail']
            );
        }
        $this->assertSame(['sort', 'field', 'membership', 'account', 'email'], $checked);
    }

    /**
     * Invalid pagination is refused
     */
    public function testInvalidPagination(): void
    {
        $this->buildApi();
        $staff = $this->getStaffMember($this->getMemberOne());
        $token = $this->createToken((int)$staff->id);

        foreach ([['page' => '0'], ['page' => 'abc'], ['per_page' => '0'], ['per_page' => '101']] as $query) {
            $this->assertProblem($this->apiRequest('/members', $token, query: $query), 400);
        }
    }

    /**
     * Groups managers list themselves and the members of their groups
     */
    public function testGroupManagerList(): void
    {
        $this->buildApi();
        $group = $this->logGroupManager();
        $this->login->logOut();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $token = $this->createToken((int)$one->id);

        $body = $this->decode($this->apiRequest('/members', $token));
        $this->assertSame([(int)$one->id], $this->getIds($body));

        $this->assertTrue($group->setMembers([$two]));
        $body = $this->decode($this->apiRequest('/members', $token));
        $this->assertSame([(int)$one->id, (int)$two->id], $this->getIds($body));

        $this->assertSame([(int)$two->id], $this->getFiltered($token, ['group' => (string)$group->getId()]));

        //groups they do not see cannot be told from missing ones
        $this->logSuperAdmin();
        $other = $this->container->make(\Galette\Entity\Group::class);
        $other->setName('Not managed');
        $this->assertTrue($other->store());
        $this->login->logOut();
        $query = ['group' => (string)$other->getId()];
        $this->assertProblem($this->apiRequest('/members', $token, query: $query), 404);
    }
}
