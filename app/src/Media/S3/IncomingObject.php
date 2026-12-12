<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Media\ByteSource;
use ChatCms\Media\TypeSniffer;
use ChatCms\Media\Upload;

/**
 * A direct upload, as it lies under `incoming/`: its key, the name it came with, its size, its hashes (`sha256` only
 * when the bytes were read to get the MD5) and the ETag the HEAD gave, with its quotes. Every read, and the copy that
 * keeps it, carries that ETag, so other bytes put through the same link after the HEAD are never taken for it.
 */
final readonly class IncomingObject implements Upload
{
    public function __construct(
        public string $key,
        public ?string $name,
        public int $size,
        public ?string $sha256,
        public string $md5,
        public string $etag,
        private ObjectSource $source,
    ) {
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function size(): int
    {
        return $this->size;
    }

    public function sha256(): ?string
    {
        return $this->sha256;
    }

    public function md5(): string
    {
        return $this->md5;
    }

    public function source(): ByteSource
    {
        return $this->source;
    }

    /** From the opening bytes the type check already read: a header that lies beyond them is no image header. */
    public function imageInfo(): array|false
    {
        return @getimagesizefromstring($this->source->read(0, TypeSniffer::FINFO_BYTES));
    }

    public function bytes(): string
    {
        return $this->source->all();
    }
}
