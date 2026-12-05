<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Render;

use ChatCms\Render\FixedRoutes;
use PHPUnit\Framework\TestCase;

final class CspTest extends TestCase
{
    public function test_live_csp_allows_only_same_origin_scripts(): void
    {
        self::assertSame(
            "default-src 'self'; script-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; "
            . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
            FixedRoutes::csp([]),
        );
    }

    public function test_csp_origins_never_serve_scripts(): void
    {
        $directives = [];
        foreach (explode('; ', FixedRoutes::csp(['https://cdn.example'])) as $directive) {
            [$name] = explode(' ', $directive, 2);
            $directives[$name] = $directive;
        }

        self::assertSame("script-src 'self'", $directives['script-src']);
        self::assertSame("default-src 'self' https://cdn.example", $directives['default-src']);
        self::assertSame("img-src 'self' data: https://cdn.example", $directives['img-src']);
        self::assertSame("style-src 'self' 'unsafe-inline' https://cdn.example", $directives['style-src']);
    }
}
