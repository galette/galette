<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\Db;
use Galette\Core\SecretBox;
use RuntimeException;
use Safe\DateTimeImmutable;

use function Safe\openssl_pkey_export;
use function Safe\openssl_pkey_get_details;
use function Safe\openssl_pkey_get_public;
use function Safe\openssl_pkey_new;
use function Safe\json_encode;

/**
 * Keys identity tokens are signed with
 *
 * Created when first needed: there is nothing to generate nor to configure.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class SigningKeys
{
    public const string TABLE = 'oauth_keys';

    private const int BITS = 2048;
    /** How long a replaced key is still published: tokens it signed, and copies sites keep, are far younger */
    private const string RETENTION = '-1 day';
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * Constructor
     *
     * @param Db $zdb Database instance
     */
    public function __construct(private Db $zdb)
    {
    }

    /**
     * Get the key to sign with, created if there is none
     *
     * @return array{kid: non-empty-string, private_key: non-empty-string}
     */
    public function getCurrent(): array
    {
        $row = $this->zdb->dbal->fetchAssociative(
            'SELECT kid, private_key FROM ' . PREFIX_DB . self::TABLE
            . ' WHERE retired_date IS NULL ORDER BY id_key DESC'
        );
        if ($row !== false) {
            $kid = (string)$row['kid'];
            $private_key = SecretBox::fromConfig()->open((string)$row['private_key'], self::getContext($kid));
            if ($kid !== '' && $private_key !== '') {
                return ['kid' => $kid, 'private_key' => $private_key];
            }
            //encrypted with a key that has been lost: nothing can be signed with it any more
        }
        return $this->rotate();
    }

    /**
     * Replace the key; the previous one is still published for a while
     *
     * @return array{kid: non-empty-string, private_key: non-empty-string} New key
     */
    public function rotate(): array
    {
        $private_key = '';
        $pair = openssl_pkey_new(['private_key_bits' => self::BITS, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($pair, $private_key);
        $public_key = (string)openssl_pkey_get_details($pair)['key'];
        $kid = self::getThumbprint($public_key);
        if (!is_string($private_key) || $private_key === '') {
            throw new RuntimeException('Signing key cannot be created.');
        }

        $now = new DateTimeImmutable();
        $table = PREFIX_DB . self::TABLE;
        //sealed first: without an encryption key, the current one must not be retired
        $sealed = SecretBox::fromConfig()->seal($private_key, self::getContext($kid));
        $this->zdb->dbal->executeStatement(
            'DELETE FROM ' . $table . ' WHERE retired_date < ?',
            [$now->modify(self::RETENTION)->format(self::DATETIME_FORMAT)]
        );
        $this->zdb->dbal->executeStatement(
            'UPDATE ' . $table . ' SET retired_date = ? WHERE retired_date IS NULL',
            [$now->format(self::DATETIME_FORMAT)]
        );
        $this->zdb->dbal->insert($table, [
            'kid' => $kid,
            'public_key' => $public_key,
            'private_key' => $sealed,
            'creation_date' => $now->format(self::DATETIME_FORMAT)
        ]);
        return ['kid' => $kid, 'private_key' => $private_key];
    }

    /**
     * Get public keys, as applications read them (RFC 7517)
     *
     * @return list<array<string, string>>
     */
    public function getPublished(): array
    {
        //so that sites reading keys beforehand already get the one that will be used
        $this->getCurrent();

        $rows = $this->zdb->dbal->fetchAllAssociative(
            'SELECT kid, public_key FROM ' . PREFIX_DB . self::TABLE
            . ' WHERE retired_date IS NULL OR retired_date >= ? ORDER BY id_key DESC',
            [(new DateTimeImmutable())->modify(self::RETENTION)->format(self::DATETIME_FORMAT)]
        );
        return array_map(
            static fn(array $row): array => self::getParameters((string)$row['public_key'])
                + ['kid' => (string)$row['kid'], 'use' => 'sig', 'alg' => 'RS256'],
            $rows
        );
    }

    /**
     * Get a public key, to check what it signed
     *
     * @param string $kid Key identifier
     *
     * @return ?non-empty-string PEM encoded, null when there is no such key any more
     */
    public function getPublicKey(string $kid): ?string
    {
        $key = (string)$this->zdb->dbal->fetchOne(
            'SELECT public_key FROM ' . PREFIX_DB . self::TABLE . ' WHERE kid = ?',
            [$kid]
        );
        return $key !== '' ? $key : null;
    }

    /**
     * Get the parameters of a public key, in the order thumbprints need
     *
     * @param string $public_key Public key, PEM encoded
     *
     * @return array{e: string, kty: string, n: string}
     */
    private static function getParameters(string $public_key): array
    {
        $details = openssl_pkey_get_details(openssl_pkey_get_public($public_key));
        return [
            'e' => self::encode($details['rsa']['e']),
            'kty' => 'RSA',
            'n' => self::encode($details['rsa']['n'])
        ];
    }

    /**
     * Get the identifier of a key (RFC 7638)
     *
     * @param string $public_key Public key, PEM encoded
     *
     * @return non-empty-string
     */
    private static function getThumbprint(string $public_key): string
    {
        return self::encode(hash('sha256', json_encode(self::getParameters($public_key)), binary: true));
    }

    /**
     * Encode as base64url
     *
     * @param string $value Value
     *
     * @return non-empty-string
     */
    private static function encode(string $value): string
    {
        $encoded = rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        return $encoded !== '' ? $encoded : throw new RuntimeException('Signing key is not valid.');
    }

    /**
     * Get what a private key is encrypted for
     *
     * @param string $kid Key identifier
     */
    private static function getContext(string $kid): string
    {
        return self::TABLE . '.private_key.' . $kid;
    }
}
