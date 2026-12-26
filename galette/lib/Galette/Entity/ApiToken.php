<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use DateTimeInterface;
use Galette\Core\Db;
use Galette\Core\Logs;
use Galette\Entity\Attributes\Column;
use Galette\Util\Html;
use Galette\Util\IpRange;
use Laminas\Db\Sql\Select;
use Safe\DateTimeImmutable;
use Throwable;

use function Safe\preg_match;
use function Safe\preg_split;

/**
 * API personal access token
 *
 * A token acts on behalf of the member it belongs to, within its scopes. Only
 * a hash of it is stored: the token itself is shown once, when it is created.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class ApiToken extends AbstractEntity
{
    public const string TABLE = 'api_tokens';
    public const string PK = 'id_token';

    /** Tokens prefix, so that a leaked one can be recognized */
    public const string PREFIX = 'gal_';
    /** Read members and their data */
    public const string SCOPE_READ = 'read';
    /** Known scopes */
    public const array SCOPES = [self::SCOPE_READ];
    public const int NAME_MAX_LENGTH = 100;
    /** Addresses and networks a token can be limited to */
    public const int MAX_ALLOWED_ADDRESSES = 50;

    /** Seconds between two writes of the last use date */
    private const int TOUCH_INTERVAL = 60;
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    /** Prefix followed by 32 random bytes, base64url encoded without padding */
    private const string FORMAT = '/^' . self::PREFIX . '[A-Za-z0-9_-]{43}$/';

    #[Column(self::PK)]
    protected int $id;
    #[Column(Adherent::PK, updatable: false)]
    private int $id_adh;
    /** Application the token has been given to, null for a personal one */
    #[Column(OAuthClient::PK, updatable: false)]
    private ?int $id_client = null;
    #[Column('name')]
    private string $name = '';
    /** Only set at creation: the token cannot be changed afterwards */
    #[Column('token_hash', updatable: false)]
    private string $token_hash = '';
    /** Space separated scopes */
    #[Column('scopes')]
    private string $scopes = self::SCOPE_READ;
    /** Space separated addresses and networks, null for no limit */
    #[Column('allowed_addresses')]
    private ?string $allowed_addresses = null;
    #[Column('creation_date', updatable: false)]
    private string $creation_date;
    #[Column('last_used_date')]
    private ?string $last_used_date = null;
    #[Column('expiration_date')]
    private ?string $expiration_date = null;

    /** Token itself, only known right after its creation */
    private ?string $token = null;

    /**
     * Main constructor
     *
     * @param Db                                 $zdb  Database instance
     * @param int|ArrayObject<string,mixed>|null $args Token id, or database row
     */
    public function __construct(Db $zdb, int|ArrayObject|null $args = null)
    {
        parent::__construct($zdb);
        if (is_int($args)) {
            $this->load($args);
        } elseif ($args instanceof ArrayObject) {
            $this->loadFromRS($args);
        }
    }

    /**
     * Find the valid token matching a presented one
     *
     * @param Db     $zdb   Database instance
     * @param string $token Token presented by the client
     *
     * @return ?self null when the token is unknown, malformed or expired
     */
    public static function findByToken(Db $zdb, string $token): ?self
    {
        $api_token = self::findByTokenEvenExpired($zdb, $token);
        return $api_token?->isExpired() === false ? $api_token : null;
    }

    /**
     * Find the token matching a presented one, that may have expired
     *
     * @param Db     $zdb   Database instance
     * @param string $token Token presented by the client
     *
     * @return ?self null when the token is unknown or malformed
     */
    public static function findByTokenEvenExpired(Db $zdb, string $token): ?self
    {
        if (preg_match(self::FORMAT, $token) !== 1) {
            return null;
        }

        $select = $zdb->select(self::TABLE);
        $select->where(['token_hash' => self::hash($token)])->limit(1);
        $row = $zdb->execute($select)->current();
        return $row instanceof ArrayObject ? new self($zdb, $row) : null;
    }

    /**
     * Get tokens, of one member or of all of them
     *
     * @param Db    $zdb     Database instance
     * @param ?int  $id_adh  Member id, null for all members
     * @param ?bool $expired Only the expired tokens, or only the others; null for all.
     *                       Those of applications are renewed: they are never seen as expired.
     *
     * @return array<int, self>
     */
    public static function getList(Db $zdb, ?int $id_adh = null, ?bool $expired = null): array
    {
        $select = $zdb->select(self::TABLE);
        if ($id_adh !== null) {
            $select->where([Adherent::PK => $id_adh]);
        }
        if ($expired !== null) {
            $now = (new DateTimeImmutable())->format(self::DATETIME_FORMAT);
            if ($expired) {
                $select->where->isNull('id_client')->lessThanOrEqualTo('expiration_date', $now);
            } else {
                $select->where->nest()
                    ->isNotNull('id_client')
                    ->or->isNull('expiration_date')
                    ->or->greaterThan('expiration_date', $now)
                    ->unnest();
            }
        }
        $select->order([Adherent::PK, self::PK]);

        $tokens = [];
        foreach ($zdb->execute($select) as $row) {
            $token = new self($zdb, $row);
            $tokens[$token->getId()] = $token;
        }
        return $tokens;
    }

    /**
     * Get the ids of the members who have tokens
     *
     * @param Db $zdb Database instance
     *
     * @return list<int>
     */
    public static function getOwners(Db $zdb): array
    {
        $select = $zdb->select(self::TABLE);
        $select->quantifier(Select::QUANTIFIER_DISTINCT)->columns([Adherent::PK]);
        $owners = [];
        foreach ($zdb->execute($select) as $row) {
            $owners[] = (int)$row->{Adherent::PK};
        }
        return $owners;
    }

    /**
     * Does a member have personal tokens that still work?
     *
     * @param Db  $zdb    Database instance
     * @param int $id_adh Member id
     */
    public static function hasPersonal(Db $zdb, int $id_adh): bool
    {
        foreach (self::getList($zdb, $id_adh) as $token) {
            if (!$token->isFromApplication() && !$token->isExpired()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Hash a token for storage and lookup
     *
     * Tokens are long random strings: a fast hash is enough, there is
     * nothing to guess from it. A cryptographic one is still required, since
     * it stands in for a secret.
     *
     * @param string $token Token
     */
    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Generate the token before storing it
     */
    protected function preInsert(): bool
    {
        if ($this->token_hash === '') {
            $this->token = self::PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $this->token_hash = self::hash($this->token);
        }
        $this->creation_date = date(self::DATETIME_FORMAT);
        return true;
    }

    /**
     * Validate token data
     *
     * @return array<string> Errors
     */
    public function validate(): array
    {
        $errors = [];
        if (!isset($this->id_adh)) {
            $errors[] = _T('A token must belong to a member.');
        }
        if (trim($this->name) === '') {
            $errors[] = _T('Name is mandatory.');
        } elseif (mb_strlen($this->name) > self::NAME_MAX_LENGTH) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of characters
                _T('Name must not exceed %1$d characters.'),
                self::NAME_MAX_LENGTH
            );
        }
        $scopes = $this->getScopes();
        if ($scopes === [] || array_diff($scopes, self::SCOPES) !== []) {
            $errors[] = _T('Invalid scopes.');
        }
        $addresses = $this->getAllowedAddresses();
        foreach ($addresses as $address) {
            if (IpRange::normalize($address) === null) {
                $errors[] = sprintf(
                    //TRANS: %1$s is what was entered in place of an IP address
                    _T('"%1$s" is not a valid IP address or range.'),
                    $address
                );
            }
        }
        if (count($addresses) > self::MAX_ALLOWED_ADDRESSES) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of addresses
                _T('A token cannot have more than %1$d allowed addresses.'),
                self::MAX_ALLOWED_ADDRESSES
            );
        }
        if ($this->expiration_date !== null && $this->isExpired()) {
            $errors[] = _T('Expiration date must be in the future.');
        }
        return $errors;
    }

    /**
     * Lock the token until the end of the transaction
     *
     * @return bool Whether it still exists: an application may have just replaced it
     */
    public function lock(): bool
    {
        return $this->zdb->qb()
            ->select(self::PK)
            ->from(PREFIX_DB . self::TABLE)
            ->where(self::PK . ' = :id')
            ->setParameter('id', $this->id)
            ->forUpdate()
            ->executeQuery()
            ->fetchOne() !== false;
    }

    /**
     * Record the token has been used
     *
     * Written at most once a minute: a client calling the API in a loop must
     * not turn every read into a write.
     */
    public function touch(): void
    {
        $now = new DateTimeImmutable();
        if (
            $this->last_used_date !== null
            && $now->getTimestamp() - (new DateTimeImmutable($this->last_used_date))->getTimestamp() < self::TOUCH_INTERVAL
        ) {
            return;
        }

        $this->last_used_date = $now->format(self::DATETIME_FORMAT);
        try {
            $update = $this->zdb->update(self::TABLE);
            $update->set(['last_used_date' => $this->last_used_date])->where([self::PK => $this->id]);
            $this->zdb->execute($update);
        } catch (Throwable $e) {
            //the request goes on: the last use date is informative only
            Logs::exception($e, 'Cannot record API token #' . $this->id . ' last use');
        }
    }

    /**
     * Has the token expired?
     */
    public function isExpired(): bool
    {
        return $this->expiration_date !== null
            && new DateTimeImmutable($this->expiration_date) <= new DateTimeImmutable();
    }

    /**
     * Is a scope granted to the token?
     *
     * @param string $scope Scope
     */
    public function hasScope(string $scope): bool
    {
        return in_array($scope, $this->getScopes(), strict: true);
    }

    /**
     * Get the token itself
     *
     * @return ?string null but right after its creation
     */
    public function getToken(): ?string
    {
        return $this->token;
    }

    /**
     * Get the id of the member the token belongs to
     */
    public function getMemberId(): int
    {
        return $this->id_adh;
    }

    /**
     * Set the member the token belongs to
     *
     * @param int $id_adh Member id
     */
    public function setMemberId(int $id_adh): self
    {
        $this->id_adh = $id_adh;
        return $this;
    }

    /**
     * Get name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Set name
     *
     * @param string $name Name, to recognize the token
     */
    public function setName(string $name): self
    {
        $this->name = trim(Html::strip($name));
        return $this;
    }

    /**
     * Set the application the token is given to
     *
     * @param OAuthClient $client Application
     */
    public function setClient(OAuthClient $client): self
    {
        $this->id_client = $client->getId();
        $this->name = $client->getName();
        return $this;
    }

    /**
     * Has the token been given to an application the member authorized?
     *
     * Such a token is short-lived, and replaced by the application.
     */
    public function isFromApplication(): bool
    {
        return $this->id_client !== null;
    }

    /**
     * Get the id of the application the token has been given to
     *
     * @return ?int null for a personal token
     */
    public function getApplicationId(): ?int
    {
        return $this->id_client;
    }

    /**
     * Get scopes
     *
     * @return array<string>
     */
    public function getScopes(): array
    {
        return array_values(array_filter(explode(' ', $this->scopes)));
    }

    /**
     * Set scopes
     *
     * @param array<string> $scopes Scopes
     */
    public function setScopes(array $scopes): self
    {
        $this->scopes = implode(' ', array_unique($scopes));
        return $this;
    }

    /**
     * Can the token be used from an address?
     *
     * @param string $address Client IP address, empty if unknown
     */
    public function isAllowedFrom(string $address): bool
    {
        $allowed = $this->getAllowedAddresses();
        foreach ($allowed as $range) {
            if (IpRange::contains($range, $address)) {
                return true;
            }
        }
        return $allowed === [];
    }

    /**
     * Get IP addresses and networks the token can be used from
     *
     * @return array<string> Empty for no limit
     */
    public function getAllowedAddresses(): array
    {
        return $this->allowed_addresses === null ? [] : explode(' ', $this->allowed_addresses);
    }

    /**
     * Set IP addresses and networks the token can be used from
     *
     * Invalid ones are kept as they are: validation reports them.
     *
     * @param string $addresses Addresses and networks, separated with spaces, commas or line breaks;
     *                          empty for no limit
     */
    public function setAllowedAddresses(string $addresses): self
    {
        $ranges = array_map(
            fn(string $range): string => IpRange::normalize($range) ?? $range,
            preg_split('/[\s,;]+/', $addresses, flags: PREG_SPLIT_NO_EMPTY)
        );
        $this->allowed_addresses = $ranges === [] ? null : implode(' ', array_unique($ranges));
        return $this;
    }

    /**
     * Get creation date
     */
    public function getCreationDate(): string
    {
        return $this->creation_date;
    }

    /**
     * Get last use date
     */
    public function getLastUsedDate(): ?string
    {
        return $this->last_used_date;
    }

    /**
     * Get expiration date
     */
    public function getExpirationDate(): ?string
    {
        return $this->expiration_date;
    }

    /**
     * Set expiration date
     *
     * @param ?DateTimeInterface $date Expiration date, null for a token that never expires
     */
    public function setExpirationDate(?DateTimeInterface $date): self
    {
        //stored without its time zone: in the one it will be read back with
        $this->expiration_date = $date === null
            ? null
            : (new DateTimeImmutable('@' . $date->getTimestamp()))
                ->setTimezone((new DateTimeImmutable())->getTimezone())
                ->format(self::DATETIME_FORMAT);
        return $this;
    }
}
