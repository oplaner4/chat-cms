<?php

declare(strict_types=1);

namespace ChatCms\Auth;

/** Whether an IP address is public: the address rule of the SSRF guard (SafeFetcher). */
final class PublicAddress
{
    /** IPv4 blocks that are never public. */
    private const array V4_BLOCKED = [
        ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
        ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
        ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ['255.255.255.255', 32],
    ];

    /** IPv6 blocks that are never public (on top of requiring global unicast 2000::/3). */
    private const array V6_BLOCKED = [
        ['::', 128], ['::1', 128], ['100::', 64], ['64:ff9b:1::', 48], ['2001::', 23], ['2001:db8::', 32],
        ['3fff::', 20], ['5f00::', 16], ['fc00::', 7], ['fe80::', 10], ['fec0::', 10], ['ff00::', 8],
    ];

    public static function isPublic(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $bin = inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        if (strlen($bin) === 4) {
            return self::isPublicV4($bin);
        }
        // IPv6 that carries an IPv4 address: judge by the embedded address.
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")    // ::ffff:0:0/96 mapped
            || str_starts_with($bin, str_repeat("\0", 12))              // ::/96 compat (incl. :: and ::1)
            || self::inCidr($bin, '64:ff9b::', 96)) {                    // NAT64 well-known prefix
            return self::isPublicV4(substr($bin, 12, 4));
        }
        if (self::inCidr($bin, '2002::', 16) && !self::isPublicV4(substr($bin, 2, 4))) { // 6to4
            return false;
        }
        if (!self::inCidr($bin, '2000::', 3)) {
            return false;
        }
        foreach (self::V6_BLOCKED as [$net, $bits]) {
            if (self::inCidr($bin, $net, $bits)) {
                return false;
            }
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function isPublicV4(string $bin): bool
    {
        foreach (self::V4_BLOCKED as [$net, $bits]) {
            if (self::inCidr($bin, $net, $bits)) {
                return false;
            }
        }
        $ip = (string) inet_ntop($bin);
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function inCidr(string $bin, string $net, int $bits): bool
    {
        $netBin = (string) inet_pton($net);
        if (strlen($bin) !== strlen($netBin)) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rest)) & 0xff;
        return (ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }
}
