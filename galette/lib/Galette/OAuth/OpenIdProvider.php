<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\Galette;
use Galette\Core\Plugins;
use Galette\Core\Preferences;
use Galette\Core\SlimApp;
use Galette\Entity\ApiToken;
use Safe\Exceptions\UrlException;

use function Safe\parse_url;

/**
 * Galette as an OpenID Connect provider: members sign in on other sites with their account
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class OpenIdProvider
{
    /** Asks for an identity token; any other one only adds data to it */
    public const string SCOPE_OPENID = 'openid';
    public const string SCOPE_PROFILE = 'profile';
    public const string SCOPE_EMAIL = 'email';
    public const string SCOPE_PHONE = 'phone';
    public const string SCOPE_ADDRESS = 'address';
    public const string SCOPE_GROUPS = 'groups';
    public const string SCOPE_ROLES = 'roles';
    public const string SCOPE_MEMBERSHIP = 'membership';
    public const string SCOPE_PERSONAL = 'personal';
    public const string SCOPE_SOCIALS = 'socials';
    public const array SCOPES = [
        self::SCOPE_OPENID,
        self::SCOPE_PROFILE,
        self::SCOPE_EMAIL,
        self::SCOPE_PHONE,
        self::SCOPE_ADDRESS,
        self::SCOPE_GROUPS,
        self::SCOPE_ROLES,
        self::SCOPE_MEMBERSHIP,
        self::SCOPE_PERSONAL,
        self::SCOPE_SOCIALS
    ];
    /** What most sites need */
    public const array DEFAULT_SCOPES = [self::SCOPE_OPENID, self::SCOPE_PROFILE, self::SCOPE_EMAIL];

    /** Route of the OAuth2 plugin, whose former addresses rely on signing in */
    public const string PLUGIN_ROUTE = 'oauth2';

    /** Hosts that can do without https: nothing leaves the computer */
    private const array LOOPBACK_HOSTS = ['127.0.0.1', 'localhost'];

    /**
     * Constructor
     *
     * @param Preferences $preferences Preferences
     * @param Plugins     $plugins     Plugins
     */
    public function __construct(private Preferences $preferences, private Plugins $plugins)
    {
    }

    /**
     * Can members sign in elsewhere with their account?
     *
     * Always, while the OAuth2 plugin is active: sites still using its former
     * addresses would lose their access. Never without the PHP extension
     * applications need, nor on a demonstration, whose accounts are public.
     */
    public function isEnabled(): bool
    {
        return !Galette::isDemo()
            && ServerFactory::isAvailable()
            && ($this->preferences->pref_openid_enabled || $this->getKeepingPlugin() !== null);
    }

    /**
     * Get the name of the active plugin that keeps signing in enabled
     */
    public function getKeepingPlugin(): ?string
    {
        return self::findKeepingPlugin($this->plugins);
    }

    /**
     * Get the name of the active plugin that keeps signing in enabled
     *
     * @param Plugins $plugins Plugins
     */
    public static function findKeepingPlugin(Plugins $plugins): ?string
    {
        foreach ($plugins->getActiveModules() as $module) {
            if ($module['route'] === self::PLUGIN_ROUTE) {
                return $module['name'];
            }
        }
        return null;
    }

    /**
     * Get the address applications know the instance by
     *
     * Never guessed from the request, its Host header is whatever the client sent.
     * The instance URL has no path: the one Galette is served under is added.
     *
     * @return ?string null when it is not set, or is not an https one
     */
    public function getIssuer(): ?string
    {
        if (!$this->preferences->hasConfiguredURL()) {
            return null;
        }

        $url = rtrim($this->preferences->getURL(), '/');
        try {
            /** @var array{scheme?: string, host?: string, query?: string, fragment?: string} $parts */
            $parts = parse_url($url);
        } catch (UrlException) {
            // no log: the setting is reported as missing where it is needed
            return null;
        }
        $host = $parts['host'] ?? '';
        $secured = match ($parts['scheme'] ?? '') {
            'https' => $host !== '',
            'http' => in_array($host, self::LOOPBACK_HOSTS, strict: true),
            default => false
        };
        if (!$secured || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }
        return $url . rtrim(SlimApp::detectBasePath(), '/');
    }

    /**
     * Get what applications configure themselves from (OpenID Connect Discovery)
     *
     * @param string       $issuer Address of the instance
     * @param list<string> $scopes Scopes applications may be given
     *
     * @return array<string, string|bool|list<string>>
     */
    public static function getConfiguration(string $issuer, array $scopes): array
    {
        return [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth/authorize',
            'token_endpoint' => $issuer . '/oauth/token',
            'userinfo_endpoint' => $issuer . '/oauth/userinfo',
            'jwks_uri' => $issuer . '/oauth/keys',
            'end_session_endpoint' => $issuer . '/oauth/logout',
            'revocation_endpoint' => $issuer . '/oauth/revoke',
            'scopes_supported' => $scopes,
            'claims_supported' => ClaimsBuilder::CLAIMS,
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post', 'none'],
            'revocation_endpoint_auth_methods_supported' => ['client_secret_post', 'none'],
            'code_challenge_methods_supported' => ['S256'],
            'claims_parameter_supported' => false,
            'request_parameter_supported' => false,
            //supported unless told otherwise
            'request_uri_parameter_supported' => false
        ];
    }

    /**
     * Tell members and administrators what each scope gives
     *
     * @return array<string, string>
     */
    public static function describeScopes(): array
    {
        return [
            self::SCOPE_OPENID => _T('Sign in with the Galette account'),
            self::SCOPE_PROFILE => _T('Name, login and language'),
            self::SCOPE_EMAIL => _T('Email address'),
            self::SCOPE_PHONE => _T('Phone number'),
            self::SCOPE_ADDRESS => _T('Postal address'),
            self::SCOPE_GROUPS => _T('Groups'),
            self::SCOPE_ROLES => _T('Role: administrator, staff member, group manager'),
            self::SCOPE_MEMBERSHIP => _T('Membership: status and due date'),
            self::SCOPE_PERSONAL => _T('Birth date and place, gender, job and GPG key'),
            self::SCOPE_SOCIALS => _T('Social networks'),
            ApiToken::SCOPE_READ => _T('Read Galette on behalf of members, with their own rights')
        ];
    }
}
