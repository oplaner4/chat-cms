<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit;

use ChatCms\Error\InvalidId;
use ChatCms\Ids;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IdsTest extends TestCase
{
    #[DataProvider('validSlugs')]
    public function test_accepts_slug(string $s): void
    {
        self::assertSame($s, Ids::slug($s));
    }

    public static function validSlugs(): array
    {
        return [[''], ['about'], ['a-b/c-1'], ['products/widgets/blue']];
    }

    #[DataProvider('badSlugs')]
    public function test_rejects_slug(string $s): void
    {
        $this->expectException(InvalidId::class);
        Ids::slug($s);
    }

    public static function badSlugs(): array
    {
        return [['/about'], ['about/'], ['About'], ['a//b'], ['../x'], ['a b'], ['mcp'], ['media/x'], ['_preview'], ['.well-known/x'], ['setup'], ['export/x'], ['_health'], ['_tick'], ["a\n"]];
    }

    public function test_entry_id_rules(): void
    {
        self::assertSame('home', Ids::entryId('home'));
        foreach (['', 'Home', 'a/b', '..', str_repeat('a', 65), 'a_b'] as $bad) {
            try {
                Ids::entryId($bad);
                self::fail($bad);
            } catch (InvalidId $e) {
                self::assertSame('entry', $e->kind);
            }
        }
    }

    public function test_media_id(): void
    {
        self::assertSame('m_0123456789ab', Ids::mediaId('m_0123456789ab'));
        $this->expectException(InvalidId::class);
        Ids::mediaId('m_../../etc');
    }

    public function test_release_ids_round_trip(): void
    {
        self::assertSame('r_0001', Ids::release(1));
        self::assertSame('r_12345', Ids::release(12345));
        self::assertSame(42, Ids::releaseNumber('r_0042'));
        $this->expectException(InvalidId::class);
        Ids::releaseNumber('r_../x');
    }

    public function test_type_name(): void
    {
        self::assertSame('page', Ids::typeName('page'));
        self::assertSame('blogPost', Ids::typeName('blogPost'));
        $this->expectException(InvalidId::class);
        Ids::typeName('Page');
    }
}
