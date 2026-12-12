<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

/** One object of a bucket: its key, size in bytes, last change (unix time) and ETag (with its quotes). */
final readonly class ObjectInfo
{
    public function __construct(
        public string $key,
        public int $size,
        public int $modified,
        public string $etag,
    ) {
    }
}
