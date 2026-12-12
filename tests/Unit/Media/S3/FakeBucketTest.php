<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Media\S3;

use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\StorageError;
use ChatCms\Tests\Support\BucketContract;
use ChatCms\Tests\Support\FakeBucket;
use PHPUnit\Framework\TestCase;

final class FakeBucketTest extends TestCase
{
    use BucketContract;

    private ?FakeBucket $fake = null;

    protected function bucket(): Bucket
    {
        return $this->fake ??= new FakeBucket();
    }

    public function test_keeps_the_headers_and_counts_requests(): void
    {
        $b = new FakeBucket();
        $b->put('media/m_1/a.pdf', 'pdf', 'application/pdf', 'attachment');
        $b->put('media/m_1/b.jpg', 'jpg', 'image/jpeg');

        self::assertSame('application/pdf', $b->objects['media/m_1/a.pdf']['contentType']);
        self::assertSame('attachment', $b->objects['media/m_1/a.pdf']['disposition']);
        self::assertNull($b->objects['media/m_1/b.jpg']['disposition']);
        self::assertSame('public, max-age=31536000, immutable', $b->objects['media/m_1/b.jpg']['cacheControl']);
        self::assertSame('jpg', $b->objects['media/m_1/b.jpg']['body']);

        $b->head('media/m_1/a.pdf');
        self::assertSame(3, $b->requests);
    }

    public function test_fails_where_asked(): void
    {
        $b = new FakeBucket();
        $b->put('a', 'a', 'text/plain');
        $seen = [];
        $b->failOn = static function (string $method, string $key) use (&$seen): ?StorageError {
            $seen[] = "$method $key";
            return $method === 'get' ? new StorageError('AccessDenied') : null;
        };

        self::assertNotNull($b->head('a'));
        try {
            $b->get('a');
            self::fail('get should have failed');
        } catch (StorageError $e) {
            self::assertSame('AccessDenied', $e->s3Code);
            self::assertSame('S3: AccessDenied', $e->getMessage());
        }
        self::assertSame(['head a', 'get a'], $seen);
    }

    public function test_put_reports_progress_once_and_needs_a_seekable_stream(): void
    {
        $b = new FakeBucket();
        $calls = 0;
        $b->put('a', 'a', 'text/plain', null, static function () use (&$calls): void {
            $calls++;
        });
        self::assertSame(1, $calls);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        try {
            $b->put('b', $pair[0], 'text/plain');
            self::fail('a socket should have been refused');
        } catch (\InvalidArgumentException) {
            self::assertArrayNotHasKey('b', $b->objects);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
