<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\MediaUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaUrlTest extends TestCase
{
    private const string ID = 'm_0123456789ab';
    private const string BASE = 'https://cdn.example.net/site-a';

    public function test_without_a_base(): void
    {
        $urls = new MediaUrl();
        self::assertSame('/media/' . self::ID . '/original.jpg', $urls->of(['file' => self::ID . '/original.jpg']));
        self::assertSame('/_files/' . self::ID . '/a.ifc', $urls->of(['file' => self::ID . '/a.ifc', 'store' => 'private']));
    }

    public function test_with_a_base(): void
    {
        $urls = new MediaUrl(self::BASE);
        self::assertSame(self::BASE . '/media/' . self::ID . '/original.jpg', $urls->of(['file' => self::ID . '/original.jpg']));
        self::assertSame('/_files/' . self::ID . '/a.ifc', $urls->of(['file' => self::ID . '/a.ifc', 'store' => 'private']));
    }

    public function test_variant(): void
    {
        self::assertSame('/media/' . self::ID . '/480.webp', (new MediaUrl())->variant(self::ID . '/480.webp'));
        self::assertSame(self::BASE . '/media/' . self::ID . '/480.webp', (new MediaUrl(self::BASE))->variant(self::ID . '/480.webp'));
    }

    /** @return iterable<string, array{string, string}> href => expected with the base */
    public static function hrefs(): iterable
    {
        $id = self::ID;
        yield 'media path' => ["/media/$id/original.jpg", self::BASE . "/media/$id/original.jpg"];
        yield 'query and fragment' => ["/media/$id/480.jpg?v=1#x", self::BASE . "/media/$id/480.jpg?v=1#x"];
        yield 'no id' => ['/media/x', '/media/x'];
        yield 'nested file' => ["/media/$id/a/b", "/media/$id/a/b"];
        yield 'listed download' => ["/_files/$id/a.ifc", "/_files/$id/a.ifc"];
        yield 'page' => ['/about', '/about'];
        yield 'other origin' => ["https://other.example/media/$id/a.jpg", "https://other.example/media/$id/a.jpg"];
        yield 'protocol-relative' => ["//evil.example/media/$id/a.jpg", "//evil.example/media/$id/a.jpg"];
        yield 'bad id' => ['/media/m_0123/a.jpg', '/media/m_0123/a.jpg'];
        yield 'no file' => ["/media/$id/", "/media/$id/"];
    }

    #[DataProvider('hrefs')]
    public function test_rewrite(string $href, string $expected): void
    {
        self::assertSame($expected, (new MediaUrl(self::BASE))->rewrite($href));
        self::assertSame($href, (new MediaUrl())->rewrite($href), 'without a base nothing changes');
    }
}
