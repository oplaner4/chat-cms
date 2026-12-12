<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

/**
 * The S3 operations chat-cms uses, on whole keys of one bucket. Every method throws `StorageError` for anything but
 * the answers it describes (auth, a missing bucket, the network, a server error); `list()` throws while it is iterated.
 */
interface Bucket
{
    /** The cache header every object is written with: its key never changes content. */
    public const string CACHE_CONTROL = 'public, max-age=31536000, immutable';

    /**
     * Writes an object with `Cache-Control: CACHE_CONTROL`. `$body` is a string or a readable, seekable stream
     * resource. `$onProgress` is called with no arguments at most once every 30 seconds while bytes go out.
     */
    public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void;

    /**
     * The object's size, time and ETag, or null when it does not exist. A missing bucket reads as null too (a HEAD
     * answer has no body to tell the two apart): whether the bucket exists is checked with `list()`.
     */
    public function head(string $key): ?ObjectInfo;

    /**
     * Reads an object, or the `bytes=` range of it, under the given conditions (`$ifModifiedSince` unix time).
     * The body arrives while `Fetched::$chunks` is iterated, which can still throw `StorageError('network')`; read
     * the chunks before the next call on the same bucket.
     */
    public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched;

    /** @return iterable<ObjectInfo> every object whose key starts with `$prefix`, over all pages */
    public function list(string $prefix): iterable;

    /** @param list<string> $keys removed in calls of at most 1000; missing keys are fine */
    public function delete(array $keys): void;

    /** The bucket's name, as a copy into another bucket names its source. */
    public function name(): string;

    /**
     * Copies an object of `$fromBucket` (this one or another the keys may read) to `$key` in this bucket, inside S3,
     * with the given type and disposition and `CACHE_CONTROL` in place of the source's headers. The copy must then
     * have `$size` bytes, else `StorageError('copy_failed')`; a missing source is `StorageError('NoSuchKey')`. Given
     * `$ifMatch` (an ETag, with its quotes), the copy is made only while the source has it (`CopySourceIfMatch`), else
     * `StorageError('changed')` and nothing is written.
     */
    public function copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string $disposition = null, ?string $ifMatch = null): void;

    /** A link that reads the object for `$ttl` seconds, with the headers it was stored with. No request is sent. */
    public function signedGet(string $key, int $ttl): string;

    /**
     * A link that writes the object for `$ttl` seconds, only with exactly `$size` bytes and
     * `Content-Type: application/octet-stream` (both are signed). No request is sent.
     */
    public function signedPut(string $key, int $size, int $ttl): string;
}
