<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Paths;
use ChatCms\Render\IslandFingerprint;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/* The site group: scripts/test --group site checks only the site in app/, in seconds. */
#[Group('site')]
final class ShippedIslandsTest extends TestCase
{
    public function test_shipped_bundle_is_current(): void
    {
        $repo = dirname(__DIR__, 2);
        if (!is_dir($repo . '/app/islands')) {
            self::markTestSkipped('Islands are not used: app/islands/ does not exist');
        }
        self::assertTrue(
            IslandFingerprint::isCurrent(Paths::fromApp($repo . '/app'), $repo),
            'app/templates/islands.js or islands.css is stale (sources, package.json, pnpm-lock.yaml, vite.config.ts or tsconfig.json changed): run scripts/js and commit them',
        );
    }
}
