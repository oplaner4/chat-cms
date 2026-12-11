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
            ['😀.pdf', 'file'],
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

    public function test_slug_transliterates_with_intl(): void
    {
        if (!class_exists(\Transliterator::class)) {
            self::markTestSkipped('intl is not installed');
        }
        self::assertSame('priloha-c-1', FileNames::slug('Příloha č. 1.pdf'));
        self::assertSame('lodz-strasse-aero', FileNames::slug('Łódź straße Ærø.pdf'));
        self::assertSame('prajs-list', FileNames::slug('Прайс-лист.xlsx'));
        self::assertMatchesRegularExpression('/^[a-z0-9-]+$/', FileNames::slug('報告.pdf'));
        self::assertNotSame('file', FileNames::slug('報告.pdf'));
    }

    public function test_slug_without_intl_still_folds_latin_cyrillic_and_greek(): void
    {
        self::assertSame('priloha-c-1-lodz-strasse-aero', FileNames::slug('Příloha č. 1 Łódź straße Ærø.pdf', intl: false));
        self::assertSame('cenik', FileNames::slug('Ceník.xlsx', intl: false));
        self::assertSame('prajs-list', FileNames::slug('Прайс-лист.xlsx', intl: false));
        self::assertSame('jizhak-shchuka', FileNames::slug('Їжак Щука.pdf', intl: false));
        self::assertSame('timokatalogos-2026', FileNames::slug('Τιμοκατάλογος 2026.pdf', intl: false));
        self::assertSame('file', FileNames::slug('価格表.xlsx', intl: false));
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
