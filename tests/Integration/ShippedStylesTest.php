<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Paths;
use ChatCms\Render\StyleFingerprint;
use PHPUnit\Framework\TestCase;

final class ShippedStylesTest extends TestCase
{
    public function test_shipped_stylesheet_is_current(): void
    {
        $paths = Paths::fromApp(dirname(__DIR__, 2) . '/app');
        self::assertNotNull(StyleFingerprint::current($paths), 'app/styles/site.css is missing');
        self::assertTrue(StyleFingerprint::isCurrent($paths), 'app/templates/site.css is stale: run ./css and commit it');
    }
}
