<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Paths;
use ChatCms\Render\SystemStyleFingerprint;
use PHPUnit\Framework\TestCase;

final class ShippedSystemStylesTest extends TestCase
{
    public function test_shipped_system_stylesheet_is_current(): void
    {
        $paths = Paths::fromApp(dirname(__DIR__, 2) . '/app');
        self::assertNotNull(SystemStyleFingerprint::current($paths), 'app/styles-system/system.css is missing');
        self::assertTrue(
            SystemStyleFingerprint::isCurrent($paths),
            'app/templates-system/system.css is stale: run scripts/css and commit it',
        );
    }
}
