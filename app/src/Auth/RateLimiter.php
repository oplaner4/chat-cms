<?php

declare(strict_types=1);

namespace ChatCms\Auth;

use ChatCms\Clock;

/** Fixed-window limiter per (bucket, ip); IPv6 addresses share a bucket per /64. */
final class RateLimiter
{
    public function __construct(private AuthStore $store, private Clock $clock)
    {
    }

    /** @return int seconds to wait, 0 when allowed */
    public function hit(string $bucket, string $ip, int $limit, int $windowSeconds): int
    {
        $ip = self::bucketOf($ip);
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

    /** An IPv4-mapped IPv6 address becomes the IPv4 address, any other IPv6 address its /64 prefix; anything else is kept. */
    private static function bucketOf(string $ip): string
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? inet_pton($ip) : false;
        if ($bin === false) {
            return $ip;
        }
        if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12));
        }
        return bin2hex(substr($bin, 0, 8)) . '/64';
    }
}
