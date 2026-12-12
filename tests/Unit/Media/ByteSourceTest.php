<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media;

use ChatCms\Media\ByteSource;
use ChatCms\Media\FileSource;
use ChatCms\Media\StringSource;
use ChatCms\Tests\Support\ByteSourceCases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ByteSourceTest extends TestCase
{
    use ByteSourceCases;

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

    /** @return \Closure(string): ByteSource */
    private function maker(string $kind): \Closure
    {
        return fn (string $bytes): ByteSource => $this->source($kind, $bytes);
    }

    #[DataProvider('kinds')]
    public function test_size(string $kind): void
    {
        $this->caseSize($this->maker($kind));
    }

    #[DataProvider('kinds')]
    public function test_reads_a_range(string $kind): void
    {
        $this->caseReadsARange($this->maker($kind));
    }

    #[DataProvider('kinds')]
    public function test_short_read_at_the_end(string $kind): void
    {
        $this->caseShortReadAtTheEnd($this->maker($kind));
    }

    #[DataProvider('kinds')]
    public function test_negative_is_refused(string $kind): void
    {
        $this->caseNegativeIsRefused($this->maker($kind));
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
