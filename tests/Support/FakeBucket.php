<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\Fetched;
use ChatCms\Media\S3\ObjectInfo;
use ChatCms\Media\S3\StorageError;

/**
 * A bucket in memory, answering as S3 does (tests/Support/BucketContract.php holds it to the same behaviour as the
 * real client). `$objects` shows what was written, `$requests` counts the calls (delete: one per 1000 keys), and
 * `$failOn` (called with the method name and the key, or the prefix for list) makes a call fail by returning a
 * StorageError. A put calls its `$onProgress` once. `copy` reads from this bucket and from `$peers`; signing a link is
 * no request, only recorded in `$signed` (a GET with size 0). The ETag is the quoted MD5 of the body unless
 * `$etagOverride` is set. `$bytesSent` counts the body bytes `get` handed out.
 */
final class FakeBucket implements Bucket
{
    /** @var array<string, array{body: string, contentType: string, disposition: ?string, cacheControl: string, modified: int}> */
    public array $objects = [];
    public int $requests = 0;
    public ?\Closure $failOn = null;
    /** @var array<string, FakeBucket> name => the other buckets `copy` may read from */
    public array $peers = [];
    /** @var list<array{method: string, key: string, size: int, ttl: int}> */
    public array $signed = [];
    public ?string $etagOverride = null;
    public int $bytesSent = 0;

    public function __construct(private readonly string $name = 'fake')
    {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string $disposition = null, ?string $ifMatch = null): void
    {
        $this->request('copy', $key);
        $from = $fromBucket === $this->name ? $this : ($this->peers[$fromBucket] ?? null);
        if ($from === null) {
            throw new StorageError('NoSuchBucket');
        }
        if (!isset($from->objects[$fromKey])) {
            throw new StorageError('NoSuchKey');
        }
        if ($ifMatch !== null && !self::matches($ifMatch, $from->info($fromKey)->etag)) {
            throw new StorageError('changed');   // S3 answers 412
        }
        $body = $from->objects[$fromKey]['body'];
        $this->objects[$key] = [
            'body' => $body,
            'contentType' => $contentType,
            'disposition' => $disposition,
            'cacheControl' => self::CACHE_CONTROL,
            'modified' => time(),
        ];
        if (strlen($body) !== $size) {
            throw new StorageError('copy_failed');
        }
    }

    public function signedGet(string $key, int $ttl): string
    {
        return $this->sign('GET', $key, 0, $ttl);
    }

    public function signedPut(string $key, int $size, int $ttl): string
    {
        return $this->sign('PUT', $key, $size, $ttl);
    }

    private function sign(string $method, string $key, int $size, int $ttl): string
    {
        $this->signed[] = ['method' => $method, 'key' => $key, 'size' => $size, 'ttl' => $ttl];
        return "https://fake.invalid/{$this->name}/$key?method=$method&size=$size&ttl=$ttl";
    }

    public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void
    {
        $this->request('put', $key);
        if (is_resource($body)) {
            if (!stream_get_meta_data($body)['seekable']) {
                throw new \InvalidArgumentException('FakeBucket: the body stream must be seekable');
            }
            rewind($body);
            $body = (string) stream_get_contents($body);
        }
        if (!is_string($body)) {
            throw new \InvalidArgumentException('FakeBucket: the body must be a string or a stream resource');
        }
        $this->objects[$key] = [
            'body' => $body,
            'contentType' => $contentType,
            'disposition' => $disposition,
            'cacheControl' => self::CACHE_CONTROL,
            'modified' => time(),
        ];
        if ($onProgress !== null) {
            $onProgress();
        }
    }

    public function head(string $key): ?ObjectInfo
    {
        $this->request('head', $key);
        return isset($this->objects[$key]) ? $this->info($key) : null;
    }

    public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
    {
        $this->request('get', $key);
        if (!isset($this->objects[$key])) {
            return new Fetched(404);
        }
        $info = $this->info($key);
        if ($ifMatch !== null && !self::matches($ifMatch, $info->etag)) {
            return new Fetched(412);
        }
        $notModified = $ifNoneMatch !== null
            ? self::matches($ifNoneMatch, $info->etag)
            : $ifModifiedSince !== null && $info->modified <= $ifModifiedSince;
        if ($notModified) {
            return new Fetched(304, etag: $info->etag, modified: $info->modified);
        }
        $body = $this->objects[$key]['body'];
        $slice = $range === null ? null : self::slice($range, strlen($body));
        if ($slice === false) {
            return new Fetched(416);
        }
        if ($slice === null) {
            return new Fetched(200, strlen($body), null, $info->etag, $info->modified, $this->chunks($body));
        }
        [$start, $end] = $slice;
        $part = substr($body, $start, $end - $start + 1);
        return new Fetched(206, strlen($part), "bytes $start-$end/" . strlen($body), $info->etag, $info->modified, $this->chunks($part));
    }

    public function list(string $prefix): iterable
    {
        $this->request('list', $prefix);
        $keys = array_keys($this->objects);
        sort($keys, SORT_STRING);
        foreach ($keys as $key) {
            if (str_starts_with($key, $prefix)) {
                yield $this->info($key);
            }
        }
    }

    public function delete(array $keys): void
    {
        foreach (array_chunk($keys, 1000) as $batch) {
            $this->requests++;
            foreach ($batch as $key) {
                $this->fail('delete', $key);
            }
            foreach ($batch as $key) {
                unset($this->objects[$key]);
            }
        }
    }

    private function request(string $method, string $key): void
    {
        $this->requests++;
        $this->fail($method, $key);
    }

    private function fail(string $method, string $key): void
    {
        $error = $this->failOn === null ? null : ($this->failOn)($method, $key);
        if ($error instanceof StorageError) {
            throw $error;
        }
    }

    private function info(string $key): ObjectInfo
    {
        $o = $this->objects[$key];
        return new ObjectInfo($key, strlen($o['body']), $o['modified'], $this->etagOverride ?? '"' . md5($o['body']) . '"');
    }

    private static function matches(string $condition, string $etag): bool
    {
        foreach (explode(',', $condition) as $tag) {
            $tag = trim($tag);
            if ($tag === '*' || $tag === $etag) {
                return true;
            }
        }
        return false;
    }

    /** @return array{int, int}|false|null first and last byte; false: unsatisfiable (416); null: no usable range (200) */
    private static function slice(string $range, int $size): array|false|null
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/D', $range, $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            $suffix = (int) $m[2];
            return $suffix === 0 || $size === 0 ? false : [max(0, $size - $suffix), $size - 1];
        }
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($m[2] !== '' && (int) $m[2] < $start) {
            return null;
        }
        return $start >= $size ? false : [$start, $end];
    }

    /** @return \Generator<string> */
    private function chunks(string $body): \Generator
    {
        for ($at = 0; $at < strlen($body); $at += 65536) {
            $chunk = substr($body, $at, 65536);
            $this->bytesSent += strlen($chunk);
            yield $chunk;
        }
    }
}
