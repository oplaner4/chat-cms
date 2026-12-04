<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Ops;

use ChatCms\Config;
use ChatCms\Ops\CanonicalHost;
use PHPUnit\Framework\TestCase;

final class CanonicalHostTest extends TestCase
{
    public function test_canonical_host(): void
    {
        $https = new Config('https://example.com', false, 20, []);
        foreach (['example.com', 'EXAMPLE.com', 'example.com:443'] as $h) {
            self::assertTrue(CanonicalHost::matches($https, $h), $h);
        }
        foreach (['example.com:8443', 'evil.com', '', 'example.com:80', 'xexample.com'] as $h) {
            self::assertFalse(CanonicalHost::matches($https, $h), $h);
        }
        $local = new Config('http://localhost:8080', false, 20, []);
        self::assertTrue(CanonicalHost::matches($local, 'localhost:8080'));
        self::assertFalse(CanonicalHost::matches($local, 'localhost'));
        self::assertTrue(CanonicalHost::matches(new Config('http://localhost', false, 20, []), 'localhost:80'));
    }
}
