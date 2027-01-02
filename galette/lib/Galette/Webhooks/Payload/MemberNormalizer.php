<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks\Payload;

use ArrayObject;
use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Entity\Adherent;
use Galette\Entity\FieldsConfig;
use Galette\Entity\Status;
use Galette\Entity\Title;
use InvalidArgumentException;
use Throwable;

use function Safe\preg_replace;

/**
 * Members normalizer
 *
 * Fields are filtered according to their visibility at the webhook access
 * level, as the members CSV export does for the logged-in user. The password
 * is never sent.
 *
 * Names are public ones, the same as OpenID Connect claims where there is one:
 * they do not follow the properties of the member object.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class MemberNormalizer implements Normalizer
{
    /** Columns always sent: a receiver has to know which member it is */
    private const array ALWAYS = ['id_adh'];
    private const array NEVER = ['mdp_adh'];
    /** Columns kept for a member summary, embedded in other objects data */
    private const array SUMMARY = ['id_adh', 'nom_adh', 'prenom_adh', 'societe_adh', 'email_adh'];
    private const array INTEGERS = ['id_adh'];
    private const array BOOLEANS = ['activite_adh', 'bool_admin_adh', 'bool_exempt_adh', 'bool_display_info'];
    /** Public names, where they are not the member object properties ones */
    private const array NAMES = [
        'nom_adh' => 'family_name',
        'prenom_adh' => 'given_name',
        'pref_lang' => 'locale',
        'tel_adh' => 'phone_number',
        'gsm_adh' => 'mobile_phone_number',
        'lieu_naissance' => 'birthplace',
        'gpgid' => 'gpg_id',
        'fingerprint' => 'gpg_fingerprint',
        'login_adh' => 'username',
        'info_public_adh' => 'other_info',
        'info_adh' => 'other_info_admin',
        'bool_exempt_adh' => 'dues_exempt',
        'bool_display_info' => 'publicly_listed'
    ];
    /** Kind of value of columns, where it is not a short string */
    private const array TYPES = [
        'id_adh' => 'integer',
        'id_statut' => 'label',
        'titre_adh' => 'label',
        'sexe_adh' => 'label',
        'ddn_adh' => 'date',
        'date_crea_adh' => 'date',
        'date_modif_adh' => 'date',
        'date_echeance' => 'date',
        'email_adh' => 'email',
        'tel_adh' => 'phone',
        'gsm_adh' => 'phone',
        'adresse_adh' => 'text',
        'info_adh' => 'text',
        'info_public_adh' => 'text'
    ];
    /** Columns sent together as the address, under their public names */
    private const array ADDRESS = [
        'adresse_adh' => 'street_address',
        'ville_adh' => 'locality',
        'region_adh' => 'region',
        'cp_adh' => 'postal_code',
        'pays_adh' => 'country'
    ];

    /**
     * Constructor
     *
     * @param Db                                  $zdb            Database instance
     * @param FieldsConfig                        $fields_config  Members fields configuration
     * @param array<string, array<string, mixed>> $members_fields Members fields definitions
     */
    public function __construct(
        private readonly Db $zdb,
        private readonly FieldsConfig $fields_config,
        #[Inject('members_fields')]
        private readonly array $members_fields
    ) {
    }

    /**
     * Can this normalizer handle given object?
     *
     * Removed members are only known from their database row.
     *
     * @param object $subject Object carried by the event
     */
    public function supports(object $subject): bool
    {
        return $subject instanceof Adherent
            || ($subject instanceof ArrayObject && isset($subject[Adherent::PK]));
    }

    /**
     * Normalize member
     *
     * @param object        $subject      Adherent, or database row of a removed member
     * @param int           $access_level Webhook access level
     * @param array<string> $granted      Columns sent whatever their visibility is
     *
     * @return array<string, mixed>
     */
    public function normalize(object $subject, int $access_level, array $granted = []): array
    {
        $row = $this->getRow($subject);
        $data = $this->normalizeRow($row, $access_level, $granted);
        //parents of a removed member are not known anymore
        return $subject instanceof Adherent ? $data + $this->getParentsOf((int)$row[Adherent::PK]) : $data;
    }

    /**
     * Normalize a member from its identifier
     *
     * @param int           $id           Member identifier
     * @param int           $access_level Access level the data is sent to
     * @param array<string> $granted      Columns sent whatever their visibility is
     *
     * @return ?array<string, mixed> Null if member does not exist
     */
    public function normalizeById(int $id, int $access_level, array $granted = []): ?array
    {
        $row = $this->loadRow($id);
        return $row === null ? null : $this->normalizeRow($row, $access_level, $granted) + $this->getParentsOf($id);
    }

    /**
     * Normalize members of a list, from their database rows
     *
     * @param iterable<ArrayObject<string, mixed>> $rows         Members rows
     * @param int                                  $access_level Access level the data is sent to
     * @param array<string>                        $granted      Columns sent whatever their visibility is
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeList(iterable $rows, int $access_level, array $granted = []): array
    {
        $members = [];
        foreach ($rows as $row) {
            $members[(int)$row[Adherent::PK]] = $row->getArrayCopy();
        }
        $parents = $this->getParents(array_keys($members));
        $data = [];
        foreach ($members as $id => $row) {
            $data[] = $this->normalizeRow($row, $access_level, $granted) + ['parents' => $parents[$id] ?? []];
        }
        return $data;
    }

    /**
     * Normalize a member summary, to be embedded in other objects data
     *
     * @param int $id           Member identifier
     * @param int $access_level Webhook access level
     *
     * @return ?array<string, mixed> Null if member does not exist anymore
     */
    public function summarize(int $id, int $access_level): ?array
    {
        $row = $this->loadRow($id);
        if ($row === null) {
            return null;
        }
        return $this->normalizeRow(
            array_intersect_key($row, array_flip(self::SUMMARY)),
            $access_level
        );
    }

    /**
     * Get parents of a member, always sent: a receiver has to know who members are attached to
     *
     * @param int $id Member identifier
     *
     * @return array{parents: list<array{id: int}>} Parents, the one attached first comes first
     */
    private function getParentsOf(int $id): array
    {
        return ['parents' => $this->getParents([$id])[$id] ?? []];
    }

    /**
     * Get parents of members
     *
     * Each parent is an object, so that what its link allows can be told later.
     *
     * @param list<int> $ids Members identifiers
     *
     * @return array<int, list<array{id: int}>> Parents per member, the one attached first comes first
     */
    private function getParents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $select = $this->zdb->select(Adherent::PARENTS_TABLE);
        $select->columns([Adherent::PK, 'id_parent'])
            ->where([Adherent::PK => $ids])
            ->order(['creation_date ASC', 'id_parent ASC']);
        $parents = [];
        foreach ($this->zdb->execute($select) as $row) {
            $parents[(int)$row->{Adherent::PK}][] = ['id' => (int)$row->id_parent];
        }
        return $parents;
    }

    /**
     * Get names of the fields, whoever they are sent to
     *
     * @return list<string>
     */
    public function getFields(): array
    {
        $names = [];
        foreach ($this->members_fields as $column => $definition) {
            if (in_array($column, self::NEVER, strict: true) || !FieldsConfig::isColumn($definition)) {
                continue;
            }
            $names[] = isset(self::ADDRESS[$column]) ? 'address' : $this->getName($column);
        }
        //not a column: parents are read from their own table
        $names[] = 'parents';
        return array_values(array_unique($names));
    }

    /**
     * Describe the fields sent to an access level, as the member card orders them
     *
     * @param int           $access_level Access level the data is sent to
     * @param array<string> $granted      Columns sent whatever their visibility is
     *
     * @return list<array{column: string, name: string, type: string, category: array{id: int, label: string}}>
     *         Names of the address parts are paths: address.locality
     */
    public function describe(int $access_level, array $granted = []): array
    {
        $always = [...self::ALWAYS, ...$granted];
        $categorized = $this->fields_config->getCategorizedFields();
        $fields = [];
        foreach ($this->fields_config->getCategories() as $category) {
            foreach ($categorized[$category['id']] ?? [] as $field) {
                $described = $this->describeColumn((string)$field['field_id'], $access_level, $always);
                if ($described !== null) {
                    $fields[] = $described + ['category' => $category];
                }
            }
        }
        return $fields;
    }

    /**
     * Describe the field of a column
     *
     * @param string        $column       Column name
     * @param int           $access_level Access level the data is sent to
     * @param array<string> $always       Columns sent whatever their visibility is
     *
     * @return ?array{column: string, name: string, type: string} Null if the field is not sent
     */
    private function describeColumn(string $column, int $access_level, array $always): ?array
    {
        if ($column === 'parent_id') {
            //not a column: parents are read from their own table, and always sent
            return ['column' => $column, 'name' => 'parents', 'type' => 'members'];
        }
        if (
            !$this->isSent($column, $access_level, $always)
            || !FieldsConfig::isColumn($this->members_fields[$column])
        ) {
            return null;
        }
        return [
            'column' => $column,
            'name' => isset(self::ADDRESS[$column])
                ? 'address.' . self::ADDRESS[$column]
                : $this->getName($column),
            'type' => in_array($column, self::BOOLEANS, strict: true)
                ? 'boolean'
                : self::TYPES[$column] ?? 'string'
        ];
    }

    /**
     * Get the public name of a column
     *
     * @param string $column Column name
     */
    private function getName(string $column): string
    {
        return self::NAMES[$column] ?? (string)($this->members_fields[$column]['propname'] ?? $column);
    }

    /**
     * Is a column sent to an access level?
     *
     * @param string        $column       Column name
     * @param int           $access_level Access level the data is sent to
     * @param array<string> $always       Columns sent whatever their visibility is
     */
    private function isSent(string $column, int $access_level, array $always): bool
    {
        return !in_array($column, self::NEVER, strict: true)
            && isset($this->members_fields[$column])
            && (
                in_array($column, $always, strict: true)
                || $this->fields_config->isVisibleFor($column, $access_level)
            );
    }

    /**
     * Get raw database values
     *
     * Values are read again from the database, so that data is the stored one,
     * with raw dates, rather than the object possibly formatted ones.
     *
     * @param object $subject Adherent or database row
     *
     * @return array<string, mixed>
     */
    private function getRow(object $subject): array
    {
        if ($subject instanceof ArrayObject) {
            return $subject->getArrayCopy();
        }
        if (!$subject instanceof Adherent) {
            throw new InvalidArgumentException('Unsupported subject ' . $subject::class);
        }
        return $this->loadRow((int)$subject->id) ?? [Adherent::PK => $subject->id];
    }

    /**
     * Load member row
     *
     * @param int $id Member identifier
     *
     * @return ?array<string, mixed>
     */
    private function loadRow(int $id): ?array
    {
        $select = $this->zdb->select(Adherent::TABLE);
        $select->where([Adherent::PK => $id])->limit(1);
        $row = $this->zdb->execute($select)->current();
        return $row instanceof ArrayObject ? $row->getArrayCopy() : null;
    }

    /**
     * Filter and convert values
     *
     * @param array<string, mixed> $row          Database values
     * @param int                  $access_level Webhook access level
     * @param array<string>        $granted      Columns sent whatever their visibility is
     *
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row, int $access_level, array $granted = []): array
    {
        $always = [...self::ALWAYS, ...$granted];
        $data = [];
        $address = [];
        foreach ($row as $column => $value) {
            if (!$this->isSent($column, $access_level, $always)) {
                continue;
            }

            if (isset(self::ADDRESS[$column])) {
                $address[self::ADDRESS[$column]] = $this->convert($column, $value);
                continue;
            }

            $data[$this->getName($column)] = match ($column) {
                'id_statut' => $this->getStatus($value),
                'titre_adh' => $this->getTitle($value),
                'sexe_adh' => $this->getGender($value),
                'pref_lang' => $this->getLocale($value),
                default => $this->convert($column, $value),
            };
        }
        if ($address !== []) {
            $data['address'] = ['formatted' => self::formatAddress($address)];
            //in the order of the claim, whatever the one of columns is
            foreach (self::ADDRESS as $name) {
                if (array_key_exists($name, $address)) {
                    $data['address'][$name] = $address[$name];
                }
            }
        }
        return $data;
    }

    /**
     * Get an address as written on a mailing label
     *
     * @param array<string, ?string> $address Address parts, under their public names
     *
     * @return ?string Null if there is nothing to write
     */
    public static function formatAddress(array $address): ?string
    {
        $lines = array_filter(
            [
                (string)($address['street_address'] ?? ''),
                trim(($address['postal_code'] ?? '') . ' ' . ($address['locality'] ?? '')),
                (string)($address['region'] ?? ''),
                (string)($address['country'] ?? '')
            ],
            static fn(string $line): bool => $line !== ''
        );
        return $lines === [] ? null : implode("\n", $lines);
    }

    /**
     * Convert a database value
     *
     * @param string $column Column name
     * @param mixed  $value  Raw value
     */
    private function convert(string $column, mixed $value): mixed
    {
        if (in_array($column, self::BOOLEANS, strict: true)) {
            //never null: a boolean that is not set is false
            return in_array($value, [true, 1, '1', 't', 'true'], strict: true);
        }
        if ($value === null || $value === '') {
            return null;
        }
        if (in_array($column, self::INTEGERS, strict: true)) {
            return (int)$value;
        }
        return $value;
    }

    /**
     * Get gender identifier and label
     *
     * @param mixed $value Gender
     *
     * @return ?array{id: int, label: string}
     */
    private function getGender(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        return ['id' => (int)$value, 'label' => Adherent::getGenderLabel((int)$value, translated: false)];
    }

    /**
     * Get language as a BCP 47 tag, as OpenID Connect locale claim is
     *
     * @param mixed $value Language, as stored: fr_FR, or fr_FR.utf8
     */
    private function getLocale(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        return str_replace('_', '-', preg_replace('/[.@].*$/', '', (string)$value));
    }

    /**
     * Get status identifier and label
     *
     * @param mixed $value Status identifier
     *
     * @return ?array{id: int, label: string}
     */
    private function getStatus(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        $label = (new Status($this->zdb))->getLabel((int)$value, translated: false);
        return ['id' => (int)$value, 'label' => (string)$label];
    }

    /**
     * Get title identifier and label
     *
     * @param mixed $value Title identifier
     *
     * @return ?array{id: int, label: string}
     */
    private function getTitle(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $title = new Title($this->zdb, (int)$value);
            return ['id' => (int)$value, 'label' => (string)$title->short];
        } catch (Throwable) {
            // no log: already logged by AbstractEntity::load()
            return ['id' => (int)$value, 'label' => ''];
        }
    }
}
