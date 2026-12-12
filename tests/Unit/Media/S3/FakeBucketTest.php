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

    protected function bucketName(): string
    {
        return 'fake';
    }

    protected function peerBucket(): ?Bucket
    {
        $peer = new FakeBucket('other');
        $fake = $this->bucket();
        self::assertInstanceOf(FakeBucket::class, $fake);
        $fake->peers['other'] = $peer;
        return $peer;
    }

    protected function storedHeaders(string $key): array
    {
        $fake = $this->bucket();
        self::assertInstanceOf(FakeBucket::class, $fake);
        $o = $fake->objects[$key];
        return ['contentType' => $o['contentType'], 'disposition' => $o['disposition'], 'cacheControl' => $o['cacheControl']];
    }

    public function test_signed_links_are_recorded(): void
    {
        $b = new FakeBucket('priv');

        self::assertSame('https://fake.invalid/priv/incoming/a/b?method=PUT&size=1234&ttl=900', $b->signedPut('incoming/a/b', 1234, 900));
        self::assertSame('https://fake.invalid/priv/files/m_1/a.pdf?method=GET&size=0&ttl=300', $b->signedGet('files/m_1/a.pdf', 300));
        self::assertSame([
            ['method' => 'PUT', 'key' => 'incoming/a/b', 'size' => 1234, 'ttl' => 900],
            ['method' => 'GET', 'key' => 'files/m_1/a.pdf', 'size' => 0, 'ttl' => 300],
        ], $b->signed);
        self::assertSame(0, $b->requests, 'signing a link is no request');
    }

    public function test_copy_honours_fail_on_and_knows_only_its_peers(): void
    {
        $b = new FakeBucket();
        $b->put('a', 'a', 'text/plain');
        $b->failOn = static fn (string $method, string $key): ?StorageError => $method === 'copy' && $key === 'b' ? new StorageError('AccessDenied') : null;

        try {
            $b->copy('fake', 'a', 'b', 1, 'text/plain');
            self::fail('copy should have failed');
        } catch (StorageError $e) {
            self::assertSame('AccessDenied', $e->s3Code);
        }
        self::assertArrayNotHasKey('b', $b->objects);

        try {
            $b->copy('elsewhere', 'a', 'c', 1, 'text/plain');
            self::fail('a bucket that is no peer should have failed');
        } catch (StorageError $e) {
            self::assertSame('NoSuchBucket', $e->s3Code);
        }
    }

    public function test_the_etag_can_be_overridden(): void
    {
        $b = new FakeBucket();
        $b->put('a', 'abc', 'text/plain');
        $b->etagOverride = '"0123456789abcdef0123456789abcdef-2"';

        self::assertSame('"0123456789abcdef0123456789abcdef-2"', $b->head('a')?->etag);
        self::assertSame('"0123456789abcdef0123456789abcdef-2"', $b->get('a')->etag);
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
