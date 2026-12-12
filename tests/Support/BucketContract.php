<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\Fetched;
use ChatCms\Media\S3\ObjectInfo;
use ChatCms\Media\S3\StorageError;

/**
 * The behaviour every `Bucket` keeps, so FakeBucket and AsyncAwsBucket (against a real S3 server) are held to the
 * same answers. A test case using it gives `bucket()`, its name, a second bucket it may copy from (or null: those tests
 * are skipped), the headers a stored object answers with, and may put every key under a prefix of its own
 * (`keyPrefix()`).
 */
trait BucketContract
{
    abstract protected function bucket(): Bucket;

    abstract protected function bucketName(): string;

    /** A second bucket `bucket()` may copy from, or null when there is none. */
    abstract protected function peerBucket(): ?Bucket;

    /** @return array{contentType: ?string, disposition: ?string, cacheControl: ?string} what the stored object answers */
    abstract protected function storedHeaders(string $key): array;

    protected function keyPrefix(): string
    {
        return '';
    }

    private function k(string $name): string
    {
        return $this->keyPrefix() . $name;
    }

    private static function body(Fetched $f): string
    {
        $out = '';
        foreach ($f->chunks as $chunk) {
            $out .= $chunk;
        }
        return $out;
    }

    public function test_put_head_get(): void
    {
        $b = $this->bucket();
        $b->put($this->k('k'), '0123456789', 'text/plain');

        $info = $b->head($this->k('k'));
        self::assertInstanceOf(ObjectInfo::class, $info);
        self::assertSame($this->k('k'), $info->key);
        self::assertSame(10, $info->size);
        self::assertSame('"' . md5('0123456789') . '"', $info->etag);
        self::assertEqualsWithDelta(time(), $info->modified, 300);

        $f = $b->get($this->k('k'));
        self::assertSame(200, $f->status);
        self::assertSame(10, $f->length);
        self::assertSame('0123456789', self::body($f));
        self::assertSame($info->etag, $f->etag);
        self::assertSame($info->modified, $f->modified);
    }

