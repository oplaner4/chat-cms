<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Render;

use ChatCms\Render\Links;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LinksTest extends TestCase
{
    #[DataProvider('hrefs')]
    public function test_is_allowed(string $href, bool $ok): void
    {
        self::assertSame($ok, Links::isAllowed($href), bin2hex($href));
    }

    public static function hrefs(): array
    {
        return [['https://a.example/x', true], ['/about/', true], ['mailto:a@b.cz', true], ['tel:+420123', true],
            ['HTTP://a.example', true], ['MAILTO:a@b.cz', true], ['/', true],
            ['javascript:alert(1)', false], ['JaVaScRiPt:alert(1)', false], ['//evil.example', false], ['data:text/html,x', false],
            [' javascript:alert(1)', false], ['about', false], ['/\\evil.example', false], ["/a\nb", false], ['https://a b', false],
            ['https://', false], ['http:///x', false], ['', false], ["/a\u{00A0}b", false], ["/a\u{2028}b", false],
            ["/\xff", false], ['/' . str_repeat('a', 2000), false], ['/' . str_repeat('a', 1999), true]];
    }

    public function test_rejects_control_characters(): void
    {
        foreach (["java\tscript:alert(1)", "https://a.example/\n", "/a b", "\x00/x"] as $h) {
            self::assertFalse(Links::isAllowed($h), json_encode($h));
        }
    }

    public function test_prefix_only_touches_site_relative(): void
    {
        self::assertSame('/_preview/about/', Links::withPrefix('/about/', '/_preview'));
        self::assertSame('/_preview/', Links::withPrefix('/', '/_preview'));
        self::assertSame('https://x.example/', Links::withPrefix('https://x.example/', '/_preview'));
        self::assertSame('/about/', Links::withPrefix('/about/', ''));
        self::assertSame('//evil.example', Links::withPrefix('//evil.example', '/_preview'));
    }

    public function test_prefix_leaves_media_urls_alone(): void
    {
        self::assertSame('/media/a.jpg', Links::withPrefix('/media/a.jpg', '/_preview'));
        self::assertSame('/media', Links::withPrefix('/media', '/_preview'));
        self::assertSame('/media?x=1', Links::withPrefix('/media?x=1', '/_preview'));
        self::assertSame('/_preview/mediakit/', Links::withPrefix('/mediakit/', '/_preview'));
    }

    public function test_files_urls_count_as_media(): void
    {
        self::assertTrue(Links::isMedia('/_files/m_000000000001/a.ifc'));
        self::assertTrue(Links::isMedia('/_files'));
        self::assertFalse(Links::isMedia('/_filesx'));
        self::assertSame('/_files/m_000000000001/a.ifc', Links::withPrefix('/_files/m_000000000001/a.ifc', '/_preview'));
    }
}
