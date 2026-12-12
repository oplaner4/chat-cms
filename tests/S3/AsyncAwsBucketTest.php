<?php

declare(strict_types=1);

namespace ChatCms\Tests\S3;

use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Tests\Support\BucketContract;
use PHPUnit\Framework\TestCase;

/**
 * AsyncAwsBucket against a real S3 server: RustFS started by scripts/test-s3, or the service CHATCMS_S3_ENDPOINT
 * names (CHATCMS_S3_REGION, CHATCMS_S3_BUCKET, CHATCMS_S3_ACCESS_KEY, CHATCMS_S3_SECRET_KEY, CHATCMS_S3_PATH_STYLE,
 * and CHATCMS_S3_PRIVATE_BUCKET for a second bucket). Every key goes under a random `t-<hex>/` prefix, removed from both
 * buckets after each test. The signed links are fetched with PHP's curl, as a browser would.
 */
final class AsyncAwsBucketTest extends TestCase
{
    use BucketContract;

    private string $prefix = '';

    protected function setUp(): void
    {
        if ((string) getenv('CHATCMS_S3_ENDPOINT') === '') {
            self::markTestSkipped('CHATCMS_S3_ENDPOINT is not set (run scripts/test-s3)');
        }
        $this->prefix = 't-' . bin2hex(random_bytes(6)) . '/';
    }

    protected function tearDown(): void
    {
        if ($this->prefix === '') {
            return;
        }
        foreach (array_filter([$this->bucket(), $this->peerBucket()]) as $b) {
            $keys = [];
            foreach ($b->list($this->prefix) as $info) {
                $keys[] = $info->key;
            }
            $b->delete($keys);
        }
    }

    public static function config(): StorageConfig
    {
        return new StorageConfig(
            's3',
            (string) getenv('CHATCMS_S3_ENDPOINT'),
            (string) (getenv('CHATCMS_S3_REGION') ?: 'us-east-1'),
            (string) (getenv('CHATCMS_S3_BUCKET') ?: 'chatcms-test'),
            (string) getenv('CHATCMS_S3_ACCESS_KEY'),
            (string) getenv('CHATCMS_S3_SECRET_KEY'),
            pathStyle: filter_var(getenv('CHATCMS_S3_PATH_STYLE'), FILTER_VALIDATE_BOOL),
        );
    }

    protected function bucket(?\Closure $clock = null): Bucket
    {
        return new AsyncAwsBucket(self::config(), null, $clock);
    }

    protected function keyPrefix(): string
    {
        return $this->prefix;
    }

    protected function bucketName(): string
    {
        return self::config()->bucket;
    }

    protected function peerBucket(): ?Bucket
    {
        $private = (string) getenv('CHATCMS_S3_PRIVATE_BUCKET');
        return $private === '' ? null : new AsyncAwsBucket(self::config(), null, null, $private);
    }

    protected function storedHeaders(string $key): array
    {
        [$status, $headers] = self::fetch('GET', $this->bucket()->signedGet($key, 300));
        self::assertSame(200, $status);
        return [
            'contentType' => $headers['content-type'] ?? null,
            'disposition' => $headers['content-disposition'] ?? null,
            'cacheControl' => $headers['cache-control'] ?? null,
        ];
    }