    public function test_put_from_a_file_resource(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'bucket');
        try {
            $bytes = random_bytes(3 * 1024 * 1024);
            file_put_contents($path, $bytes);
            $fh = fopen($path, 'rb');
            self::assertIsResource($fh);
            $this->bucket()->put($this->k('file.bin'), $fh, 'application/octet-stream');
            fclose($fh);

            $f = $this->bucket()->get($this->k('file.bin'));
            self::assertSame(200, $f->status);
            self::assertSame(strlen($bytes), $f->length);
            self::assertTrue(self::body($f) === $bytes, 'the stored bytes differ from the file');
        } finally {
            @unlink($path);
        }
    }

    public function test_ranges(): void
    {
        $b = $this->bucket();
        $b->put($this->k('k'), '0123456789', 'text/plain');

        $f = $b->get($this->k('k'), 'bytes=2-5');
        self::assertSame(206, $f->status);
        self::assertSame('2345', self::body($f));
        self::assertSame('bytes 2-5/10', $f->contentRange);
        self::assertSame(4, $f->length);

        self::assertSame('56789', self::body($b->get($this->k('k'), 'bytes=5-')));
        self::assertSame('789', self::body($b->get($this->k('k'), 'bytes=-3')));

        $f = $b->get($this->k('k'), 'bytes=2-99');
        self::assertSame(206, $f->status);
        self::assertSame('bytes 2-9/10', $f->contentRange);
        self::assertSame('23456789', self::body($f));

        self::assertSame(416, $b->get($this->k('k'), 'bytes=50-60')->status);
    }

    public function test_conditions(): void
    {
        $b = $this->bucket();
        $b->put($this->k('k'), '0123456789', 'text/plain');
        $etag = '"' . md5('0123456789') . '"';

        $f = $b->get($this->k('k'), ifNoneMatch: $etag);
        self::assertSame(304, $f->status);
        self::assertSame($etag, $f->etag);
        self::assertSame('', self::body($f));

        self::assertSame(304, $b->get($this->k('k'), ifModifiedSince: time() + 86400)->status);
        $f = $b->get($this->k('k'), ifModifiedSince: time() - 86400);
        self::assertSame(200, $f->status);
        self::assertSame('0123456789', self::body($f));

        $f = $b->get($this->k('k'), 'bytes=2-5', ifMatch: $etag);
        self::assertSame(206, $f->status);
        self::assertSame('2345', self::body($f));

        self::assertSame(412, $b->get($this->k('k'), ifMatch: '"nope"')->status);
    }

    public function test_missing(): void
    {
        $b = $this->bucket();
        self::assertNull($b->head($this->k('nope')));
        self::assertSame(404, $b->get($this->k('nope'))->status);
        $b->delete([$this->k('nope')]);
        self::assertNull($b->head($this->k('nope')));
    }

    public function test_list_and_delete(): void
    {
        $b = $this->bucket();
        for ($i = 1; $i <= 5; $i++) {
            $b->put($this->k("p/$i.txt"), str_repeat('x', $i), 'text/plain');
        }
        $b->put($this->k('q/other.txt'), 'other', 'text/plain');

        $sizes = [];
        foreach ($b->list($this->k('p/')) as $info) {
            self::assertInstanceOf(ObjectInfo::class, $info);
            $sizes[$info->key] = $info->size;
        }
        ksort($sizes);
        $expected = [];
        for ($i = 1; $i <= 5; $i++) {
            $expected[$this->k("p/$i.txt")] = $i;
        }
        self::assertSame($expected, $sizes);

        $b->delete([$this->k('p/1.txt'), $this->k('p/2.txt'), $this->k('p/3.txt')]);
        $left = [];
        foreach ($b->list($this->k('p/')) as $info) {
            $left[] = $info->key;
        }
        sort($left);
        self::assertSame([$this->k('p/4.txt'), $this->k('p/5.txt')], $left);
        self::assertNotNull($b->head($this->k('q/other.txt')));
    }

    public function test_awkward_keys(): void
    {
        $b = $this->bucket();
        $key = $this->k('media/m_000000000001/a b+č (1).txt');
        $b->put($key, 'awkward', 'text/plain; charset=utf-8', 'attachment; filename="a.txt"');

        self::assertSame(7, $b->head($key)?->size);
        self::assertSame('awkward', self::body($b->get($key)));
        $keys = [];
        foreach ($b->list($this->k('media/')) as $info) {
            $keys[] = $info->key;
        }
        self::assertSame([$key], $keys);

        $b->delete([$key]);
        self::assertNull($b->head($key));
    }

    public function test_name(): void
    {
        self::assertSame($this->bucketName(), $this->bucket()->name());
    }

    public function test_copy_replaces_type_and_disposition(): void
    {
        $b = $this->bucket();
        $b->put($this->k('src'), 'hello copy', 'application/octet-stream', 'attachment');

        $b->copy($b->name(), $this->k('src'), $this->k('dst.pdf'), 10, 'application/pdf', 'attachment; filename="a.pdf"');
        $b->copy($b->name(), $this->k('src'), $this->k('dst.jpg'), 10, 'image/jpeg');

        self::assertSame('hello copy', self::body($b->get($this->k('dst.pdf'))));
        self::assertSame(10, $b->head($this->k('dst.jpg'))?->size);
        self::assertSame(
            ['contentType' => 'application/pdf', 'disposition' => 'attachment; filename="a.pdf"', 'cacheControl' => Bucket::CACHE_CONTROL],
            $this->storedHeaders($this->k('dst.pdf')),
        );
        self::assertSame(
            ['contentType' => 'image/jpeg', 'disposition' => null, 'cacheControl' => Bucket::CACHE_CONTROL],
            $this->storedHeaders($this->k('dst.jpg')),
        );
        self::assertSame('application/octet-stream', $this->storedHeaders($this->k('src'))['contentType']);
    }

    public function test_copy_of_a_missing_object_fails(): void
    {
        try {
            $this->bucket()->copy($this->bucket()->name(), $this->k('nope'), $this->k('dst'), 1, 'text/plain');
            self::fail('the copy of a missing object should have failed');
        } catch (StorageError $e) {
            self::assertSame('NoSuchKey', $e->s3Code);
        }
        self::assertNull($this->bucket()->head($this->k('dst')));
    }

    public function test_copy_of_another_size_fails(): void
    {
        $b = $this->bucket();
        $b->put($this->k('src'), 'hello', 'text/plain');
        try {
            $b->copy($b->name(), $this->k('src'), $this->k('dst'), 6, 'text/plain');
            self::fail('a copy that does not have the announced size should have failed');
        } catch (StorageError $e) {
            self::assertSame('copy_failed', $e->s3Code);
        }
    }

    public function test_copy_only_while_the_source_has_the_etag(): void
    {
        $b = $this->bucket();
        $b->put($this->k('src'), 'first', 'application/octet-stream');
        $checked = (string) $b->head($this->k('src'))?->etag;
        $b->put($this->k('src'), 'other', 'application/octet-stream');   // the same size, other bytes
        try {
            $b->copy($b->name(), $this->k('src'), $this->k('dst'), 5, 'text/plain', null, $checked);
            self::fail('a copy of a source that changed should have failed');
        } catch (StorageError $e) {
            self::assertSame('changed', $e->s3Code);
        }
        self::assertNull($b->head($this->k('dst')));

        $b->copy($b->name(), $this->k('src'), $this->k('dst'), 5, 'text/plain', null, (string) $b->head($this->k('src'))?->etag);
        self::assertSame('other', self::body($b->get($this->k('dst'))));
    }

    public function test_copy_from_another_bucket(): void
    {
        $peer = $this->peerBucket();
        if ($peer === null) {
            self::markTestSkipped('no second bucket to copy from (CHATCMS_S3_PRIVATE_BUCKET)');
        }
        self::assertNotSame($this->bucket()->name(), $peer->name());
        $peer->put($this->k('incoming/x'), 'from the peer', 'application/octet-stream');

        $this->bucket()->copy($peer->name(), $this->k('incoming/x'), $this->k('media/x.txt'), 13, 'text/plain; charset=utf-8');

        self::assertSame('from the peer', self::body($this->bucket()->get($this->k('media/x.txt'))));
        self::assertSame('text/plain; charset=utf-8', $this->storedHeaders($this->k('media/x.txt'))['contentType']);
        self::assertNotNull($peer->head($this->k('incoming/x')), 'a copy leaves its source');
    }
}
