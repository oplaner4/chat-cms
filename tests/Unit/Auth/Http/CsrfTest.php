<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Auth\Http;

use ChatCms\Auth\Http\Csrf;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    public function test_token_is_64_hex_and_random(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', Csrf::token());
        self::assertNotSame(Csrf::token(), Csrf::token());
    }

    public function test_matches(): void
    {
        $t = Csrf::token();
        self::assertTrue(Csrf::matches($t, $t));
        self::assertFalse(Csrf::matches($t, Csrf::token()));
        self::assertFalse(Csrf::matches(null, null));
        self::assertFalse(Csrf::matches('', ''));
        self::assertFalse(Csrf::matches($t, null));
        self::assertFalse(Csrf::matches($t, ''));
        self::assertFalse(Csrf::matches(null, $t));
    }
}
