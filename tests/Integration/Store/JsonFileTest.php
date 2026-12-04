<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Store;

use ChatCms\Store\JsonFile;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class JsonFileTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_round_trip_and_missing(): void
    {
        $f = $this->site->paths->data . '/a/b/c.json';
        self::assertNull(JsonFile::read($f));
        JsonFile::writeAtomic($f, ['a' => 'ž', 'u' => 'https://x/y']);
        self::assertSame(['a' => 'ž', 'u' => 'https://x/y'], JsonFile::read($f));
        self::assertStringContainsString('ž', file_get_contents($f));
        self::assertStringContainsString('https://x/y', file_get_contents($f));
        self::assertSame([], glob(dirname($f) . '/*.tmp.*'));
    }

    public function test_failed_write_leaves_old_file_intact(): void
    {
        $f = $this->site->paths->data . '/x.json';
        JsonFile::writeAtomic($f, ['v' => 1]);
        try {
            JsonFile::writeAtomic($f, ['bad' => NAN]);
            self::fail();
        } catch (\Throwable) {
        }
        self::assertSame(['v' => 1], JsonFile::read($f));
        self::assertSame([], glob(dirname($f) . '/*.tmp.*'));
    }

    public function test_write_temp_creates_a_new_file_and_never_overwrites(): void
    {
        $tmp = $this->site->paths->data . '/t.tmp';
        JsonFile::writeTemp($tmp, "abc\n");
        self::assertSame("abc\n", file_get_contents($tmp));
        try {
            JsonFile::writeTemp($tmp, 'other');
            self::fail('expected an exception');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot create', $e->getMessage());
        }
        self::assertSame("abc\n", file_get_contents($tmp));
    }

    public function test_invalid_json_throws(): void
    {
        $f = $this->site->paths->data . '/bad.json';
        file_put_contents($f, '{nope');
        $this->expectException(\RuntimeException::class);
        JsonFile::read($f);
    }
}
