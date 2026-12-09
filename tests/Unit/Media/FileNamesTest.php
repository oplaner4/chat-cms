<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\FileNames;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileNamesTest extends TestCase
{
    /** @return list<array{?string, string}> */
    public static function slugs(): array
    {
        return [
            ['Price List 2026.xlsx', 'price-list-2026'],
            ['C:\\Users\\x\\Price List.xlsx', 'price-list'],
            ['../../x.php', 'x'],
            ['報告.pdf', 'file'],
            ['.pdf', 'file'],
            ['', 'file'],
            [null, 'file'],
            ['a.tar.gz', 'a-tar'],
            ['  --Hello__World--  .pdf', 'hello-world'],
            [str_repeat('a', 300) . '.pdf', str_repeat('a', 60)],
            [str_repeat('a', 59) . ' b.pdf', str_repeat('a', 59)],
            ["x\0y.pdf", 'x-y'],
        ];
    }

    #[DataProvider('slugs')]
    public function test_slug(?string $in, string $out): void
    {
        self::assertSame($out, FileNames::slug($in));
    }

    public function test_slug_drops_accents(): void
    {
        if (!class_exists(\Normalizer::class)) {
            self::markTestSkipped('intl is not installed: accented letters become dashes');
        }
        self::assertSame('priloha-c-1', FileNames::slug('Příloha č. 1.pdf'));
    }

    public function test_from_header(): void
    {
        self::assertSame('Příloha.pdf', FileNames::fromHeader(rawurlencode('Příloha.pdf')));
        self::assertSame('a b.pdf', FileNames::fromHeader('a%20b.pdf'));
        self::assertNull(FileNames::fromHeader('%C3%28'), 'invalid UTF-8');
        self::assertNull(FileNames::fromHeader(str_repeat('a', 1001)));
        self::assertNull(FileNames::fromHeader(''));
    }

    public function test_from_url(): void
    {
        self::assertSame('Price List.xlsx', FileNames::fromUrl('https://ex.com/files/Price%20List.xlsx?x=1'));
        self::assertSame('b', FileNames::fromUrl('https://ex.com/a/b/'));
        self::assertNull(FileNames::fromUrl('https://ex.com/'));
        self::assertNull(FileNames::fromUrl('https://ex.com'));
    }
}
