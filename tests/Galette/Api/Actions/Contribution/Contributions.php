<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Tests\Api\Actions\Contribution;

use Galette\Access\Roles;
use Galette\Entity\Adherent;
use Galette\Entity\Contribution;
use Galette\Entity\ContributionsTypes;
use Galette\Tests\GaletteApiTestCase;

/**
 * Contributions reading tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Contributions extends GaletteApiTestCase
{
    protected int $seed = 20261217160000;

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
     * Identifiers of listed entries
     *
     * @param array<string, mixed> $body Decoded body
     *
     * @return list<int>
     */
    private function getIds(array $body): array
    {
        $ids = array_map(fn(array $entry): int => $entry['id'], $body['data']);
        sort($ids);
        return $ids;
    }

    /**
     * Members read their own contributions only
     */
    public function testMember(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $own = $this->contributionFor($one);
        $other = $this->contributionFor($two);
        $token = $this->createToken((int)$one->id);

        $body = $this->decode($this->apiRequest('/contributions', $token));
        $this->assertSame([(int)$own->id], $this->getIds($body));
        $this->assertSame(['total' => 1, 'page' => 1, 'per_page' => 20], $body['meta']);
        $this->assertSame((int)$one->id, $body['data'][0]['member']['id']);
        $this->assertSame(92.0, (float)$body['data'][0]['amount']);
        //days are named after what they are, and sent as such
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $body['data'][0]['record_date']);
        $this->assertArrayNotHasKey('date', $body['data'][0]);
        $this->assertArrayNotHasKey('info', $body['data'][0]);

        $body = $this->decode($this->apiRequest('/contributions', $token, query: ['member' => (string)$one->id]));
        $this->assertSame([(int)$own->id], $this->getIds($body));
        $problem = $this->assertProblem(
            $this->apiRequest('/contributions', $token, query: ['member' => (string)$two->id]),
            404
        );
        $this->assertSame('Member not found.', $problem['detail']);
        $this->assertProblem($this->apiRequest('/contributions', $token, query: ['member' => 'abc']), 400);

        $body = $this->decode($this->apiRequest('/contributions/' . $own->id, $token));
        $this->assertSame((int)$own->id, $body['data']['id']);

        //existing or not, the same answer, and nothing to fill logs with
        $problem = $this->assertProblem($this->apiRequest('/contributions/' . $other->id, $token), 404);
        $this->assertSame('Contribution not found.', $problem['detail']);
        $this->assertProblem($this->apiRequest('/contributions/999999', $token), 404);
        $this->assertProblem($this->apiRequest('/contributions/99999999999', $token), 404);
        $this->assertProblem($this->apiRequest('/contributions', $token, query: ['member' => '99999999999']), 400);
    }

    /**
     * Labels are sent as stored, and in the language of the token owner
     */
    public function testLabels(): void
    {
        $this->buildApi();
        $member = $this->getMemberOne();
        $contribution = $this->contributionFor($member);
        $token = $this->createToken((int)$member->id);
        $type = ['id' => (int)self::notNull($contribution->type)->id];
        $payment_type = ['id' => $contribution->getPaymentTypeId()];

        $original = $this->decode($this->apiRequest('/contributions/' . $contribution->id, $token))['data'];
        $this->assertSame(
            $type + ['label' => 'annual fee', 'translated_label' => 'annual fee'],
            $original['type']
        );

        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['pref_lang' => 'fr_FR'])->where([Adherent::PK => $member->id]);
        $this->zdb->execute($update);

        foreach (['/contributions/' . $contribution->id, '/contributions'] as $path) {
            $data = $this->decode($this->apiRequest($path, $token))['data'];
            $data = $data[0] ?? $data;
            $this->assertSame(
                $type + ['label' => 'annual fee', 'translated_label' => 'cotisation annuelle'],
                $data['type']
            );
            $this->assertSame(
                $payment_type + ['label' => 'Check', 'translated_label' => 'Chèque'],
                $data['payment_type']
            );
        }

        //a label nobody translated is sent as is
        $update = $this->zdb->update(ContributionsTypes::TABLE);
        $update->set(['libelle_type_cotis' => 'Family fee'])->where([ContributionsTypes::PK => $type['id']]);
        $this->zdb->execute($update);
        $this->buildApi();
        $data = $this->decode($this->apiRequest('/contributions/' . $contribution->id, $token))['data'];
        $this->assertSame(
            $type + ['label' => 'Family fee', 'translated_label' => 'Family fee'],
            $data['type']
        );
    }

    /**
     * Parents also read the contributions of their children
     */
    public function testParent(): void
    {
        $this->buildApi();
        $parent = $this->getMemberOne();
        $child = $this->getMemberTwo();
        $of_child = $this->contributionFor($child);
        $own = $this->contributionFor($parent);
        $token = $this->createToken((int)$parent->id);
        $body = $this->decode($this->apiRequest('/contributions', $token));
        $this->assertSame([(int)$own->id], $this->getIds($body));

        $this->zdb->dbal->insert(
            PREFIX_DB . Adherent::PARENTS_TABLE,
            [
                Adherent::PK => (int)$child->id,
                'id_parent' => (int)$parent->id,
                'creation_date' => date('Y-m-d H:i:s')
            ]
        );
        $body = $this->decode($this->apiRequest('/contributions', $token));
        $this->assertSame([(int)$of_child->id, (int)$own->id], $this->getIds($body));
        $this->assertSame(2, $body['meta']['total']);

        //a single member is still a single member
        $body = $this->decode($this->apiRequest('/contributions', $token, query: ['member' => (string)$parent->id]));
        $this->assertSame([(int)$own->id], $this->getIds($body));

        //children do not read the ones of their parent
        $body = $this->decode($this->apiRequest('/contributions', $this->createToken((int)$child->id)));
        $this->assertSame([(int)$of_child->id], $this->getIds($body));
    }

    /**
     * Staff members read every contribution, staff fields included
     */
    public function testStaff(): void
    {
        $this->buildApi();
        $two = $this->getMemberTwo();
        $other = $this->contributionFor($two);
        $staff = $this->getStaffMember($this->getMemberOne());
        $own = $this->contributionFor($staff);
        $token = $this->createToken((int)$staff->id);

        $body = $this->decode($this->apiRequest('/contributions', $token));
        $this->assertSame([(int)$other->id, (int)$own->id], $this->getIds($body));

        $body = $this->decode($this->apiRequest('/contributions', $token, query: ['member' => (string)$two->id]));
        $this->assertSame([(int)$other->id], $this->getIds($body));
        $this->assertSame(1, $body['meta']['total']);

        $body = $this->decode($this->apiRequest('/contributions/' . $other->id, $token));
        $this->assertSame('FAKER' . $this->seed, $body['data']['info']);

        //pages past the last one are empty
        $body = $this->decode($this->apiRequest('/contributions', $token, query: ['per_page' => '1', 'page' => '2']));
        $this->assertCount(1, $body['data']);
        $body = $this->decode($this->apiRequest('/contributions', $token, query: ['per_page' => '1', 'page' => '3']));
        $this->assertSame([], $body['data']);
        $this->assertSame(['total' => 2, 'page' => 3, 'per_page' => 1], $body['meta']);

        $this->assertProblem($this->apiRequest('/contributions', $token, query: ['per_page' => '101']), 400);
    }

    /**
     * Groups managers read contributions of their groups members, when allowed to
     */
    public function testGroupManager(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();
        $other = $this->contributionFor($two);
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$two]));
        $this->login->logOut();
        $token = $this->createToken((int)$one->id);

        $this->revokeFromRole(Roles::MANAGER, 'contribution:read');
        $this->assertSame([], $this->decode($this->apiRequest('/contributions', $token))['data']);
        $this->assertProblem($this->apiRequest('/contributions/' . $other->id, $token), 404);

        $this->grantToRole(Roles::MANAGER, 'contribution:read');
        //permissions are cached by the application: build a new one, as the next request would
        $this->buildApi();
        $body = $this->decode($this->apiRequest('/contributions', $token));
        $this->assertSame([(int)$other->id], $this->getIds($body));
        $body = $this->decode($this->apiRequest('/contributions/' . $other->id, $token));
        $this->assertSame((int)$other->id, $body['data']['id']);
    }
}
