<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\ZipEntries;
use ChatCms\Tests\Support\FileFixtures;
use PHPUnit\Framework\TestCase;

final class ZipEntriesTest extends TestCase
{
    public function test_lists_names(): void
    {
        self::assertSame(['a.txt', 'b/c.xml'], ZipEntries::names(FileFixtures::zipOf(['a.txt' => 'x', 'b/c.xml' => '<y/>'])));
    }

    public function test_archive_comment(): void
    {
        self::assertSame(['a.txt'], ZipEntries::names(FileFixtures::zipOf(['a.txt' => 'x'], false, 'made by a tool; PK' . "\x05\x06" . ' inside')));
    }

    public function test_zip64_end_records(): void
    {
        self::assertSame(['a.txt'], ZipEntries::names(FileFixtures::zip64()));
    }

    public function test_bytes_after_the_end_are_ignored(): void
    {
        self::assertSame(['a.txt'], ZipEntries::names(FileFixtures::zipOf(['a.txt' => 'x']) . "\n"));
        self::assertSame(['a.txt'], ZipEntries::names(FileFixtures::zipOf(['a.txt' => 'x']) . str_repeat("\0", 4096)));
        self::assertSame(['a.txt'], ZipEntries::names(FileFixtures::zip64() . 'junk'));
        self::assertSame('x', ZipEntries::read(FileFixtures::zipOf(['a.txt' => 'x']) . 'junk', 'a.txt', 10));
    }

    public function test_truncated_gives_null(): void
    {
        $zip = FileFixtures::docx();
        self::assertNull(ZipEntries::names(substr($zip, 0, intdiv(strlen($zip), 2))));
        self::assertNull(ZipEntries::names(substr($zip, 0, -10)));
        self::assertNull(ZipEntries::names(substr(FileFixtures::zip64(), 0, -30)));
    }

    public function test_directory_pointing_outside_gives_null(): void
    {
        $zip = FileFixtures::zipOf(['a.txt' => 'x']);
        $eocd = strrpos($zip, "PK\x05\x06");
        $broken = substr_replace($zip, pack('V', 0x7FFFFFF0), $eocd + 16, 4);   // central directory offset
        self::assertNull(ZipEntries::names($broken));
    }

    public function test_reads_an_entry(): void
    {
        $zip = FileFixtures::zipOf(['a.txt' => 'stored?', 'b.xml' => str_repeat('<deflated/>', 50)]);
        self::assertSame('stored?', ZipEntries::read($zip, 'a.txt', 1000));
        self::assertSame(str_repeat('<deflated/>', 50), ZipEntries::read($zip, 'b.xml', 1000));
        self::assertSame('hi', ZipEntries::read(FileFixtures::zip64(), 'a.txt', 1000));
        self::assertNull(ZipEntries::read($zip, 'missing', 1000));
        self::assertNull(ZipEntries::read($zip, 'b.xml', 100), 'larger than the limit');
        self::assertNull(ZipEntries::read(substr($zip, 0, 20) . str_repeat("\0", strlen($zip) - 20), 'a.txt', 1000));
    }

    public function test_not_a_zip_gives_null(): void
    {
        self::assertNull(ZipEntries::names('hello'));
        self::assertNull(ZipEntries::names(''));
        self::assertNull(ZipEntries::names("PK\x05\x06"));
    }
}
