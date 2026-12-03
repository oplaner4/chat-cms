<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\RateLimiter;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class RateLimiterTest extends TestCase
{
    public function test_window_limits_and_reset(): void
    {
        $site = TempSite::create();
        try {
            $clock = new FixedClock('2026-12-03T10:00:00Z');
            $r = new RateLimiter(new AuthStore($site->paths, $clock), $clock);
            foreach (range(1, 3) as $_) {
                self::assertSame(0, $r->hit('register', '1.2.3.4', 3, 600));
            }
            $clock->advance('PT100S');
            self::assertSame(500, $r->hit('register', '1.2.3.4', 3, 600));
            self::assertSame(0, $r->hit('register', '5.6.7.8', 3, 600));
            self::assertSame(0, $r->hit('token', '1.2.3.4', 3, 600));
            $clock->advance('PT501S');
            self::assertSame(0, $r->hit('register', '1.2.3.4', 3, 600));
        } finally {
            $site->destroy();
        }
    }
}
