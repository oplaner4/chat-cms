<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\ByteSource;
use ChatCms\Media\FileSource;
use ChatCms\Media\StringSource;
use ChatCms\Media\ZipDirectoryTooLarge;
use ChatCms\Media\ZipEntries;
use ChatCms\Tests\Support\FileFixtures;
use PHPUnit\Framework\TestCase;

final class ZipEntriesTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $path) {
            @unlink($path);
        }
        $this->temp = [];
    }

    private function tempFile(string $bytes): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zipt');
        file_put_contents($path, $bytes);
        $this->temp[] = $path;
        return $path;
    }

    /** @return list<ByteSource> the same bytes as a string and as a file */
    private function sources(string $bytes): array
    {
        return [new StringSource($bytes), new FileSource($this->tempFile($bytes))];
    }

    /** @param list<string>|null $expected */
    private function assertNames(?array $expected, string $bytes): void
    {
        foreach ($this->sources($bytes) as $s) {
            self::assertSame($expected, ZipEntries::names($s), $s::class);
        }
    }

    private function assertRead(?string $expected, string $bytes, string $name, int $max): void
    {
        foreach ($this->sources($bytes) as $s) {
            self::assertSame($expected, ZipEntries::read($s, $name, $max), $s::class);
        }
    }

    public function test_lists_names(): void
    {
        $this->assertNames(['a.txt', 'b/c.xml'], FileFixtures::zipOf(['a.txt' => 'x', 'b/c.xml' => '<y/>']));
    }

    public function test_archive_comment(): void
    {
        $this->assertNames(['a.txt'], FileFixtures::zipOf(['a.txt' => 'x'], false, 'made by a tool; PK' . "\x05\x06" . ' inside'));
    }

    public function test_zip64_end_records(): void
    {
        $this->assertNames(['a.txt'], FileFixtures::zip64());
    }

    public function test_bytes_after_the_end_are_ignored(): void
    {
        $this->assertNames(['a.txt'], FileFixtures::zipOf(['a.txt' => 'x']) . "\n");
        $this->assertNames(['a.txt'], FileFixtures::zipOf(['a.txt' => 'x']) . str_repeat("\0", 4096));
        $this->assertNames(['a.txt'], FileFixtures::zip64() . 'junk');
        $this->assertRead('x', FileFixtures::zipOf(['a.txt' => 'x']) . 'junk', 'a.txt', 10);
    }

    public function test_truncated_gives_null(): void
    {
        $zip = FileFixtures::docx();
        $this->assertNames(null, substr($zip, 0, intdiv(strlen($zip), 2)));
        $this->assertNames(null, substr($zip, 0, -10));
        $this->assertNames(null, substr(FileFixtures::zip64(), 0, -30));
    }

    public function test_directory_pointing_outside_gives_null(): void
    {
        $zip = FileFixtures::zipOf(['a.txt' => 'x']);
        $eocd = strrpos($zip, "PK\x05\x06");
        $this->assertNames(null, substr_replace($zip, pack('V', 0x7FFFFFF0), $eocd + 16, 4));   // central directory offset
    }

    public function test_reads_an_entry(): void
    {
        $zip = FileFixtures::zipOf(['a.txt' => 'stored?', 'b.xml' => str_repeat('<deflated/>', 50)]);
        $this->assertRead('stored?', $zip, 'a.txt', 1000);
        $this->assertRead(str_repeat('<deflated/>', 50), $zip, 'b.xml', 1000);
        $this->assertRead('hi', FileFixtures::zip64(), 'a.txt', 1000);
        $this->assertRead(null, $zip, 'missing', 1000);
        $this->assertRead(null, $zip, 'b.xml', 100);   // larger than the limit
        $this->assertRead(null, substr($zip, 0, 20) . str_repeat("\0", strlen($zip) - 20), 'a.txt', 1000);
    }

    public function test_not_a_zip_gives_null(): void
    {
        $this->assertNames(null, 'hello');
        $this->assertNames(null, '');
        $this->assertNames(null, "PK\x05\x06");
    }

    public function test_readable_and_contains_agree_with_names(): void
    {
        $zip = FileFixtures::zipOf(['a.txt' => 'x', 'b/c.xml' => '<y/>']);
        foreach ($this->sources($zip) as $s) {
            self::assertTrue(ZipEntries::readable($s));
            self::assertTrue(ZipEntries::contains($s, 'b/c.xml'));
            self::assertFalse(ZipEntries::contains($s, 'nope'));
        }
        foreach ($this->sources(substr($zip, 0, -10)) as $s) {
            self::assertFalse(ZipEntries::readable($s));
            self::assertNull(ZipEntries::contains($s, 'a.txt'));
        }
    }

    public function test_end_record_in_comment_and_truncated_through_a_file(): void
    {
        set_error_handler(static function (int $no, string $msg): never {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $inComment = FileFixtures::zipOf(['a.txt' => 'x'], false, 'PK' . "\x05\x06" . str_repeat('z', 30));
            $file = new FileSource($this->tempFile($inComment));
            self::assertSame(['a.txt'], ZipEntries::names($file));
            $cut = substr($inComment, 0, -40);
            self::assertNull(ZipEntries::names(new FileSource($this->tempFile($cut))));
            self::assertNull(ZipEntries::names(new FileSource($this->tempFile("PK\x05\x06" . str_repeat('a', 10)))));
            self::assertNull(ZipEntries::names(new FileSource($this->tempFile(substr(FileFixtures::zip64(), 0, -30)))));
        } finally {
            restore_error_handler();
        }
    }

    public function test_reads_only_the_tail_and_the_directory(): void
    {
        $zip = FileFixtures::zipOf(['big.bin' => str_repeat("\0", 20_000_000), 'a.txt' => 'x'], true);
        $counting = new class (new FileSource($this->tempFile($zip))) implements ByteSource {
            public int $total = 0;

            public function __construct(private readonly ByteSource $inner)
            {
            }

            public function size(): int
            {
                return $this->inner->size();
            }

            public function read(int $offset, int $length): string
            {
                $bytes = $this->inner->read($offset, $length);
                $this->total += strlen($bytes);
                return $bytes;
            }
        };
        unset($zip);
        self::assertSame(['big.bin', 'a.txt'], ZipEntries::names($counting));
        self::assertLessThan(1_000_000, $counting->total);
    }

    public function test_directory_above_the_cap_throws(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zipt');
        $this->temp[] = $path;
        $h = fopen($path, 'wb');
        ftruncate($h, 40_000_000);
        fseek($h, 40_000_000);
        fwrite($h, "PK\x05\x06" . pack('vvvvVVv', 0, 0, 1, 1, 40_000_000, 0, 0));
        fclose($h);
        $s = new FileSource($path);
        foreach ([
            static fn () => ZipEntries::names($s),
            static fn () => ZipEntries::readable($s),
            static fn () => ZipEntries::contains($s, 'x'),
        ] as $call) {
            try {
                $call();
                self::fail('expected ZipDirectoryTooLarge');
            } catch (ZipDirectoryTooLarge) {
                self::assertTrue(true);
            }
        }
    }

    public function test_many_entries_are_scanned_without_listing_them(): void
    {
        $count = 500_000;
        $header = "PK\x01\x02" . str_repeat("\0", 24) . pack('v', 1) . str_repeat("\0", 16) . 'a';
        self::assertSame(47, strlen($header));
        $path = (string) tempnam(sys_get_temp_dir(), 'zipt');
        $this->temp[] = $path;
        $h = fopen($path, 'wb');
        $chunk = str_repeat($header, 10_000);
        for ($i = 0; $i < $count / 10_000; $i++) {
            fwrite($h, $chunk);
        }
        $size = $count * 47;
        fwrite($h, "PK\x05\x06" . pack('vvvvVVv', 0, 0, 0xFFFE, 0xFFFE, 0, 0, 0));
        fclose($h);
        // The end record above has placeholders; rewrite it with the real count, size and offset.
        $h = fopen($path, 'r+b');
        fseek($h, $size);
        fwrite($h, "PK\x05\x06" . pack('vvvvVVv', 0, 0, $count, $count, $size, 0, 0));
        fclose($h);
        $s = new FileSource($path);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        self::assertFalse(ZipEntries::contains($s, 'x'));
        self::assertTrue(ZipEntries::readable($s));
        self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}
