<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Http;

use ChatCms\Auth\Http\Cookies;
use ChatCms\Config;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class CookiesTest extends TestCase
{
    private function cookies(string $base): Cookies
    {
        return new Cookies(new Config($base, false, 20, []));
    }

    public function test_https_uses_host_prefix_and_secure(): void
    {
        $c = $this->cookies('https://example.com');
        self::assertSame('__Host-s', $c->name('s'));
        self::assertSame('__Host-s=abc; Max-Age=60; Path=/; HttpOnly; SameSite=Lax; Secure', $c->set(new Response(), 's', 'abc', 60)->getHeaderLine('Set-Cookie'));
    }

    public function test_localhost_drops_prefix_and_secure(): void
    {
        $c = $this->cookies('http://localhost:8080');
        self::assertSame('s', $c->name('s'));
        $line = $c->set(new Response(), 's', 'abc', 60)->getHeaderLine('Set-Cookie');
        self::assertSame('s=abc; Max-Age=60; Path=/; HttpOnly; SameSite=Lax', $line);
        self::assertStringNotContainsString('Domain', $line);
    }

    public function test_clear(): void
    {
        $line = $this->cookies('https://example.com')->clear(new Response(), 's')->getHeaderLine('Set-Cookie');
        self::assertSame('__Host-s=; Max-Age=0; Path=/; HttpOnly; SameSite=Lax; Secure', $line);
    }

    public function test_set_refuses_unsafe_value(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->cookies('https://example.com')->set(new Response(), 's', "a;b", 1);
    }

    public function test_read_parses_multiple_cookies_and_only_the_prefixed_name(): void
    {
        $c = $this->cookies('https://example.com');
        $req = static fn (string $h) => (new ServerRequest('GET', '/'))->withHeader('Cookie', $h);
        self::assertSame('v_1-X', $c->read($req('a=1; __Host-s=v_1-X; b=2'), 's'));
        self::assertNull($c->read($req('s=plain'), 's'));
        self::assertNull($c->read($req('__Host-s=bad value!'), 's'));
        self::assertNull($c->read($req('__Host-s='), 's'));
        self::assertNull($c->read(new ServerRequest('GET', '/'), 's'));
        self::assertSame('plain', $this->cookies('http://127.0.0.1')->read($req('s=plain'), 's'));
    }
}
