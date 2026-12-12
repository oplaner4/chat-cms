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
 * names (CHATCMS_S3_REGION, CHATCMS_S3_BUCKET, CHATCMS_S3_ACCESS_KEY, CHATCMS_S3_SECRET_KEY, CHATCMS_S3_PATH_STYLE).
 * Every key goes under a random `t-<hex>/` prefix, removed after each test.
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
        $b = $this->bucket();
        $keys = [];
        foreach ($b->list($this->prefix) as $info) {
            $keys[] = $info->key;
        }
        $b->delete($keys);
    }

    private static function config(): StorageConfig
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
