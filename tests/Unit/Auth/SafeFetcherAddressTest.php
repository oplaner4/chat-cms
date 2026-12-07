<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth;

use ChatCms\Auth\SafeFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SafeFetcherAddressTest extends TestCase
{
    #[DataProvider('addresses')]
    public function test_public_address(string $ip, bool $public): void
    {
        self::assertSame($public, SafeFetcher::isPublicAddress($ip));
    }

    public static function addresses(): array
    {
        return [
            ['93.184.216.34', true], ['2606:4700::1111', true], ['127.0.0.1', false], ['10.0.0.5', false],
            ['172.16.3.4', false], ['192.168.1.1', false], ['169.254.169.254', false], ['100.64.0.1', false],
            ['0.0.0.0', false], ['::1', false], ['fd00::1', false], ['fe80::1', false],
            ['::ffff:127.0.0.1', false], ['64:ff9b::7f00:1', false],
            // Further non-public IPv4 ranges.
            ['172.31.255.255', false], ['192.0.0.8', false], ['192.0.2.1', false], ['198.18.0.1', false],
            ['198.19.255.255', false], ['198.51.100.7', false], ['203.0.113.9', false], ['224.0.0.1', false],
            ['239.255.255.250', false], ['240.0.0.1', false], ['255.255.255.255', false], ['100.127.255.255', false],
            // Neighbours of refused ranges stay public.
            ['172.32.0.1', true], ['100.128.0.1', true], ['198.20.0.1', true], ['8.8.8.8', true], ['1.1.1.1', true],
            // Further non-public IPv6 ranges.
            ['::', false], ['ff02::1', false], ['2001:db8::1', false], ['fc00::1', false], ['febf::1', false],
            ['::ffff:10.0.0.1', false], ['::ffff:169.254.169.254', false], ['::127.0.0.1', false],
            ['64:ff9b::a9fe:a9fe', false], ['64:ff9b:1::1', false], ['100::1', false], ['2001::1', false],
            // Embedded public IPv4 is judged by the embedded address.
            ['::ffff:93.184.216.34', true], ['64:ff9b::5db8:d822', true],
            ['2a00:1450:4001:80b::200e', true],
            // Not an address at all.
            ['', false], ['example.com', false], ['127.1', false], ['0x7f000001', false], ['[::1]', false],
            ['fe80::1%eth0', false], ['127.000.000.001', false],
        ];
    }

    /** Hardened hosts may disable dns_get_record: gethostbynamel (IPv4, reads /etc/hosts) takes over. */
    public function test_resolves_without_dns_get_record(): void
    {
        $onlyHostByName = static fn (string $f): bool => $f === 'gethostbynamel';
        self::assertContains('127.0.0.1', SafeFetcher::dnsResolve('localhost', $onlyHostByName));
        self::assertSame([], SafeFetcher::dnsResolve('localhost', static fn (string $f): bool => false));
    }
}
