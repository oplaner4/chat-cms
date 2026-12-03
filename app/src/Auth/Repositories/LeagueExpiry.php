<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Clock;

/**
 * league stamps expiry from real time (new DateTimeImmutable()); our records live on the injected
 * Clock. Carry the lifetime over, not the absolute instant, so both agree when Clock is the real clock
 * and tests with a fixed clock stay consistent.
 */
final class LeagueExpiry
{
    public static function onClock(\DateTimeImmutable $leagueExpiry, Clock $clock): int
    {
        return $clock->now()->getTimestamp() + max(1, $leagueExpiry->getTimestamp() - time());
    }
}
