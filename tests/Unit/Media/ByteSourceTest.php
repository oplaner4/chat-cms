<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\ByteSource;
use ChatCms\Media\FileSource;
use ChatCms\Media\StringSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ByteSourceTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $path) {
            @unlink($path);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function kinds(): iterable
    {
        yield 'string' => ['string'];
        yield 'file' => ['file'];
    }

    private function source(string $kind, string $bytes): ByteSource
    {
        if ($kind === 'string') {
            return new StringSource($bytes);
        }
        $path = tempnam(sys_get_temp_dir(), 'bs');
        self::assertIsString($path);
        $this->temp[] = $path;
        file_put_contents($path, $bytes);

        return new FileSource($path);
    }

    #[DataProvider('kinds')]
    public function test_size(string $kind): void
    {
        self::assertSame(6, $this->source($kind, 'abcdef')->size());
        self::assertSame(0, $this->source($kind, '')->size());
    }

    #[DataProvider('kinds')]
    public function test_reads_a_range(string $kind): void
    {
        self::assertSame('cde', $this->source($kind, 'abcdef')->read(2, 3));
    }

    #[DataProvider('kinds')]
    public function test_short_read_at_the_end(string $kind): void
    {
        $source = $this->source($kind, 'abcdef');
        self::assertSame('ef', $source->read(4, 10));
        self::assertSame('', $source->read(6, 1));
        self::assertSame('', $source->read(100, 1));
    }

    #[DataProvider('kinds')]
    public function test_negative_is_refused(string $kind): void
    {
        $source = $this->source($kind, 'abcdef');
        try {
            $source->read(-1, 1);
            self::fail('negative offset accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $source->read(0, -1);
    }

    public function test_missing_file_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        new FileSource(sys_get_temp_dir() . '/no-such-file-' . bin2hex(random_bytes(4)));
    }

    public function test_large_sparse_file_reads_with_bounded_memory(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'bs');
        self::assertIsString($path);
        $this->temp[] = $path;
        $handle = fopen($path, 'wb');
        self::assertIsResource($handle);
        fwrite($handle, 'start');
        ftruncate($handle, 1024 * 1024 * 1024 - 16);
        fseek($handle, 0, SEEK_END);
        fwrite($handle, 'sixteen bytes!!!');
        fclose($handle);

        $source = new FileSource($path);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $tail = $source->read($source->size() - 16, 16);

        self::assertSame('sixteen bytes!!!', $tail);
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
    }
}