    /**
     * One request with PHP's curl, as a browser sends it.
     *
     * @param list<string> $headers
     * @return array{int, array<string, string>, string} the status, the answer's headers (lower-case names), the body
     */
    private static function fetch(string $method, string $url, ?string $body = null, array $headers = []): array
    {
        $answer = [];
        $ch = curl_init($url);
        self::assertNotFalse($ch);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$answer): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $answer[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        self::assertIsString($out, curl_error($ch));
        return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer, $out];
    }

    public function test_a_signed_put_takes_exactly_the_signed_size_and_type(): void
    {
        $key = $this->k('incoming/up');
        $bytes = random_bytes(1000);
        $url = $this->bucket()->signedPut($key, 1000, 900);
        self::assertStringNotContainsString(self::config()->secretKey, $url);
        $octets = ['Content-Type: application/octet-stream'];

        self::assertSame(403, self::fetch('PUT', $url, $bytes . 'x', $octets)[0], 'one byte more');
        self::assertSame(403, self::fetch('PUT', $url, substr($bytes, 1), $octets)[0], 'one byte less');
        self::assertSame(403, self::fetch('PUT', $url, $bytes, ['Content-Type: text/html'])[0], 'another type');
        self::assertNull($this->bucket()->head($key));

        self::assertSame(200, self::fetch('PUT', $url, $bytes, $octets)[0]);
        self::assertSame(1000, $this->bucket()->head($key)?->size);
        self::assertTrue(self::body($this->bucket()->get($key)) === $bytes, 'the stored bytes differ');
    }

    public function test_the_etag_of_a_signed_put_is_its_md5(): void
    {
        $key = $this->k('incoming/md5');
        $bytes = random_bytes(4096);

        [$status, $headers] = self::fetch('PUT', $this->bucket()->signedPut($key, 4096, 900), $bytes, ['Content-Type: application/octet-stream']);

        self::assertSame(200, $status);
        self::assertSame('"' . md5($bytes) . '"', $headers['etag'] ?? null);
        self::assertSame('"' . md5($bytes) . '"', $this->bucket()->head($key)?->etag);
    }

    public function test_a_signed_get_returns_the_object(): void
    {
        $key = $this->k('files/m_1/a b+č.pdf');
        $this->bucket()->put($key, 'signed get', 'application/pdf', 'attachment; filename="a.pdf"');

        $url = $this->bucket()->signedGet($key, 300);
        [$status, $headers, $body] = self::fetch('GET', $url);

        self::assertSame(200, $status);
        self::assertSame('signed get', $body);
        self::assertSame('application/pdf', $headers['content-type'] ?? null);
        self::assertStringNotContainsString(self::config()->secretKey, $url);
        self::assertMatchesRegularExpression('/[?&]X-Amz-Expires=(299|300)(&|$)/', $url);
        self::assertSame(403, self::fetch('GET', (string) preg_replace('/X-Amz-Signature=[0-9a-f]+/', 'X-Amz-Signature=' . str_repeat('0', 64), $url))[0]);
    }

    public function test_copy_keeps_the_bytes_and_sets_the_headers(): void
    {
        $bytes = random_bytes(100_000);
        $this->bucket()->put($this->k('incoming/c'), $bytes, 'application/octet-stream');

        $this->bucket()->copy($this->bucket()->name(), $this->k('incoming/c'), $this->k('files/m_2/c.zip'), 100_000, 'application/zip', 'attachment; filename="c.zip"');

        [$status, $headers, $body] = self::fetch('GET', $this->bucket()->signedGet($this->k('files/m_2/c.zip'), 300));
        self::assertSame(200, $status);
        self::assertTrue($body === $bytes, 'the copied bytes differ');
        self::assertSame('application/zip', $headers['content-type'] ?? null);
        self::assertSame('attachment; filename="c.zip"', $headers['content-disposition'] ?? null);
        self::assertSame(Bucket::CACHE_CONTROL, $headers['cache-control'] ?? null);
    }

    public function test_large_put_reports_progress_and_bounded_memory(): void
    {
        $size = 200 * 1024 * 1024;
        $path = (string) tempnam(sys_get_temp_dir(), 'bucket');
        try {
            $fh = fopen($path, 'w+b');
            self::assertIsResource($fh);
            ftruncate($fh, $size);   // sparse: no disk used, read as zeros
            rewind($fh);

            $now = 0;
            $b = $this->bucket(static function () use (&$now): int {
                return $now += 31;
            });
            $calls = 0;
            gc_collect_cycles();
            memory_reset_peak_usage();
            $before = memory_get_peak_usage();
            $b->put($this->k('large.bin'), $fh, 'application/octet-stream', null, static function () use (&$calls): void {
                $calls++;
            });
            $growth = memory_get_peak_usage() - $before;
            fclose($fh);

            self::assertSame($size, $b->head($this->k('large.bin'))?->size);
            self::assertLessThan(16 * 1024 * 1024, $growth, "peak memory grew by $growth bytes");
            self::assertGreaterThan(0, $calls, 'the progress hook was never reached');
        } finally {
            @unlink($path);
        }
    }
}
