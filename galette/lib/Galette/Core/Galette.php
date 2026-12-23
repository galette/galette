<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Core;

use Analog\Analog;
use Safe\DateTime;
use Galette\Util\Release;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Galette\Core\Routing\RouteLoader;
use Slim\App;
use Throwable;

use function Safe\exec;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\filemtime;
use function Safe\filesize;
use function Safe\json_decode;
use function Safe\json_encode;
use function Safe\preg_match;
use function Safe\rename;

/**
 * Galette application instance
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class Galette
{
    public const string MODE_PROD = 'PROD';
    public const string MODE_DEV = 'DEV';
    public const string MODE_MAINT = 'MAINT';
    public const string MODE_DEMO = 'DEMO';

    /** File the commit of a git checkout is kept in, in cache directory */
    public const string GIT_CACHE_FILE = 'gitversion.cache';

    public const string RSS_URL = 'https://galette.eu/dc/index.php/feed/atom';

    /**
     * Retrieve Galette version from git, if present.
     *
     * @param bool $time Include time and timezone. Defaults to false.
     */
    public static function gitVersion(bool $time = false): string
    {
        $galette_version = GALETTE_VERSION;

        //used for both git and nightly installs
        $version = str_replace('-dev', '-git', GALETTE_VERSION);
        if (!str_contains($version, '-git')) {
            $version .= '-git';
        }

        if (file_exists(GALETTE_ROOT . '../.git')) {
            $head = self::getGitHead();
            if ($head === null) {
                return $version;
            }
            if ($head['release']) {
                //a release tag checkout is the release itself
                return GALETTE_VERSION;
            }

            $galette_version = sprintf(
                '%s-%s (%s)',
                $version,
                $head['hash'],
                (new DateTime($head['date']))->format(($time ? 'Y-m-d H:i:s T' : 'Y-m-d'))
            );
        } elseif (static::isNightly()) {
            $galette_version = $version . '-' . GALETTE_NIGHTLY;
        }
        return $galette_version;
    }

    /**
     * Get the commit a git checkout is at
     *
     * Asking git takes two processes, a few milliseconds every page would
     * pay: the answer is kept in cache directory until the checkout moves.
     *
     * @return ?array{release: bool, hash: string, date: string} null when git cannot be run
     */
    private static function getGitHead(): ?array
    {
        $cache = rtrim(GALETTE_CACHE_DIR, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::GIT_CACHE_FILE;
        $key = self::getGitStateKey();

        if ($key !== null && is_file($cache)) {
            try {
                $cached = json_decode(file_get_contents($cache), associative: true);
                if (
                    is_array($cached)
                    && ($cached['key'] ?? null) === $key
                    && is_bool($cached['release'] ?? null)
                    && is_string($cached['hash'] ?? null)
                    && is_string($cached['date'] ?? null)
                ) {
                    return ['release' => $cached['release'], 'hash' => $cached['hash'], 'date' => $cached['date']];
                }
            } catch (Throwable) {
                // no log: an unreadable cache is written again, once git answered
            }
        }

        $head = self::readGitHead();
        if ($head !== null && $key !== null) {
            try {
                //written aside then renamed: no request ever reads a partial file
                $tmp = $cache . '.' . bin2hex(random_bytes(4)) . '.tmp';
                file_put_contents($tmp, json_encode(['key' => $key] + $head));
                rename($tmp, $cache);
            } catch (Throwable $e) {
                Logs::exception($e, 'Unable to cache git version', Analog::WARNING);
            }
        }
        return $head;
    }

    /**
     * Ask git the commit a checkout is at
     *
     * @return ?array{release: bool, hash: string, date: string} null when git cannot be run
     */
    private static function readGitHead(): ?array
    {
        $git = 'git -C ' . escapeshellarg(GALETTE_ROOT . '..');

        $output = [];
        $result = 1;
        exec($git . ' describe --tags --exact-match HEAD 2>/dev/null', $output, $result);
        $release = $result === 0 && trim($output[0] ?? '') === GALETTE_VERSION;

        $output = [];
        $result = 1;
        exec($git . ' log -n1 --pretty="%h %ci" HEAD 2>/dev/null', $output, $result);
        if ($result !== 0 || !isset($output[0]) || !str_contains($output[0], ' ')) {
            //git cannot be run (missing binary, repository not marked as safe.directory for the web server user, ...)
            Analog::log(
                'Unable to retrieve git version information (exit code ' . $result . ')',
                Analog::WARNING
            );
            return null;
        }

        [$hash, $date] = explode(' ', trim($output[0]), 2);
        return ['release' => $release, 'hash' => $hash, 'date' => $date];
    }

    /**
     * Get a key that changes whenever a git checkout moves, or tags do
     *
     * Built from files git itself updates: HEAD history for commits, checkouts
     * and pulls; tags, since a commit may become a release without moving.
     *
     * @return ?string null when the checkout keeps no HEAD history: git is then asked every time
     */
    private static function getGitStateKey(): ?string
    {
        try {
            $git_dir = GALETTE_ROOT . '../.git';
            if (is_file($git_dir)) {
                //a worktree: its .git is a file naming its git directory
                if (!preg_match('/^gitdir: (.+)$/m', file_get_contents($git_dir), $matches)) {
                    return null;
                }
                $git_dir = trim($matches[1]);
            }
            if (!is_file($git_dir . '/logs/HEAD')) {
                return null;
            }

            //a worktree shares its tags with the repository it comes from
            $common_dir = $git_dir;
            if (is_file($git_dir . '/commondir')) {
                $common_dir = trim(file_get_contents($git_dir . '/commondir'));
                if (!str_starts_with($common_dir, '/')) {
                    $common_dir = $git_dir . '/' . $common_dir;
                }
            }

            $state = GALETTE_VERSION;
            foreach ([$git_dir . '/logs/HEAD', $common_dir . '/refs/tags', $common_dir . '/packed-refs'] as $path) {
                $state .= '|' . $path;
                if (file_exists($path)) {
                    $state .= ':' . filemtime($path) . ':' . filesize($path);
                }
            }
            return hash('xxh128', $state);
        } catch (Throwable) {
            // no log: a checkout that cannot be read is not cached, git is asked every time
            return null;
        }
    }

    /**
     * Is demonstration mode enabled
     */
    public static function isDemo(): bool
    {
        return GALETTE_MODE === static::MODE_DEMO;
    }

    /**
     * Accounts offered on the login page of a demonstration instance
     *
     * Read from GALETTE_DEMO_ACCOUNTS, only in demonstration mode: the
     * super administrator password is only stored hashed, the instance
     * owner is the only one who can give it.
     *
     * @return array<int, array{login: string, password: string, label: string}>
     */
    public static function getDemoAccounts(): array
    {
        if (!static::isDemo() || !defined('GALETTE_DEMO_ACCOUNTS')) {
            return [];
        }

        return static::filterDemoAccounts(constant('GALETTE_DEMO_ACCOUNTS'));
    }

    /**
     * Is this login one of the accounts offered on a demonstration instance?
     *
     * Their credentials are public and shared, they must keep working for the
     * next visitor. Never true out of demonstration mode.
     *
     * @param string $login Login to look for
     */
    public static function isDemoAccount(string $login): bool
    {
        return static::hasAccount($login, static::getDemoAccounts());
    }

    /**
     * Is this login one of the given accounts?
     *
     * @param string                                                            $login    Login to look for
     * @param array<int, array{login: string, password: string, label: string}> $accounts Accounts
     */
    public static function hasAccount(string $login, array $accounts): bool
    {
        return in_array($login, array_column($accounts, 'login'), strict: true);
    }

    /**
     * Keep well-formed demonstration accounts only
     *
     * Each one needs a login and a password; its label falls back to the login.
     *
     * @param mixed $accounts Declared accounts
     *
     * @return array<int, array{login: string, password: string, label: string}>
     */
    public static function filterDemoAccounts(mixed $accounts): array
    {
        if (!is_array($accounts)) {
            return [];
        }

        $filtered = [];
        foreach ($accounts as $account) {
            if (
                !is_array($account)
                || !is_string($account['login'] ?? null)
                || trim($account['login']) === ''
                || !is_string($account['password'] ?? null)
                || $account['password'] === ''
            ) {
                continue;
            }

            $label = $account['label'] ?? null;
            $filtered[] = [
                'login' => $account['login'],
                'password' => $account['password'],
                'label' => is_string($label) && trim($label) !== '' ? $label : $account['login'],
            ];
        }

        return $filtered;
    }

    /**
     * Release this demonstration instance is a preview of
     *
     * @return ?string Release number, null when the demonstrated version is
     *                 published, or out of demonstration mode
     */
    public static function getPreviewedRelease(): ?string
    {
        return static::isDemo() ? static::getUpcomingRelease(GALETTE_VERSION) : null;
    }

    /**
     * Release a version not published yet leads to
     *
     * @param string $version Version, as in GALETTE_VERSION
     *
     * @return ?string Release number, null for a published version
     */
    public static function getUpcomingRelease(string $version): ?string
    {
        preg_match('/^v?(\d+(?:\.\d+)*)[-.]?(?:dev|alpha|beta|rc)/i', $version, $matches);
        return $matches[1] ?? null;
    }

    /**
     * Address of the demonstration of the published version, if there is one
     */
    public static function getStableDemoUrl(): ?string
    {
        return defined('GALETTE_DEMO_STABLE_URL')
            ? static::filterWebUrl(constant('GALETTE_DEMO_STABLE_URL'))
            : null;
    }

    /**
     * Keep a web address only
     *
     * @param mixed $url Declared address
     */
    public static function filterWebUrl(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https?://[^\s/]#i', $url) === 1 ? $url : null;
    }

    /**
     * Is maintenance mode enabled
     */
    public static function isUnderMaintenance(): bool
    {
        return GALETTE_MODE === static::MODE_MAINT;
    }

    /**
     * Is debug mode enabled
     */
    public static function isDebugEnabled(): bool
    {
        if (GALETTE_MODE === static::MODE_DEV) {
            //since 1.1.0, GALETTE_MODE with DEV value is deprecated.
            Analog::log(
                'Using GALETTE_MODE set to DEV is deprecated. Use GALETTE_DEBUG.',
                Analog::WARNING
            );
            return true;
        }
        // @const bool GALETTE_DEBUG
        return GALETTE_DEBUG === true;
    }

    /**
     * Is SQL debug mode enabled
     */
    public static function isSqlDebugEnabled(): bool
    {
        return defined('GALETTE_SQL_DEBUG') && GALETTE_SQL_DEBUG || static::isDebugEnabled();
    }

    /**
     * Is a nightly build
     */
    public static function isNightly(): bool
    {
        return GALETTE_NIGHTLY !== false;
    }

    /**
     * Check if a string is serialized
     *
     * @param string $string String to check
     */
    public static function isSerialized(string $string): bool
    {
        return @unserialize($string) !== false;
    }

    /**
     * JSON decode with exception
     *
     * @param string $string JSON encoded string to decode
     *
     * @return array<string|int, mixed>
     * @throws RuntimeException
     */
    public static function jsonDecode(string $string): array
    {
        $decoded = \json_decode($string, associative: true); // @phpstan-ignore theCodingMachineSafe.function
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('JSON decode error: ' . json_last_error_msg());
        }

        return $decoded;
    }

    /**
     * JSON encode with exception
     *
     * @param array<string|int, mixed>|object $data Data to encode
     *
     * @throws RuntimeException
     */
    public static function jsonEncode(array|object $data): string
    {
        $encoded = \json_encode($data); // @phpstan-ignore theCodingMachineSafe.function
        if ($encoded === false || json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('JSON encode error: ' . json_last_error_msg());
        }

        return $encoded;
    }

    /**
     * Load routes
     *
     * @param App<ContainerInterface> $app  App instance
     * @param bool                    $cron Load only routes cron tasks may need
     */
    public static function loadRoutes(App $app, bool $cron = false): void
    {
        (new RouteLoader())->load($app, $cron);
    }
}
