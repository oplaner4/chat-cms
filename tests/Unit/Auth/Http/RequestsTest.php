<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Http;

use ChatCms\Auth\Http\Requests;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class RequestsTest extends TestCase
{
    private static function request(string $remote, ?string $xff = null): ServerRequest
    {
        $r = new ServerRequest('GET', '/', [], null, '1.1', ['REMOTE_ADDR' => $remote]);
        return $xff === null ? $r : $r->withHeader('X-Forwarded-For', $xff);
    }

    public function test_ip_with_trusted_proxies(): void
    {
        // No trust: REMOTE_ADDR, even with a forwarded header.
        self::assertSame('10.1.1.1', Requests::ip(self::request('10.1.1.1', '1.2.3.4')));
        self::assertSame('10.1.1.1', Requests::ip(self::request('10.1.1.1', '1.2.3.4'), []));

        // A trusted proxy: the right-most address that is not itself trusted.
        $trusted = ['10.0.0.0/8'];
        self::assertSame('1.2.3.4', Requests::ip(self::request('10.1.1.1', '1.2.3.4, 10.2.2.2'), $trusted));
        // Whatever the client prepended to the header stays to the left of the real address.
        self::assertSame('1.2.3.4', Requests::ip(self::request('10.1.1.1', '9.9.9.9, 1.2.3.4, 10.2.2.2'), $trusted));
        // Single addresses and IPv6 entries work as well.
        self::assertSame('1.2.3.4', Requests::ip(self::request('192.0.2.9', '1.2.3.4'), ['192.0.2.9']));
        self::assertSame('1.2.3.4', Requests::ip(self::request('2001:db8::1', '1.2.3.4'), ['2001:db8::/32']));

        // An untrusted REMOTE_ADDR is never replaced by the header.
        self::assertSame('203.0.113.7', Requests::ip(self::request('203.0.113.7', '1.2.3.4'), $trusted));

        // Trusted proxy without a usable header: its own address; garbage entries are skipped.
        self::assertSame('10.1.1.1', Requests::ip(self::request('10.1.1.1'), $trusted));
        self::assertSame('10.1.1.1', Requests::ip(self::request('10.1.1.1', 'not-an-ip, 10.3.3.3'), $trusted));
        self::assertSame('unknown', Requests::ip(new ServerRequest('GET', '/'), $trusted));
    }
}
