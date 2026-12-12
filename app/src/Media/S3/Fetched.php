<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

/**
 * The answer to one `Bucket::get()`. `$status` is 200, 206 (a range), 304 (a condition says the copy is current),
 * 404 (no such object), 412 (If-Match failed) or 416 (the range is outside the object); `$chunks` yields the body's
 * strings for 200 and 206 and nothing otherwise. `$length` is the length of the body sent, `$contentRange` the
 * `Content-Range` of a 206, `$modified` unix time. The chunks are read from the network as they are iterated:
 * iterating can throw `StorageError('network')`, and they are to be read before the next call on the same bucket.
 */
final readonly class Fetched
{
    /** @param iterable<string> $chunks */
    public function __construct(
        public int $status,
        public ?int $length = null,
        public ?string $contentRange = null,
        public ?string $etag = null,
        public ?int $modified = null,
        public iterable $chunks = [],
    ) {
    }
}
