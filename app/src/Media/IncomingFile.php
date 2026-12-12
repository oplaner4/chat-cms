<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** A received upload, already on disk: where it is, the name it came with, its size and both hashes. */
final readonly class IncomingFile implements Upload
{
    public function __construct(
        public string $path,
        public ?string $name,
        public int $size,
        public string $sha256,
        public string $md5,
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
        return new FileSource($this->path);
    }

    public function imageInfo(): array|false
    {
        return @getimagesize($this->path);
    }

    public function bytes(): string
    {
        return (string) file_get_contents($this->path);
    }
}
