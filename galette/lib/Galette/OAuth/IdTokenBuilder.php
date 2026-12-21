<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use Safe\DateTimeImmutable;

/**
 * Identity tokens: who signed in, when, for which application
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class IdTokenBuilder
{
    private const string TTL = '+5 minutes';

    /**
     * Constructor
     *
     * @param OpenIdProvider $provider OpenID Connect provider
     * @param SigningKeys    $keys     Signing keys
     * @param ClaimsBuilder  $claims   Members data
     */
    public function __construct(
        private OpenIdProvider $provider,
        private SigningKeys $keys,
        private ClaimsBuilder $claims
    ) {
    }

    /**
     * Build the identity token going with an access token
     *
     * @param AccessTokenEntityInterface $access_token Access token
     * @param GrantContext               $context      Context of the token request
     *
     * @throws OAuthServerException
     */
    public function build(AccessTokenEntityInterface $access_token, GrantContext $context): string
    {
        $issuer = $this->provider->getIssuer();
        if ($issuer === null || $issuer === '') {
            throw OAuthServerException::serverError('The address of the Galette instance is not set.');
        }
        $subject = (string)$access_token->getUserIdentifier();
        $claims = $this->claims->getClaims(
            (int)$subject,
            array_values(array_map(
                static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(),
                $access_token->getScopes()
            ))
        );
        if ($claims === null || $subject === '') {
            throw OAuthServerException::invalidGrant('The member can no longer sign in.');
        }
        unset($claims['sub']);

        $now = new DateTimeImmutable();
        $builder = Builder::new(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates())
            ->issuedBy($issuer)
            ->relatedTo($subject)
            ->permittedFor($access_token->getClient()->getIdentifier())
            ->issuedAt($now)
            ->expiresAt($now->modify(self::TTL))
            ->withClaim('at_hash', $this->hash($access_token->toString()));
        if ($context->auth_time !== null) {
            $builder = $builder->withClaim('auth_time', $context->auth_time);
        }
        if ($context->nonce !== null) {
            $builder = $builder->withClaim('nonce', $context->nonce);
        }
        foreach ($claims as $name => $value) {
            if ($name !== '') {
                $builder = $builder->withClaim($name, $value);
            }
        }

        $key = $this->keys->getCurrent();
        return $builder
            ->withHeader('kid', $key['kid'])
            ->getToken(new Sha256(), InMemory::plainText($key['private_key']))
            ->toString();
    }

    /**
     * Bind the access token: left half of its hash
     *
     * @param string $access_token Access token
     */
    private function hash(string $access_token): string
    {
        $half = substr(hash('sha256', $access_token, binary: true), 0, 16);
        return rtrim(strtr(base64_encode($half), '+/', '-_'), '=');
    }
}
