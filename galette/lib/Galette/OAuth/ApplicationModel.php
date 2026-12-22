<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

/**
 * What is known of common sites, for administrators to only give their address
 *
 * Paths come from the source code of the OpenID Connect extension of each site.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
enum ApplicationModel: string
{
    case Nextcloud = 'nextcloud';
    case WordPress = 'wordpress';
    case DokuWiki = 'dokuwiki';
    case Drupal = 'drupal';
    case Flarum = 'flarum';
    case Other = 'other';

    /**
     * Get the name of the site; names are not translated
     */
    public function getName(): string
    {
        return match ($this) {
            self::Nextcloud => 'Nextcloud',
            self::WordPress => 'WordPress',
            self::DokuWiki => 'DokuWiki',
            self::Drupal => 'Drupal',
            self::Flarum => 'Flarum',
            self::Other => ''
        };
    }

    /**
     * Get the extension to install on the site
     */
    public function getExtension(): string
    {
        return match ($this) {
            self::Nextcloud => 'OpenID Connect user backend (user_oidc)',
            self::WordPress => 'OpenID Connect Generic Client',
            self::DokuWiki => 'oauth + oauthgeneric',
            self::Drupal => 'OpenID Connect (openid_connect)',
            self::Flarum => 'OIDC (floxum/flarum-ext-oidc)',
            self::Other => ''
        };
    }

    /**
     * Get the scopes such a site needs
     *
     * @return list<string>
     */
    public function getScopes(): array
    {
        return match ($this) {
            //they can map groups to their own ones
            self::Nextcloud, self::DokuWiki => [...OpenIdProvider::DEFAULT_SCOPES, OpenIdProvider::SCOPE_GROUPS],
            self::WordPress, self::Drupal, self::Flarum, self::Other => OpenIdProvider::DEFAULT_SCOPES
        };
    }

    /**
     * Get redirect URIs of a site: the ones it may use according to its settings
     *
     * @param string $address Address of the site
     *
     * @return list<string>
     */
    public function getRedirectUris(string $address): array
    {
        return self::append($address, match ($this) {
            self::Nextcloud => ['/apps/user_oidc/code', '/index.php/apps/user_oidc/code'],
            self::WordPress => [
                '/wp-admin/admin-ajax.php?action=openid-connect-authorize',
                '/openid-connect-authorize'
            ],
            self::DokuWiki => ['/doku.php'],
            //its "Generic" client
            self::Drupal => ['/openid-connect/generic'],
            //administrators choose the identifier of the provider: the manual tells which one
            self::Flarum => ['/auth/oidc?provider=galette'],
            self::Other => []
        });
    }

    /**
     * Get where a site wants members back once logged out
     *
     * @param string $address Address of the site
     * @param string $lang    Language the site is likely to use, such as "fr_FR"
     *
     * @return list<string>
     */
    public function getLogoutUris(string $address, string $lang): array
    {
        return self::append($address, match ($this) {
            self::Nextcloud => ['/', ''],
            //its login page, in the language of the member; or its home page when it has no login page
            self::WordPress => [
                ...array_map(
                    static fn(string $locale): string => '/wp-login.php?loggedout=true&wp_lang=' . $locale,
                    array_values(array_unique([$lang, 'en_US']))
                ),
                '/',
                ''
            ],
            self::DokuWiki => ['/doku.php'],
            //they do not log members out from Galette
            self::Drupal, self::Flarum, self::Other => []
        });
    }

    /**
     * Append paths to the address of a site
     *
     * @param string       $address Address of the site
     * @param list<string> $paths   Paths
     *
     * @return list<string>
     */
    private static function append(string $address, array $paths): array
    {
        $address = rtrim(trim($address), '/');
        return array_map(static fn(string $path): string => $address . $path, $paths);
    }
}
