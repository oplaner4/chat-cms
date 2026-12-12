<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** A received upload, already on disk: where it is, the name it came with, its size and both hashes. */
final readonly class IncomingFile
{
    public function __construct(
        public string $path,
        public ?string $name,
        public int $size,
        public string $sha256,
        public string $md5,
    ) {
    }
}
