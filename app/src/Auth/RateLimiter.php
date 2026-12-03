<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Clock;

/** Fixed-window limiter per (bucket, ip). */
final class RateLimiter
{
    public function __construct(private AuthStore $store, private Clock $clock)
    {
    }

    /** @return int seconds to wait, 0 when allowed */
    public function hit(string $bucket, string $ip, int $limit, int $windowSeconds): int
    {
        $now = $this->clock->now()->getTimestamp();
        $key = $bucket . '|' . $ip;
        $rec = $this->store->get('ratelimit', $key);
        $start = is_int($rec['window_start'] ?? null) ? $rec['window_start'] : null;
        $count = is_int($rec['count'] ?? null) ? $rec['count'] : 0;
        if ($start === null || $now >= $start + $windowSeconds) {
            $start = $now;
            $count = 0;
        }
        $end = $start + $windowSeconds;
        if ($count >= $limit) {
            return max(1, $end - $now);
        }
        $this->store->put('ratelimit', $key, ['window_start' => $start, 'count' => $count + 1], $end - $now);
        return 0;
    }
}
