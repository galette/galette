<?php

/**
 * Copyright © 2003-2026 The Galette Team
 *
 * This file is part of Galette (https://galette.eu).
 *
 * Galette is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Galette is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Galette. If not, see <http://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace Galette\Tests\Api;

use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\Group;
use Galette\Entity\Transaction;
use Galette\Tests\GaletteApiTestCase;
use Galette\Tests\OpenApiSpecification;
use Galette\Webhooks\Payload\ContributionNormalizer;
use Galette\Webhooks\Payload\GroupNormalizer;
use Galette\Webhooks\Payload\MemberNormalizer;
use Galette\Webhooks\Payload\TransactionNormalizer;

/**
 * Fields selection and lists sort tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Selection extends GaletteApiTestCase
{
    protected int $seed = 20261229100000;

    /**
     * Create a contribution for a member
     *
     * @param Adherent $member Member
     */
    private function contributionFor(Adherent $member): Contribution
    {
        $this->logSuperAdmin();
        $this->adh = $member;
        $contribution = $this->createContrib($this->getContribData());
        $this->login->logOut();
        return $contribution;
    }

    /**
     * Create a transaction for a member
     *
     * @param Adherent $member Member
     * @param int      $amount Amount
     */
    private function transactionFor(Adherent $member, int $amount): Transaction
    {
        $this->logSuperAdmin();
        $transaction = $this->container->make(Transaction::class);
        $check = $transaction->check(
            [
                'id_adh' => $member->id,
                'trans_date' => date('Y-m-d'),
                'trans_amount' => $amount,
                'payment_type' => 3,
                'trans_desc' => 'FAKER' . $this->seed
            ],
            [],
            []
        );
        $this->assertTrue($check);
        $this->assertTrue($transaction->store($this->history));
        $this->login->logOut();
        return $transaction;
    }

    /**
     * Identifiers of listed entries, as they are sorted
     *
     * @param string                $path  Path
     * @param string                $token Token
     * @param array<string, string> $query Query parameters
     *
     * @return list<int>
     */
    private function getListed(string $path, string $token, array $query): array
    {
        $response = $this->apiRequest($path, $token, query: $query);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        return array_values(array_map(
            static fn(array $entry): int => $entry['id'],
            $this->decode($response)['data']
        ));
    }

    /**
     * Names of the fields of an object, sorted: their order is not part of the answer
     *
     * @param array<string, mixed> $data Object
     *
     * @return list<string>
     */
    private function getNames(array $data): array
    {
        $names = array_keys($data);
        sort($names);
        return $names;
    }

    /**
     * Names normalizers declare are the documented ones
     */
    public function testKnownFields(): void
    {
        $this->buildApi();
        $known = [
            //the last one is only sent in the list of the children of the token owner
            'Member' => [...$this->api_container->get(MemberNormalizer::class)->getFields(), 'can_edit'],
            'Contribution' => ContributionNormalizer::FIELDS,
            'Transaction' => TransactionNormalizer::FIELDS,
            'Group' => GroupNormalizer::FIELDS
        ];
        foreach ($known as $schema => $fields) {
            $documented = array_keys(OpenApiSpecification::resolve('#/components/schemas/' . $schema)['properties']);
            sort($documented);
            sort($fields);
            $this->assertSame($documented, $fields, $schema);
        }
    }

    /**
     * Only fields asked for are sent, among those the token owner sees
     */
    public function testMemberFields(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $staff = $this->createToken((int)$this->getStaffMember($one)->id);

        $body = $this->decode($this->apiRequest('/members/' . $two->id, $staff, query: ['fields' => 'given_name,email']));
        $this->assertSame(['email', 'given_name', 'id'], $this->getNames($body['data']));

        //spaces are allowed, the identifier and a name asked twice are sent once
        $body = $this->decode(
            $this->apiRequest('/members/' . $two->id, $staff, query: ['fields' => 'id, status ,status'])
        );
        $this->assertSame(['id', 'status'], $this->getNames($body['data']));
        //labels are still translated
        $this->assertArrayHasKey('translated_label', $body['data']['status']);

        //the address is asked as a whole
        $body = $this->decode($this->apiRequest('/members/' . $two->id, $staff, query: ['fields' => 'address']));
        $this->assertSame(['address', 'id'], $this->getNames($body['data']));
        $this->assertArrayHasKey('formatted', $body['data']['address']);

        $body = $this->decode($this->apiRequest('/members', $staff, query: ['fields' => 'family_name']));
        $this->assertNotSame([], $body['data']);
        foreach ($body['data'] as $member) {
            $this->assertSame(['family_name', 'id'], $this->getNames($member));
        }

        //what a member is not allowed to see is not sent, without any error
        $this->login->logOut();
        $member = $this->createToken((int)$two->id);
        $response = $this->apiRequest('/me', $member, query: ['fields' => 'given_name,status,other_info_admin']);
        $this->assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        $this->assertSame(['given_name', 'id'], $this->getNames($body['data']));
        //token data is not part of the member
        $this->assertArrayHasKey('token', $body['meta']);

        //dues of the token owner and of their children are fields as others
        $body = $this->decode($this->apiRequest('/me', $member, query: ['fields' => 'dues_exempt']));
        $this->assertSame(['dues_exempt', 'id'], $this->getNames($body['data']));
        $response = $this->apiRequest('/me/children', $member, query: ['fields' => 'given_name,can_edit']);
        $this->assertSame(200, $response->getStatusCode());
        //parents are not a column, they are a field as others
        $body = $this->decode($this->apiRequest('/members/' . $two->id, $staff, query: ['fields' => 'parents']));
        $this->assertSame(['id' => (int)$two->id, 'parents' => []], $body['data']);

        $known = implode(', ', $this->api_container->get(MemberNormalizer::class)->getFields());
        foreach (['surname', 'family_name,', '', 'address.locality', 'password', 'mdp_adh'] as $fields) {
            foreach (['/me', '/me/children', '/members', '/members/' . $two->id] as $path) {
                $problem = $this->assertProblem($this->apiRequest($path, $staff, query: ['fields' => $fields]), 400);
                $this->assertSame(
                    'fields must be a comma separated list of: ' . $known
                        . ($path === '/me/children' ? ', can_edit.' : '.'),
                    $problem['detail']
                );
            }
        }
        //whether a child can be changed is only told in the list of children
        $this->assertProblem($this->apiRequest('/members', $staff, query: ['fields' => 'can_edit']), 400);
        $this->assertProblem($this->apiRequest('/members?fields[]=email', $staff), 400);
        //rights come first
        $this->assertProblem($this->apiRequest('/members', $member, query: ['fields' => 'surname']), 403);
    }

    /**
     * Fields of contributions, transactions and groups are selected the same way
     */
    public function testOtherFields(): void
    {
        $this->buildApi();
        $staff = $this->getStaffMember($this->getMemberOne());
        $contribution = $this->contributionFor($staff);
        $transaction = $this->transactionFor($staff, 92);
        $this->logSuperAdmin();
        $group = $this->container->make(Group::class);
        $group->setName('Selection ' . $this->seed);
        $this->assertTrue($group->store());
        $this->login->logOut();
        $token = $this->createToken((int)$staff->id);

        $cases = [
            '/contributions' => ['amount,member', ['amount', 'id', 'member'], ContributionNormalizer::FIELDS],
            '/contributions/' . $contribution->id => ['kind', ['id', 'kind'], ContributionNormalizer::FIELDS],
            '/transactions' => ['date', ['date', 'id'], TransactionNormalizer::FIELDS],
            '/transactions/' . $transaction->id => ['amount', ['amount', 'id'], TransactionNormalizer::FIELDS],
            '/groups' => ['name', ['id', 'name'], GroupNormalizer::FIELDS],
            '/groups/' . $group->getId() => ['created_at', ['created_at', 'id'], GroupNormalizer::FIELDS]
        ];
        foreach ($cases as $path => [$fields, $expected, $known]) {
            $body = $this->decode($this->apiRequest($path, $token, query: ['fields' => $fields]));
            $entries = array_is_list($body['data']) ? $body['data'] : [$body['data']];
            $this->assertNotSame([], $entries, $path);
            foreach ($entries as $entry) {
                $this->assertSame($expected, $this->getNames($entry), $path);
            }

            $problem = $this->assertProblem($this->apiRequest($path, $token, query: ['fields' => 'unknown']), 400);
            $this->assertSame(
                'fields must be a comma separated list of: ' . implode(', ', $known) . '.',
                $problem['detail']
            );
        }
    }

    /**
     * Lists are sorted as asked for
     */
    public function testSort(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $staff = $this->getStaffMember($one);
        $token = $this->createToken((int)$staff->id);

        //Durand, Hoarau
        $query = ['q' => 'FAKER' . $this->seed, 'field' => 'info'];
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['info_public_adh' => 'FAKER' . $this->seed]);
        $update->where->in(Adherent::PK, [$one->id, $two->id]);
        $this->zdb->execute($update);
        $ids = [(int)$one->id, (int)$two->id];
        $this->assertSame($ids, $this->getListed('/members', $token, $query));
        $this->assertSame($ids, $this->getListed('/members', $token, $query + ['sort' => 'family_name']));
        $this->assertSame(
            array_reverse($ids),
            $this->getListed('/members', $token, $query + ['sort' => '-family_name'])
        );
        $by_id = $ids;
        sort($by_id);
        $this->assertSame($by_id, $this->getListed('/members', $token, $query + ['sort' => 'id']));
        $this->assertSame(array_reverse($by_id), $this->getListed('/members', $token, $query + ['sort' => '-id']));
        //sorted twice the same way: the order is not inverted
        $this->assertSame($by_id, $this->getListed('/members', $token, $query + ['sort' => 'id']));

        $first = $this->contributionFor($staff);
        $second = $this->contributionFor($two);
        $contributions = [(int)$first->id, (int)$second->id];
        $this->assertSame($contributions, $this->getListed('/contributions', $token, ['sort' => 'id']));
        $this->assertSame(array_reverse($contributions), $this->getListed('/contributions', $token, ['sort' => '-id']));

        $small = $this->transactionFor($staff, 10);
        $big = $this->transactionFor($two, 500);
        $transactions = [(int)$small->id, (int)$big->id];
        $this->assertSame($transactions, $this->getListed('/transactions', $token, ['sort' => 'amount']));
        $this->assertSame(array_reverse($transactions), $this->getListed('/transactions', $token, ['sort' => '-amount']));

        //documented values are the known ones
        foreach (['/members', '/contributions', '/transactions'] as $path) {
            $sorts = null;
            foreach (self::notNull(OpenApiSpecification::findOperation('GET', $path))['parameters'] as $parameter) {
                if (($parameter['name'] ?? null) === 'sort') {
                    $sorts = $parameter['schema']['enum'];
                }
            }
            $this->assertIsArray($sorts, $path);
            foreach ($sorts as $sort) {
                $this->getListed($path, $token, ['sort' => $sort]);
            }
            foreach (['unknown', '', '-', '--id', '+id', 'id,amount', 'nom_adh'] as $sort) {
                $problem = $this->assertProblem($this->apiRequest($path, $token, query: ['sort' => $sort]), 400);
                $this->assertSame('sort must be one of: ' . implode(', ', $sorts) . '.', $problem['detail']);
            }
            $this->assertProblem($this->apiRequest($path . '?sort[]=id', $token), 400);
        }
    }
}
