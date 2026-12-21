<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Exception as JwtException;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;

/**
 * Reads identity tokens applications send back, to tell who is logging out
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class IdTokenReader
{
    /**
     * Constructor
     *
     * @param OpenIdProvider $provider OpenID Connect provider
     * @param SigningKeys    $keys     Signing keys
     */
    public function __construct(private OpenIdProvider $provider, private SigningKeys $keys)
    {
    }

    /**
     * Get whom a token has been made for, and for which application
     *
     * Expired ones are accepted, as they always are by then: they tell who the
     * member was, and do not give any access. They are not read while signing in
     * on other sites is disabled.
     *
     * @param string $token Identity token
     *
     * @return ?array{member: int, client_id: string, auth_time: ?int} null when it has not been signed here;
     *                                                                  auth_time tells which sign-in it was given after
     */
    public function read(string $token): ?array
    {
        $issuer = $this->provider->getIssuer();
        if ($token === '' || $issuer === null || $issuer === '' || !$this->provider->isEnabled()) {
            return null;
        }
        try {
            $parsed = (new Parser(new JoseEncoder()))->parse($token);
        } catch (JwtException) {
            // no log: anybody can send anything
            return null;
        }

        $kid = $parsed->headers()->get('kid');
        $key = is_string($kid) ? $this->keys->getPublicKey($kid) : null;
        if (
            $key === null
            || !$parsed instanceof UnencryptedToken
            || !(new Validator())->validate(
                $parsed,
                new SignedWith(new Sha256(), InMemory::plainText($key)),
                new IssuedBy($issuer)
            )
        ) {
            return null;
        }

        $auth_time = $parsed->claims()->get('auth_time');
        return [
            'member' => (int)$parsed->claims()->get('sub'),
            'client_id' => (string)($parsed->claims()->get('aud')[0] ?? ''),
            'auth_time' => is_int($auth_time) ? $auth_time : null
        ];
    }
}
