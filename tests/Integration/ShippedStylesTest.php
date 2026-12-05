<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration;

use ChatCms\Paths;
use ChatCms\Render\StyleFingerprint;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/* The site group: scripts/test --group site checks only the site in app/, in seconds. */
#[Group('site')]
final class ShippedStylesTest extends TestCase
{
    public function test_shipped_stylesheet_is_current(): void
    {
        $app = dirname(__DIR__, 2) . '/app';
        if (!is_file($app . '/styles/site.css')) {
            self::markTestSkipped('Tailwind is not used: app/styles/site.css does not exist');
        }
        $paths = Paths::fromApp($app);
        self::assertNotNull(StyleFingerprint::current($paths), 'app/styles/site.css is missing');
        self::assertTrue(StyleFingerprint::isCurrent($paths), 'app/templates/site.css is stale: run scripts/css and commit it');
    }
}
