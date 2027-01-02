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

namespace Galette\Tests\Api\Actions\Member;

use Galette\Entity\Adherent;
use Galette\Tests\GaletteApiTestCase;

use function Safe\preg_match;

/**
 * Members fields tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ListFields extends GaletteApiTestCase
{
    protected int $seed = 20261229150000;

    /**
     * Get the fields a token owner is told about
     *
     * @param int $id Member id of the token owner
     *
     * @return array{0: string, 1: array<string, array<string, mixed>>} Token, and fields by name
     */
    private function getDescribed(int $id): array
    {
        $this->login->logOut();
        $token = $this->createToken($id);
        $response = $this->apiRequest('/members/fields', $token);
        $this->assertSame(200, $response->getStatusCode(), (string)$response->getBody());
        $fields = $this->decode($response)['data'];
        $names = array_column($fields, 'name');
        $this->assertSame(array_unique($names), $names);
        return [$token, array_combine($names, $fields)];
    }

    /**
     * Get the names of the fields of a member, parts of the address as paths
     *
     * @param array<string, mixed> $member Member, as the API sends it
     *
     * @return list<string>
     */
    private function getNames(array $member): array
    {
        $names = [];
        foreach ($member as $name => $value) {
            if ($name !== 'address') {
                $names[] = $name;
                continue;
            }
            foreach (array_keys($value) as $part) {
                if ($part !== 'formatted') {
                    $names[] = 'address.' . $part;
                }
            }
        }
        sort($names);
        return $names;
    }

    /**
     * Check a value is of the kind its field tells
     *
     * @param string $type  Type of the field
     * @param mixed  $value Value sent for a member
     * @param string $name  Name of the field
     */
    private function assertType(string $type, mixed $value, string $name): void
    {
        if ($type === 'boolean') {
            $this->assertIsBool($value, $name);
            return;
        }
        if ($type === 'members') {
            $this->assertIsList($value, $name);
            return;
        }
        if ($value === null) {
            return;
        }
        match ($type) {
            'integer' => $this->assertIsInt($value, $name),
            'label' => $this->assertSame(['id', 'label', 'translated_label'], array_keys($value), $name),
            'date' => $this->assertSame(1, preg_match('/^\d{4}-\d{2}-\d{2}$/', $value), $name),
            default => $this->assertIsString($value, $name)
        };
    }

    /**
     * Fields listed are the ones members are sent with, for a simple member, a group manager and a staff member
     */
    public function testFields(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $two = $this->getMemberTwo();

        //a simple member
        [$token, $member_fields] = $this->getDescribed((int)$two->id);
        $me = $this->decode($this->apiRequest('/me', $token))['data'];
        $names = array_keys($member_fields);
        sort($names);
        $this->assertSame($this->getNames($me), $names);
        $this->assertArrayNotHasKey('status', $member_fields);
        $this->assertArrayNotHasKey('other_info_admin', $member_fields);
        $this->assertArrayNotHasKey('password', $member_fields);
        //dues of the token owner are always sent
        $this->assertSame('date', $member_fields['due_date']['type']);
        $this->assertSame('boolean', $member_fields['dues_exempt']['type']);

        //a group manager
        $group = $this->logGroupManager();
        $this->assertTrue($group->setMembers([$two]));
        [$token, $manager_fields] = $this->getDescribed((int)$one->id);
        $me = $this->decode($this->apiRequest('/me', $token))['data'];
        $names = array_keys($manager_fields);
        sort($names);
        $this->assertSame($this->getNames($me), $names);
        $this->assertSame([], array_diff_key($member_fields, $manager_fields));
        $this->assertArrayHasKey('number', $manager_fields);
        $this->assertArrayNotHasKey('number', $member_fields);
        $this->assertArrayNotHasKey('other_info_admin', $manager_fields);
        //members they manage are sent with nothing else
        $managed = $this->decode($this->apiRequest('/members/' . $two->id, $token))['data'];
        $this->assertSame([], array_diff($this->getNames($managed), $names));

        //a staff member
        $staff = $this->getStaffMember($one);
        [$token, $staff_fields] = $this->getDescribed((int)$staff->id);
        $this->assertSame([], array_diff_key($manager_fields, $staff_fields));
        $this->assertArrayHasKey('status', $staff_fields);
        $this->assertArrayHasKey('other_info_admin', $staff_fields);
        $this->assertArrayNotHasKey('password', $staff_fields);
        $this->assertArrayNotHasKey('address', $staff_fields);
        $this->assertArrayNotHasKey('address.formatted', $staff_fields);
        foreach ([$staff->id, $two->id] as $id) {
            $member = $this->decode($this->apiRequest('/members/' . $id, $token))['data'];
            $names = array_keys($staff_fields);
            sort($names);
            $this->assertSame($this->getNames($member), $names);
            foreach ($staff_fields as $name => $field) {
                $value = str_starts_with($name, 'address.')
                    ? $member['address'][substr($name, 8)]
                    : $member[$name];
                $this->assertType($field['type'], $value, $name);
            }
        }

        $types = array_column($staff_fields, 'type', 'name');
        $this->assertSame('integer', $types['id']);
        $this->assertSame('string', $types['family_name']);
        $this->assertSame('label', $types['status']);
        $this->assertSame('label', $types['gender']);
        $this->assertSame('email', $types['email']);
        $this->assertSame('phone', $types['mobile_phone_number']);
        $this->assertSame('text', $types['address.street_address']);
        $this->assertSame('string', $types['address.locality']);
        $this->assertSame('members', $types['parents']);
        $this->assertSame('boolean', $types['active']);
        $this->assertSame('date', $types['birthdate']);
    }

    /**
     * Fields come as the member card orders them, with their labels
     */
    public function testLabelsAndOrder(): void
    {
        $this->buildApi();
        $one = $this->getMemberOne();
        $staff = $this->getStaffMember($one);

        [, $fields] = $this->getDescribed((int)$staff->id);
        $identity = ['id' => 1, 'label' => 'Identity', 'translated_label' => 'Identity'];
        $this->assertSame(
            [
                'name' => 'family_name',
                'label' => 'Name',
                'translated_label' => 'Name',
                'type' => 'string',
                'category' => $identity
            ],
            $fields['family_name']
        );
        //categories are ordered as the card is: identity, contact, then Galette data
        $categories = array_values(array_unique(array_column(array_column($fields, 'category'), 'id')));
        $this->assertSame([1, 3, 2], $categories);
        $names = array_keys($fields);
        $positions = array_flip($names);
        $this->assertLessThan($positions['given_name'], $positions['family_name']);
        $this->assertLessThan($positions['status'], $positions['email']);

        //in the language of the token owner, without the colon of forms
        $update = $this->zdb->update(Adherent::TABLE);
        $update->set(['pref_lang' => 'fr_FR'])->where([Adherent::PK => $staff->id]);
        $this->zdb->execute($update);
        [$token, $fields] = $this->getDescribed((int)$staff->id);
        $this->assertSame('Name', $fields['family_name']['label']);
        $this->assertSame('Nom', $fields['family_name']['translated_label']);
        $this->assertSame('Zip Code', $fields['address.postal_code']['label']);
        $this->assertSame('Code Postal', $fields['address.postal_code']['translated_label']);
        $this->assertSame(
            ['id' => 1, 'label' => 'Identity', 'translated_label' => 'Identité'],
            $fields['family_name']['category']
        );
        foreach ($fields as $name => $field) {
            foreach ([$field['label'], $field['translated_label'], $field['category']['translated_label']] as $label) {
                $this->assertSame(0, preg_match('/[\s:]$/u', $label), $name);
                $this->assertNotSame('', $label, $name);
            }
        }

        //labels of values still are in French afterwards
        $member = $this->decode($this->apiRequest('/me', $token))['data'];
        $this->assertSame('Non spécifié', $member['gender']['translated_label']);
    }

    /**
     * A token is needed, and the path is not taken for a member
     */
    public function testAccess(): void
    {
        $this->buildApi();
        $this->assertProblem($this->apiRequest('/members/fields'), 401);
        $this->setApiEnabled(enabled: false);
        $this->assertProblem($this->apiRequest('/members/fields'), 403);
    }
}
