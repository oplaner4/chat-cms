<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\Fetched;
use ChatCms\Media\S3\ObjectInfo;

/**
 * The behaviour every `Bucket` keeps, so FakeBucket and AsyncAwsBucket (against a real S3 server) are held to the
 * same answers. A test case using it gives `bucket()`, and may put every key under a prefix of its own (`keyPrefix()`).
 */
trait BucketContract
{
    abstract protected function bucket(): Bucket;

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
}
