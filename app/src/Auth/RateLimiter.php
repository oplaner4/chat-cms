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
        $wait = 0;
        $this->store->update('ratelimit', $bucket . '|' . $ip, function (?array $rec) use ($now, $limit, $windowSeconds, &$wait): array {
            $start = is_int($rec['window_start'] ?? null) ? $rec['window_start'] : null;
            $count = is_int($rec['count'] ?? null) ? $rec['count'] : 0;
            if ($start === null || $now >= $start + $windowSeconds) {
                $start = $now;
                $count = 0;
            }
            if ($count >= $limit) {
                $wait = max(1, $start + $windowSeconds - $now);
            } else {
                $count++;
            }
            return ['window_start' => $start, 'count' => $count];
        }, $windowSeconds);
        return $wait;
    }
}
