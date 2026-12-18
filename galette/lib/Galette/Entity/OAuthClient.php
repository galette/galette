<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Entity;

use ArrayObject;
use Galette\Core\Db;
use Galette\Entity\Attributes\Column;
use Galette\OAuth\Consents;
use Galette\OAuth\OpenIdProvider;
use Galette\Util\Html;
use Safe\Exceptions\UrlException;
use SensitiveParameter;

use function Safe\parse_url;
use function Safe\preg_match;
use function Safe\preg_split;

/**
 * Application members can give an access to the API
 *
 * A confidential one runs on a server and proves who it is with a secret. A
 * public one, on a phone or in a browser, cannot keep any: only its redirect
 * URIs, and PKCE, tell it from another.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class OAuthClient extends AbstractEntity
{
    public const string TABLE = 'oauth_clients';
    public const string PK = 'id_client';

    /**
     * Scopes applications may be given
     *
     * Not the ones of personal tokens: members must not be offered those only
     * applications need.
     */
    public const array SCOPES = [...OpenIdProvider::SCOPES, ApiToken::SCOPE_READ];
    /** Who can use the application: any active member */
    public const string ACCESS_ACTIVE = 'active';
    /** Members whose dues are up to date */
    public const string ACCESS_UP_TO_DATE = 'uptodate';
    /** Staff members and administrators */
    public const string ACCESS_STAFF = 'staff';
    /** Same, along with groups managers */
    public const string ACCESS_MANAGERS = 'managers';
    public const array ACCESS_LEVELS = [
        self::ACCESS_ACTIVE,
        self::ACCESS_UP_TO_DATE,
        self::ACCESS_MANAGERS,
        self::ACCESS_STAFF
    ];
    private const int CLIENT_ID_MAX_LENGTH = 64;
    public const int NAME_MAX_LENGTH = 100;
    public const int MAX_REDIRECT_URIS = 10;
    private const int REDIRECT_URI_MAX_LENGTH = 2048;
    /** Secrets prefix, so that a leaked one can be recognized */
    public const string SECRET_PREFIX = 'gos_';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';
    private const array LOOPBACK_HOSTS = ['127.0.0.1'];

    #[Column(self::PK)]
    protected int $id;
    #[Column('name')]
    private string $name = '';
    /** Public identifier; set at creation */
    #[Column('client_id', updatable: false)]
    private string $client_id = '';
    /** Null for a public application; set at creation */
    #[Column('secret_hash', updatable: false)]
    private ?string $secret_hash = null;
    /** One per line */
    #[Column('redirect_uris')]
    private string $redirect_uris = '';
    /** Space separated scopes the application can ask for */
    #[Column('scopes')]
    private string $scopes = ApiToken::SCOPE_READ;
    #[Column('active')]
    private bool $active = true;
    /** Application of the association itself: members are not asked whether they agree */
    #[Column('trusted')]
    private bool $trusted = false;
    /** One of self::ACCESS_LEVELS */
    #[Column('access_level')]
    private string $access_level = self::ACCESS_ACTIVE;
    /** Where members may be sent back to once logged out, one per line */
    #[Column('logout_uris')]
    private ?string $logout_uris = null;
    #[Column('creation_date', updatable: false)]
    private string $creation_date;

    private bool $confidential = false;
    /** Secret itself, only known right after its creation */
    private ?string $secret = null;

    /**
     * Main constructor
     *
     * @param Db                                       $zdb  Database instance
     * @param int|ArrayObject<string, int|string>|null $args Application id, or database row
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
     * Find an application from its public identifier
     *
     * @param Db     $zdb       Database instance
     * @param string $client_id Public identifier
     */
    public static function findByClientId(Db $zdb, string $client_id): ?self
    {
        $select = $zdb->select(self::TABLE);
        $select->where(['client_id' => $client_id])->limit(1);
        $row = $zdb->execute($select)->current();
        return $row instanceof ArrayObject ? new self($zdb, $row) : null;
    }

    /**
     * Get all applications
     *
     * @return array<int, self>
     */
    public static function getList(Db $zdb): array
    {
        $select = $zdb->select(self::TABLE);
        $select->order(['name', self::PK]);

        $clients = [];
        foreach ($zdb->execute($select) as $row) {
            $client = new self($zdb, $row);
            $clients[$client->getId()] = $client;
        }
        return $clients;
    }

    /**
     * Generate identifier, and secret if there must be one
     */
    protected function preInsert(): bool
    {
        if ($this->client_id === '') {
            $this->client_id = bin2hex(random_bytes(16));
        }
        if ($this->confidential && $this->secret_hash === null) {
            $this->generateSecret();
        }
        $this->creation_date = date(self::DATETIME_FORMAT);
        return true;
    }

    /**
     * Turning an application off revokes the accesses it has been given
     */
    protected function postUpdate(): bool
    {
        if (!$this->active) {
            (new Consents($this->zdb))->revokeAll($this);
        }
        return true;
    }

    /**
     * Replace the secret: the previous one is refused from now on
     *
     * Accesses members gave are kept, the application needs its new secret to
     * go on using them.
     */
    public function renewSecret(): bool
    {
        if ($this->isNew() || !$this->isConfidential()) {
            return false;
        }
        $this->generateSecret();
        $this->zdb->dbal->update(
            PREFIX_DB . self::TABLE,
            ['secret_hash' => $this->secret_hash],
            [self::PK => $this->id]
        );
        return true;
    }

    /**
     * Generate a secret, and what is stored of it
     */
    private function generateSecret(): void
    {
        $this->secret = self::SECRET_PREFIX
            . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->secret_hash = hash('sha256', $this->secret);
    }

    /**
     * Validate application data
     *
     * @return array<string> Errors
     */
    public function validate(): array
    {
        $errors = [];
        if (trim($this->name) === '') {
            $errors[] = _T('Name is mandatory.');
        } elseif (mb_strlen($this->name) > self::NAME_MAX_LENGTH) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of characters
                _T('Name must not exceed %1$d characters.'),
                self::NAME_MAX_LENGTH
            );
        }

        if (strlen($this->client_id) > self::CLIENT_ID_MAX_LENGTH) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of characters
                _T('Identifier must not exceed %1$d characters.'),
                self::CLIENT_ID_MAX_LENGTH
            );
        }

        $scopes = $this->getScopes();
        if ($scopes === [] || array_diff($scopes, self::SCOPES) !== []) {
            $errors[] = _T('Invalid scopes.');
        }

        $uris = $this->getRedirectUris();
        if ($uris === []) {
            $errors[] = _T('At least one redirect URI is mandatory.');
        } elseif (count($uris) > self::MAX_REDIRECT_URIS) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of redirect URIs
                _T('An application cannot have more than %1$d redirect URIs.'),
                self::MAX_REDIRECT_URIS
            );
        }
        foreach ($uris as $uri) {
            if (self::getRedirectOrigin($uri) === null) {
                $errors[] = sprintf(
                    //TRANS: %1$s is what was entered in place of a redirect URI
                    _T('"%1$s" is not a valid redirect URI: use https, http://127.0.0.1, or a scheme of your own like org.example.app:/callback.'),
                    $uri
                );
            }
        }
        $errors = array_merge($errors, $this->validateLogoutUris());

        if ($this->trusted && !$this->isConfidential()) {
            $errors[] = _T('Members can only be spared from agreeing for an application running on a server: nothing proves who any other one is.');
        }
        if (!in_array($this->access_level, self::ACCESS_LEVELS, strict: true)) {
            $errors[] = _T('Choose who can use the application.');
        }
        return $errors;
    }

    /**
     * Validate where members may be sent back to once logged out
     *
     * @return array<string> Errors
     */
    private function validateLogoutUris(): array
    {
        $errors = [];
        $logout_uris = $this->getLogoutUris();
        if (count($logout_uris) > self::MAX_REDIRECT_URIS) {
            $errors[] = sprintf(
                //TRANS: %1$d is the maximum number of addresses
                _T('An application cannot have more than %1$d addresses after logging out.'),
                self::MAX_REDIRECT_URIS
            );
        }
        foreach ($logout_uris as $uri) {
            if (self::getRedirectOrigin($uri) === null) {
                $errors[] = sprintf(
                    //TRANS: %1$s is what was entered in place of an address
                    _T('"%1$s" is not a valid address after logging out: it must start with https.'),
                    $uri
                );
            }
        }
        return $errors;
    }

    /**
     * Where a redirect URI leads, as a Content Security Policy source
     *
     * Codes are sent there: https, the device itself, or the private scheme of
     * a mobile application, a reversed domain name (RFC 8252). Schemes without a
     * dot, such as javascript or data, are refused.
     *
     * @param string $uri Redirect URI
     *
     * @return ?string null when the URI is not a valid one
     */
    public static function getRedirectOrigin(string $uri): ?string
    {
        if (
            strlen($uri) > self::REDIRECT_URI_MAX_LENGTH
            || preg_match('/^[\x21-\x7e]+$/D', $uri) !== 1
            || str_contains($uri, '#')
        ) {
            return null;
        }

        if (preg_match('~^([a-z][a-z0-9+-]*(?:\.[a-z0-9+-]+)+):/~D', $uri, $matches) === 1 && isset($matches[1])) {
            return $matches[1] . ':';
        }

        try {
            /** @var array{scheme?: string, host?: string, port?: int, user?: string, pass?: string} $parts */
            $parts = parse_url($uri);
        } catch (UrlException) {
            // no log: a value typed by an administrator, reported to them as invalid
            return null;
        }
        $scheme = $parts['scheme'] ?? '';
        $host = $parts['host'] ?? '';
        if (isset($parts['user']) || isset($parts['pass']) || preg_match('/^[a-z0-9.-]+$/iD', $host) !== 1) {
            return null;
        }
        if ($scheme === 'http' && in_array($host, self::LOOPBACK_HOSTS, strict: true)) {
            //the application listens on any port it finds free
            return 'http://' . $host . ':*';
        }
        if ($scheme !== 'https') {
            return null;
        }
        return 'https://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Is a secret the one of the application?
     *
     * @param string $secret Secret
     */
    public function isSecretValid(string $secret): bool
    {
        return $this->secret_hash !== null && hash_equals($this->secret_hash, hash('sha256', $secret));
    }

    /**
     * Is it an application not stored yet?
     */
    public function isNew(): bool
    {
        return !isset($this->id);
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
     * @param string $name Name, shown to members
     */
    public function setName(string $name): self
    {
        $this->name = trim(Html::strip($name));
        return $this;
    }

    /**
     * Get public identifier
     */
    public function getClientId(): string
    {
        return $this->client_id;
    }

    /**
     * Keep the identifier and the secret an application already uses, rather
     * than generating them, before it is created
     *
     * @param string $client_id Public identifier
     * @param string $secret    Secret
     */
    public function setCredentials(string $client_id, #[SensitiveParameter] string $secret): self
    {
        if ($this->isNew()) {
            $this->client_id = $client_id;
            $this->secret_hash = hash('sha256', $secret);
        }
        return $this;
    }

    /**
     * Can the application keep a secret?
     */
    public function isConfidential(): bool
    {
        return $this->confidential || $this->secret_hash !== null;
    }

    /**
     * Set whether the application can keep a secret, before it is created
     *
     * @param bool $confidential Whether a secret must be generated
     */
    public function setConfidential(bool $confidential): self
    {
        if ($this->isNew()) {
            $this->confidential = $confidential;
        }
        return $this;
    }

    /**
     * Can it be used without asking members whether they agree?
     *
     * Never for a public application: nothing proves who it is.
     */
    public function isTrusted(): bool
    {
        return $this->trusted && $this->isConfidential();
    }

    /**
     * Set whether members are spared from agreeing
     *
     * @param bool $trusted Whether the application belongs to the association
     */
    public function setTrusted(bool $trusted): self
    {
        $this->trusted = $trusted;
        return $this;
    }

    /**
     * Get who can use the application
     */
    public function getAccessLevel(): string
    {
        return $this->access_level;
    }

    /**
     * Set who can use the application
     *
     * @param string $level One of self::ACCESS_LEVELS
     */
    public function setAccessLevel(string $level): self
    {
        $this->access_level = $level;
        return $this;
    }

    /**
     * Get where members may be sent back to once logged out
     *
     * @return list<string>
     */
    public function getLogoutUris(): array
    {
        return $this->logout_uris === null ? [] : explode("\n", $this->logout_uris);
    }

    /**
     * Set where members may be sent back to once logged out
     *
     * @param string $uris URIs, separated with spaces or line breaks
     */
    public function setLogoutUris(string $uris): self
    {
        $list = self::splitUris($uris);
        $this->logout_uris = $list === '' ? null : $list;
        return $this;
    }

    /**
     * Get the secret, right after its creation only
     */
    public function getSecret(): ?string
    {
        return $this->secret;
    }

    /**
     * Get redirect URIs
     *
     * @return list<string>
     */
    public function getRedirectUris(): array
    {
        return $this->redirect_uris === '' ? [] : explode("\n", $this->redirect_uris);
    }

    /**
     * Set redirect URIs
     *
     * @param string $uris URIs, separated with spaces or line breaks
     */
    public function setRedirectUris(string $uris): self
    {
        $this->redirect_uris = self::splitUris($uris);
        return $this;
    }

    /**
     * Put each URI on its own line, once
     *
     * @param string $uris URIs, separated with spaces or line breaks
     */
    private static function splitUris(string $uris): string
    {
        return implode("\n", array_unique(
            preg_split(pattern: '/\s+/', subject: trim($uris), limit: -1, flags: PREG_SPLIT_NO_EMPTY)
        ));
    }

    /**
     * Get the scopes the application can ask for, also the ones it gets when
     * it does not ask for any
     *
     * @return list<string>
     */
    public function getScopes(): array
    {
        return array_values(array_filter(explode(' ', $this->scopes)));
    }

    /**
     * Set the scopes the application can ask for
     *
     * @param array<string> $scopes Scopes
     */
    public function setScopes(array $scopes): self
    {
        $this->scopes = implode(' ', array_unique($scopes));
        return $this;
    }

    /**
     * Can the application be used?
     */
    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Turn the application on or off
     *
     * @param bool $active Whether it can be used
     */
    public function setActive(bool $active): self
    {
        $this->active = $active;
        return $this;
    }

    /**
     * Get creation date
     */
    public function getCreationDate(): string
    {
        return $this->creation_date;
    }
}
