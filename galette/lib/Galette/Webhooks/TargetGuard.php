<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Webhooks;

use Closure;
use Safe\Exceptions\UrlException;
use Throwable;

use function Safe\dns_get_record;
use function Safe\inet_pton;
use function Safe\parse_url;

/**
 * Keeps webhooks away from the server own networks
 *
 * A webhook is sent from the server, and the start of a failed answer is shown
 * back: pointing one at a loopback, private, link-local or reserved address
 * would allow to probe what only the server can reach. Only public addresses
 * are allowed, unless the instance explicitly allows local receivers.
 *
 * Host names are resolved and every address they resolve to is checked; a
 * delivery then connects to the checked addresses only, so that the name
 * cannot resolve elsewhere between the check and the request.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
final readonly class TargetGuard
{
    /** @var Closure(string):array<string> */
    private Closure $resolver;

    /**
     * Constructor
     *
     * @param bool                           $allow_local Allow local and private addresses
     * @param ?Closure(string):array<string> $resolver    Host name resolver, mainly for tests
     */
    public function __construct(
        private bool $allow_local,
        ?Closure $resolver = null
    ) {
        $this->resolver = $resolver ?? self::resolve(...);
    }

    /**
     * Are local and private addresses allowed?
     */
    public function allowsLocal(): bool
    {
        return $this->allow_local;
    }

    /**
     * Check URL targets public addresses only
     *
     * @param string $url URL
     *
     * @return array<string> CURLOPT_RESOLVE entries pinning URL host to its checked addresses
     *
     * @throws UnsafeTargetException
     */
    public function check(string $url): array
    {
        if ($this->allow_local) {
            return [];
        }

        try {
            $parts = parse_url($url);
        } catch (UrlException) {
            // no log: reported to the caller
            $parts = [];
        }
        $host = is_array($parts) ? trim((string)($parts['host'] ?? ''), '[]') : '';
        if ($host === '') {
            throw new UnsafeTargetException('URL has no host.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublic($host)) {
                throw new UnsafeTargetException(sprintf('%1$s is a local or private address.', $host));
            }
            return [];
        }

        $addresses = ($this->resolver)($host);
        if ($addresses === []) {
            throw new UnsafeTargetException(sprintf('%1$s cannot be resolved.', $host));
        }
        foreach ($addresses as $address) {
            if (!self::isPublic($address)) {
                throw new UnsafeTargetException(sprintf('%1$s resolves to a local or private address.', $host));
            }
        }

        /** @var array{scheme?: string, port?: int} $parts */
        $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);
        return [
            sprintf(
                '%1$s:%2$d:%3$s',
                $host,
                $port,
                implode(',', array_map(
                    fn(string $address): string => str_contains($address, ':') ? '[' . $address . ']' : $address,
                    $addresses
                ))
            )
        ];
    }

    /**
     * Is address a public one?
     *
     * @param string $address IP address
     */
    public static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        //deprecated IPv6 site-local fec0::/10 is still routed on some networks, PHP accepts it
        $packed = inet_pton($address);
        return !(strlen($packed) === 16 && ord($packed[0]) === 0xfe && (ord($packed[1]) & 0xc0) === 0xc0);
    }

    /**
     * Resolve a host name
     *
     * @param string $host Host name
     *
     * @return array<string> IPv4 and IPv6 addresses
     */
    private static function resolve(string $host): array
    {
        //system resolver, as the HTTP client uses it: hosts file entries are seen
        $addresses = gethostbynamel($host);
        $addresses = $addresses === false ? [] : $addresses;
        try {
            //a failed lookup raises a warning on top of failing
            foreach (@dns_get_record($host, DNS_AAAA) as $record) {
                if (isset($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        } catch (Throwable) {
            // no log: a host without IPv6 address is common
        }
        return array_values(array_unique($addresses));
    }
}
