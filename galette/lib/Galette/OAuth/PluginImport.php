<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\OAuth;

use Galette\Core\Db;
use Galette\Core\History;
use Galette\Entity\OAuthClient;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

use function Safe\glob;
use function Safe\preg_split;

/**
 * Takes over the applications of the OAuth2 plugin, with their identifier and
 * secret: nothing has to be changed in what they already know
 *
 * An application never gets more than it did.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class PluginImport
{
    /** Entry of the file that is not an application */
    private const string GLOBAL_ENTRY = 'global';
    /** Secret of the documentation, the plugin refuses it as well */
    private const string EXAMPLE_SECRET = 'abc123';
    /** Shorter ones may be guessed, should their hash leak */
    private const int SECRET_MIN_LENGTH = 20;

    /** What scopes of the plugin have become */
    private const array SCOPES = [
        'member' => [OpenIdProvider::SCOPE_PROFILE, OpenIdProvider::SCOPE_EMAIL],
        'member:personal' => [OpenIdProvider::SCOPE_PERSONAL],
        'member:localization:precise' => [OpenIdProvider::SCOPE_ADDRESS],
        'member:phones' => [OpenIdProvider::SCOPE_PHONE],
        'member:socials' => [OpenIdProvider::SCOPE_SOCIALS],
        //roles were mixed with groups
        'member:groups' => [OpenIdProvider::SCOPE_GROUPS, OpenIdProvider::SCOPE_ROLES],
        'member:due_date' => [OpenIdProvider::SCOPE_MEMBERSHIP]
    ];

    private const array ACCESS_LEVELS = [
        'active' => OAuthClient::ACCESS_ACTIVE,
        'uptodate' => OAuthClient::ACCESS_UP_TO_DATE,
        'teamonly' => OAuthClient::ACCESS_MANAGERS
    ];

    /**
     * Constructor
     *
     * @param Db      $zdb     Database instance
     * @param History $history History
     */
    public function __construct(private Db $zdb, private History $history)
    {
    }

    /**
     * Find the configuration file of the plugin, even if it is turned off
     */
    public function findFile(): ?string
    {
        $directories = array_map(
            static fn(string $path): string => dirname($path, 2) . '/config',
            glob(GALETTE_PLUGINS_PATH . '*/lib/GaletteOAuth2')
        );
        if (defined('OAUTH2_CONFIGPATH')) {
            //the plugin lets administrators move it
            array_unshift($directories, (string)constant('OAUTH2_CONFIGPATH'));
        }
        foreach ($directories as $directory) {
            $file = rtrim($directory, '/') . '/config.yml';
            if (is_file($file) && is_readable($file)) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Read applications, without storing anything
     *
     * @param string $file Configuration file
     *
     * @return list<ImportedApplication>
     *
     * @throws ParseException When the file is not a valid one
     */
    public function read(string $file): array
    {
        $data = Yaml::parseFile($file);
        $applications = [];
        foreach (is_array($data) ? $data : [] as $identifier => $entry) {
            if ($identifier !== self::GLOBAL_ENTRY && is_array($entry)) {
                $applications[] = $this->readEntry((string)$identifier, $entry);
            }
        }
        return $applications;
    }

    /**
     * Store the applications that can be
     *
     * @param list<ImportedApplication> $applications Applications
     *
     * @return int Number of applications stored
     */
    public function import(array $applications): int
    {
        $count = 0;
        foreach ($applications as $application) {
            if ($application->client?->save() === true) {
                $this->history->add(_T('Application imported from the OAuth2 plugin'), $application->client->getName());
                ++$count;
            }
        }
        return $count;
    }

    /**
     * Read an application
     *
     * @param string       $identifier Identifier
     * @param array<mixed> $entry      Its entry in the file
     */
    private function readEntry(string $identifier, array $entry): ImportedApplication
    {
        if (OAuthClient::findByClientId($this->zdb, $identifier) !== null) {
            return new ImportedApplication($identifier, known: true);
        }

        $secret = is_scalar($entry['password'] ?? null) ? (string)$entry['password'] : '';
        if ($secret === '' || $secret === self::EXAMPLE_SECRET) {
            return new ImportedApplication(
                $identifier,
                errors: [_T('It has no secret of its own: the plugin already refuses it.')]
            );
        }

        $warnings = [];
        if (strlen($secret) < self::SECRET_MIN_LENGTH) {
            $warnings[] = _T('Its secret is short. Replace it from the page of the application.');
        }
        if (($entry['legacy_data'] ?? false) === true) {
            $warnings[] = _T('Its data were sent in an older format ("legacy_data"), that OpenID Connect does not have.');
        }

        $title = $entry['title'] ?? '';
        $client = (new OAuthClient($this->zdb))
            ->setName(mb_substr(is_string($title) && trim($title) !== '' ? $title : $identifier, 0, OAuthClient::NAME_MAX_LENGTH))
            ->setCredentials($identifier, $secret)
            ->setAccessLevel($this->readAccessLevel($entry, $warnings))
            ->setScopes($this->readScopes($entry, $warnings))
            ->setRedirectUris($this->readUris($entry['redirect_uri'] ?? [], $warnings))
            ->setLogoutUris($this->readUris($entry['redirect_logout'] ?? [], $warnings));

        $errors = array_values($client->validate());
        return new ImportedApplication(
            identifier: $identifier,
            client: $errors === [] ? $client : null,
            errors: $errors,
            warnings: $warnings
        );
    }

    /**
     * Read who can use an application
     *
     * @param array<mixed> $entry    Entry in the file
     * @param list<string> $warnings What has not been kept as it was
     */
    private function readAccessLevel(array $entry, array &$warnings): string
    {
        $level = $entry['authorize'] ?? $entry['options'] ?? null;
        if ($level !== null && (!is_string($level) || !isset(self::ACCESS_LEVELS[$level]))) {
            $warnings[] = _T('Who can use it is not valid: the most restricted access has been kept, as the plugin does.');
        }
        return is_string($level) && isset(self::ACCESS_LEVELS[$level])
            ? self::ACCESS_LEVELS[$level]
            : OAuthClient::ACCESS_MANAGERS;
    }

    /**
     * Read what an application gets
     *
     * @param array<mixed> $entry    Entry in the file
     * @param list<string> $warnings What has not been kept as it was
     *
     * @return list<string>
     */
    private function readScopes(array $entry, array &$warnings): array
    {
        $names = $entry['scopes'] ?? [];
        if (is_string($names)) {
            $names = preg_split(pattern: '/[\s,;]+/', subject: $names, limit: -1, flags: PREG_SPLIT_NO_EMPTY);
        }

        //the plugin gives that to all of them
        $scopes = [OpenIdProvider::SCOPE_OPENID, ...self::SCOPES['member']];
        foreach (is_array($names) ? array_filter($names, is_string(...)) : [] as $name) {
            $name = strtolower($name);
            if (isset(self::SCOPES[$name])) {
                $scopes = [...$scopes, ...self::SCOPES[$name]];
            } elseif (in_array($name, OpenIdProvider::SCOPES, strict: true)) {
                $scopes[] = $name;
            } elseif ($name === 'member:localization') {
                if (!in_array('member:localization:precise', $names, strict: true)) {
                    $warnings[] = _T('It only got the town of members. It no longer does, unless you give it their whole postal address.');
                }
            } else {
                $warnings[] = sprintf(
                    //TRANS: %1$s is a technical name
                    _T('"%1$s" is not known and has been ignored.'),
                    $name
                );
            }
        }
        return array_values(array_unique($scopes));
    }

    /**
     * Read addresses, leaving out those that are not allowed
     *
     * @param mixed        $uris     Address, or list of them
     * @param list<string> $warnings What has not been kept as it was
     *
     * @return string One per line
     */
    private function readUris(mixed $uris, array &$warnings): string
    {
        $kept = [];
        foreach (array_filter((array)$uris, static fn(mixed $uri): bool => is_string($uri) && $uri !== '') as $uri) {
            if (OAuthClient::getRedirectOrigin($uri) !== null) {
                $kept[] = $uri;
            } else {
                $warnings[] = sprintf(
                    //TRANS: %1$s is an address
                    _T('Address %1$s has been left out: it must start with https.'),
                    $uri
                );
            }
        }
        return implode("\n", $kept);
    }
}
