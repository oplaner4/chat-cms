<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Draft;

use ChatCms\Draft\Redirects;
use PHPUnit\Framework\TestCase;

final class RedirectsTest extends TestCase
{
    public function test_adds_flattens_and_prunes(): void
    {
        $m = Redirects::afterSlugChange([], 'a', 'b', ['b']);
        self::assertSame(['a' => 'b'], $m);
        $m = Redirects::afterSlugChange($m, 'b', 'c', ['c']);
        self::assertSame(['a' => 'c', 'b' => 'c'], $m);
        $m = Redirects::afterSlugChange($m, 'c', 'a', ['a']);
        self::assertSame(['b' => 'a', 'c' => 'a'], $m);
        self::assertSame([], Redirects::afterSlugChange([], 'x', 'x', ['x']));
    }

    public function test_numeric_slugs_survive_int_key_coercion(): void
    {
        $m = Redirects::afterSlugChange([], '2024', 'archive', ['archive']);
        self::assertSame('archive', $m['2024']);
        $m = Redirects::afterSlugChange($m, 'archive', '2024', ['2024']);
        self::assertSame(['archive' => '2024'], $m);
        $m = Redirects::afterSlugChange(['2024' => 'archive'], 'archive', 'news', ['news']);
        self::assertSame(['2024' => 'news', 'archive' => 'news'], $m);
    }

    public function test_home_slug_can_be_redirect_source(): void
    {
        self::assertSame(['' => 'start'], Redirects::afterSlugChange([], '', 'start', ['start']));
    }

    public function test_after_delete_only_prunes(): void
    {
        self::assertSame(['a' => 'b'], Redirects::afterDelete(['a' => 'b', 'c' => 'gone'], ['b']));
        self::assertSame([], Redirects::afterDelete(['a' => 'b'], ['a', 'b']));
    }
}
