<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media\S3;

use ChatCms\Media\ByteSource;
use ChatCms\Media\FileSource;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\Fetched;
use ChatCms\Media\S3\ObjectInfo;
use ChatCms\Media\S3\ObjectSource;
use ChatCms\Media\S3\StorageError;
use ChatCms\Media\TypeSniffer;
use ChatCms\Tests\Support\ByteSourceCases;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FileFixtures;
use ChatCms\Tests\Support\ImageFixtures;
use PHPUnit\Framework\TestCase;

final class ObjectSourceTest extends TestCase
{
    use ByteSourceCases;

    private const string KEY = 'incoming/abc';

    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $f) {
            @unlink($f);
        }
    }

    private function tmpFile(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'objsrc');
        self::assertIsString($path);
        $this->tmp[] = $path;
        file_put_contents($path, $bytes);
        return $path;
    }

    /** An ObjectSource over `$bytes` stored in `$bucket` (a new FakeBucket when none is given). */
    private static function over(string $bytes, ?FakeBucket $bucket = null): ObjectSource
    {
        $bucket ??= new FakeBucket();
        $bucket->put(self::KEY, $bytes, 'application/octet-stream');
        $bucket->requests = 0;
        return new ObjectSource($bucket, self::KEY, strlen($bytes));
    }

    /**
     * A bucket holding one object of `$size` bytes whose content `$bytesAt(offset, length)` makes up as it is read,
     * so an object of any size costs no memory. Counts the GETs and the bytes it sends.
     */
    private static function madeUp(int $size, \Closure $bytesAt): Bucket
    {
        return new class ($size, $bytesAt) implements Bucket {
            public int $requests = 0;
            public int $bytesSent = 0;

            public function __construct(private readonly int $size, private readonly \Closure $bytesAt)
            {
            }

            public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
            {
                $this->requests++;
                [$start, $end] = [0, $this->size - 1];
                if ($range !== null && preg_match('/^bytes=(\d+)-(\d+)$/D', $range, $m) === 1) {
                    [$start, $end] = [(int) $m[1], min((int) $m[2], $this->size - 1)];
                }
                $length = $end - $start + 1;
                return new Fetched($range === null ? 200 : 206, $length, $range === null ? null : "bytes $start-$end/{$this->size}", chunks: $this->chunks($start, $length));
            }

            /** @return \Generator<string> */
            private function chunks(int $start, int $length): \Generator
            {
                for ($at = 0; $at < $length; $at += 65536) {
                    $chunk = ($this->bytesAt)($start + $at, min(65536, $length - $at));
                    $this->bytesSent += strlen($chunk);
                    yield $chunk;
                }
            }

            public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void
            {
                throw new \LogicException('not used');
            }

            public function head(string $key): ?ObjectInfo
            {
                throw new \LogicException('not used');
            }

            public function list(string $prefix): iterable
            {
                throw new \LogicException('not used');
            }

            public function delete(array $keys): void
            {
                throw new \LogicException('not used');
            }

            public function name(): string
            {
                return 'made-up';
            }

            public function copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string $disposition = null, ?string $ifMatch = null): void
            {
                throw new \LogicException('not used');
            }

            public function signedGet(string $key, int $ttl): string
            {
                throw new \LogicException('not used');
            }

            public function signedPut(string $key, int $size, int $ttl): string
            {
                throw new \LogicException('not used');
            }
        };
    }

    /** A DOCX of about `$bytes` bytes: a stored entry of random bytes between its parts and [Content_Types].xml. */
    private static function docxOf(int $bytes): string
    {
        return FileFixtures::zipOf([
            '_rels/.rels' => '<x/>',
            'word/document.xml' => '<x/>',
            'word/media/pad.bin' => random_bytes($bytes),
            '[Content_Types].xml' => FileFixtures::contentTypes('word/document.xml', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'),
        ], stored: true);
    }

    public function test_reads_like_a_file(): void
    {
        $this->assertReadsLikeAFile(fn (string $bytes): ByteSource => self::over($bytes));
    }

    public function test_reads_a_large_object_like_a_file(): void
    {
        $bytes = random_bytes(ObjectSource::WHOLE_MAX + 300_000);
        $source = self::over($bytes);
        $size = strlen($bytes);

        self::assertSame($size, $source->size());
        foreach ([[0, 10], [5, 262_144], [262_140, 10], [$size - 100, 100], [$size - 10, 50], [1_000_000, 0], [123_456, 3_000_000]] as [$offset, $length]) {
            self::assertSame(substr($bytes, $offset, $length), $source->read($offset, $length), "read($offset, $length)");
        }
        self::assertSame('', $source->read($size, 1));
        self::assertSame('', $source->read($size + 100, 1));
        $this->expectException(\InvalidArgumentException::class);
        $source->read(-1, 1);
    }

    public function test_every_catalogue_type_is_detected_as_from_a_file(): void
    {
        $all = [FileFixtures::docx(), FileFixtures::xlsx(), FileFixtures::pptx(), FileFixtures::zip(), FileFixtures::xlsm(),
            FileFixtures::dotx(), FileFixtures::xlsxDocPropsFirst(), FileFixtures::odt(), FileFixtures::ods(), FileFixtures::csv(),
            FileFixtures::txt(), FileFixtures::mp4(), FileFixtures::m4v(), FileFixtures::quicktime(), FileFixtures::zip64(),
            ImageFixtures::jpeg(10, 10), ImageFixtures::png(4, 4), ImageFixtures::pdf(), substr(FileFixtures::docx(), 0, -10),
            self::docxOf(ObjectSource::WHOLE_MAX + 100_000)];
        foreach ($all as $i => $bytes) {
            $path = $this->tmpFile($bytes);
            foreach ([null, 'a.csv', 'a.txt'] as $name) {
                self::assertSame(
                    TypeSniffer::detect(new FileSource($path), $name),
                    TypeSniffer::detect(self::over($bytes), $name),
                    "fixture $i, name " . var_export($name, true),
                );
            }
        }
    }

    public function test_a_small_object_costs_one_request(): void
    {
        $bucket = new FakeBucket();
        $docx = self::docxOf(2_000_000);
        $source = self::over($docx, $bucket);

        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', TypeSniffer::detect($source, null));
        self::assertSame(1, $bucket->requests);
    }

    public function test_a_large_zip_costs_a_few_ranged_requests(): void
    {
        $docx = self::docxOf(12_000_000);
        $bucket = self::madeUp(strlen($docx), fn (int $offset, int $length): string => substr($docx, $offset, $length));
        $source = new ObjectSource($bucket, self::KEY, strlen($docx));

        self::assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', TypeSniffer::detect($source, null));
        self::assertLessThanOrEqual(6, $bucket->requests);
        self::assertLessThan(9 * 1_048_576, $bucket->bytesSent);
    }

    public function test_memory_stays_bounded_on_a_huge_object(): void
    {
        $size = 1024 * 1_048_576;
        $bucket = self::madeUp($size, fn (int $offset, int $length): string => str_repeat("\0", $length));
        $source = new ObjectSource($bucket, self::KEY, $size);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        TypeSniffer::detect($source, 'huge.bin');

        self::assertLessThan(24 * 1_048_576, memory_get_peak_usage() - $before);
        self::assertGreaterThan(0, $bucket->requests);
    }

    public function test_all_returns_the_whole_object(): void
    {
        $bucket = new FakeBucket();
        $small = random_bytes(100_000);
        $source = self::over($small, $bucket);
        self::assertSame(substr($small, 10, 20), $source->read(10, 20));
        self::assertSame($small, $source->all());
        self::assertSame(1, $bucket->requests, 'the kept copy is returned');
        self::assertSame(substr($small, 10, 20), $source->read(10, 20));
        self::assertSame(2, $bucket->requests, 'after all() the source holds no copy');

        $fresh = self::over($small, $bucket);
        self::assertSame($small, $fresh->all());
        self::assertSame(1, $bucket->requests, 'all() alone is one request');

        $large = random_bytes(ObjectSource::WHOLE_MAX + 1000);
        $source = self::over($large, $bucket);
        self::assertSame(substr($large, 0, 10), $source->read(0, 10));
        self::assertSame(1, $bucket->requests);
        self::assertSame($large, $source->all());
        self::assertSame(2, $bucket->requests, 'one request for the whole object');
        self::assertSame(substr($large, 0, 10), $source->read(0, 10));
        self::assertSame(3, $bucket->requests, 'nothing is kept: neither the whole object nor the spans read before');
    }

    public function test_spans_are_kept_and_reused(): void
    {
        $bucket = new FakeBucket();
        $bytes = random_bytes(ObjectSource::WHOLE_MAX + 2_000_000);
        $source = self::over($bytes, $bucket);

        $source->read(0, 10);
        $source->read(100, 1000);
        self::assertSame(1, $bucket->requests, 'a read inside a kept span costs nothing');
        foreach ([1, 2, 3, 4] as $n) {
            $source->read($n * 1_000_000, 10);
        }
        self::assertSame(5, $bucket->requests);
        $source->read(4 * 1_000_000 + 5, 5);
        self::assertSame(5, $bucket->requests, 'the newest four are kept');
        $source->read(0, 10);
        self::assertSame(6, $bucket->requests, 'the oldest is dropped');
        $source->read(0, ObjectSource::WHOLE_MAX + 1);
        $source->read(0, ObjectSource::WHOLE_MAX + 1);
        self::assertSame(8, $bucket->requests, 'a span above WHOLE_MAX is not kept');
    }

    public function test_an_object_that_vanished_is_a_storage_error(): void
    {
        foreach ([100_000, ObjectSource::WHOLE_MAX + 1000] as $size) {
            $bucket = new FakeBucket();
            $source = self::over(random_bytes($size), $bucket);
            unset($bucket->objects[self::KEY]);
            self::assertChanged(fn () => $source->read(0, 10), "removed, size $size");

            $source = self::over(random_bytes($size), $bucket);
            $bucket->objects[self::KEY]['body'] = random_bytes(10);
            self::assertChanged(fn () => $source->read(0, 100), "replaced by a shorter one, size $size");
        }
        $bucket = new FakeBucket();
        $source = self::over(random_bytes(1000), $bucket);
        unset($bucket->objects[self::KEY]);
        self::assertChanged(fn () => $source->all(), 'all() of a removed object');
    }

    public function test_an_object_replaced_by_the_same_size_is_a_storage_error_with_an_etag(): void
    {
        foreach ([100_000, ObjectSource::WHOLE_MAX + 1000] as $size) {
            $bucket = new FakeBucket();
            $bytes = random_bytes($size);
            self::over($bytes, $bucket);
            $etag = '"' . md5($bytes) . '"';
            $other = random_bytes($size);

            $source = new ObjectSource($bucket, self::KEY, $size, $etag);
            self::assertSame(substr($bytes, 0, 10), $source->read(0, 10), "size $size: read while unchanged");
            $bucket->objects[self::KEY]['body'] = $other;
            if ($size <= ObjectSource::WHOLE_MAX) {
                self::assertSame($bytes, $source->all(), "size $size: the kept copy is the object that was read");
            } else {
                self::assertChanged(fn () => $source->read($size - 10, 10), "size $size: a later ranged read");
                self::assertChanged(fn () => $source->all(), "size $size: all()");
            }

            $source = new ObjectSource($bucket, self::KEY, $size, $etag);
            self::assertChanged(fn () => $source->read(0, 10), "size $size: the first read");
            $source = new ObjectSource($bucket, self::KEY, $size, $etag);
            self::assertChanged(fn () => $source->all(), "size $size: all() without a read");

            $source = new ObjectSource($bucket, self::KEY, $size);
            self::assertSame(substr($other, 0, 10), $source->read(0, 10), "size $size: without an etag the bytes are read as they are");
            self::assertSame($other, $source->all(), "size $size: without an etag all() reads as before");
        }
    }

    public function test_the_etag_is_sent_on_every_get(): void
    {
        $bucket = new FakeBucket();
        $bytes = random_bytes(ObjectSource::WHOLE_MAX + 1000);
        self::over($bytes, $bucket);
        $source = new ObjectSource($bucket, self::KEY, strlen($bytes), '"' . md5($bytes) . '"');
        self::assertSame(substr($bytes, 5, 10), $source->read(5, 10), 'ranged read');
        self::assertSame($bytes, $source->all(), 'all()');
        self::assertSame(2, $bucket->requests);
    }

    private static function assertChanged(\Closure $read, string $message): void
    {
        try {
            $read();
            self::fail("$message: no error");
        } catch (StorageError $e) {
            self::assertSame('changed', $e->s3Code, $message);
        }
    }
}
