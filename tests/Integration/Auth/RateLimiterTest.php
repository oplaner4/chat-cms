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

    public function test_ipv6_shares_a_64_bucket(): void
    {
        $site = TempSite::create();
        try {
            $clock = new FixedClock('2026-12-03T10:00:00Z');
            $r = new RateLimiter(new AuthStore($site->paths, $clock), $clock);
            self::assertSame(0, $r->hit('register', '2001:db8:1:2::1', 2, 600));
            self::assertSame(0, $r->hit('register', '2001:db8:1:2::ffff', 2, 600));
            self::assertGreaterThan(0, $r->hit('register', '2001:db8:1:2:abcd::9', 2, 600));
            self::assertSame(0, $r->hit('register', '2001:db8:1:3::1', 2, 600));
            // IPv4-mapped IPv6 is the IPv4 address: separate clients stay separate, the same client is one bucket.
            self::assertSame(0, $r->hit('mapped', '::ffff:1.2.3.4', 1, 600));
            self::assertSame(0, $r->hit('mapped', '::ffff:9.9.9.9', 1, 600));
            self::assertGreaterThan(0, $r->hit('mapped', '1.2.3.4', 1, 600));
            self::assertGreaterThan(0, $r->hit('mapped', '::ffff:9.9.9.9', 1, 600));
            // IPv4 stays per address.
            self::assertSame(0, $r->hit('register', '1.2.3.4', 1, 600));
            self::assertGreaterThan(0, $r->hit('register', '1.2.3.4', 1, 600));
            self::assertSame(0, $r->hit('register', '1.2.3.5', 1, 600));
        } finally {
            $site->destroy();
        }
    }

    public function test_parallel_burst_allows_exactly_the_limit(): void
    {
        $site = TempSite::create();
        try {
            $p = $site->paths;
            $procs = [];
            for ($i = 0; $i < 6; $i++) {
                $procs[] = proc_open([PHP_BINARY, __DIR__ . '/../../Support/rate_hit.php', $p->app, $p->data, $p->public, '10'], [1 => ['pipe', 'w']], $pipes);
                $pipesAll[] = $pipes;
            }
            $allowed = 0;
            foreach ($procs as $i => $proc) {
                $allowed += (int) stream_get_contents($pipesAll[$i][1]);
                proc_close($proc);
            }
            self::assertSame(5, $allowed);
        } finally {
            $site->destroy();
        }
    }
}
