<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Clock;

final class FixedClock implements Clock
{
    private \DateTimeImmutable $now;

    public function __construct(string $iso)
    {
        $this->now = new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(string $interval): void
    {
        $this->now = $this->now->modify($interval);
    }
}
