<?php

/**
 * This file is part of Galette (https://galette.eu).
 * SPDX-FileCopyrightText: Copyright © 2003-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Galette\Util;

use function Safe\inet_ntop;
use function Safe\inet_pton;
use function Safe\preg_match;

/**
 * IP addresses and ranges utilities, for IPv4 and IPv6
 *
 * A range is an address alone, or a network in CIDR notation: 192.0.2.10,
 * 192.0.2.0/24, 2001:db8::/32.
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class IpRange
{
    /** Leading bytes of IPv4 addresses mapped in IPv6 ones (::ffff:192.0.2.10) */
    private const string MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    /**
     * Get the canonical form of a range: addresses are shortened, and the host
     * part of a network is cleared
     *
     * @param string $range Address or network
     *
     * @return ?string null if range is not valid
     */
    public static function normalize(string $range): ?string
    {
        $parsed = self::parse($range);
        if ($parsed === null) {
            return null;
        }

        [$network, $length] = $parsed;
        $address = inet_ntop($network);
        return $length === strlen($network) * 8 ? $address : $address . '/' . $length;
    }

    /**
     * Is an address in a range?
     *
     * @param string $range   Address or network
     * @param string $address Address to look for
     *
     * @return bool false as well when either one is not valid
     */
    public static function contains(string $range, string $address): bool
    {
        $parsed = self::parse($range);
        $packed = self::pack($address);
        if ($parsed === null || $packed === null) {
            return false;
        }

        [$network, $length] = $parsed;
        return strlen($packed) === strlen($network) && self::mask($packed, $length) === $network;
    }

    /**
     * Split a range
     *
     * @param string $range Address or network
     *
     * @return ?array{string, int} Packed network address and prefix length, null if range is not valid
     */
    private static function parse(string $range): ?array
    {
        $parts = explode('/', $range, 2);
        $packed = self::pack($parts[0]);
        if ($packed === null) {
            return null;
        }

        $bits = strlen($packed) * 8;
        if (!isset($parts[1])) {
            return [$packed, $bits];
        }
        //a network of mapped addresses would count its prefix on 128 bits
        $mapped = $bits === 32 && str_contains($parts[0], ':');
        if ($mapped || !preg_match('/^\d{1,3}\z/', $parts[1]) || (int)$parts[1] > $bits) {
            return null;
        }
        $length = (int)$parts[1];
        return [self::mask($packed, $length), $length];
    }

    /**
     * Get the packed form of an address, an IPv4 one mapped in IPv6 being
     * handled as IPv4
     *
     * @param string $address Address
     *
     * @return ?string null if address is not valid
     */
    private static function pack(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($address);
        return str_starts_with($packed, self::MAPPED_PREFIX) && strlen($packed) === 16
            ? substr($packed, 12)
            : $packed;
    }

    /**
     * Keep the first bits of a packed address, clear others
     *
     * @param string $packed Packed address
     * @param int    $length Number of bits to keep
     */
    private static function mask(string $packed, int $length): string
    {
        $bytes = intdiv($length, 8);
        $masked = substr($packed, 0, $bytes);
        if ($length % 8 !== 0) {
            $masked .= chr(ord($packed[$bytes]) & (0xff << (8 - $length % 8)) & 0xff);
        }
        return str_pad($masked, strlen($packed), "\0");
    }
}
