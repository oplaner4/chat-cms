<?php

declare(strict_types=1);

namespace ChatCms\Media;

final class StringSource implements ByteSource
{
    public function __construct(private readonly string $bytes)
    {
    }

    public function size(): int
    {
        return strlen($this->bytes);
    }

    public function read(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0) {
            throw new \InvalidArgumentException('Offset and length must not be negative');
        }

        return substr($this->bytes, $offset, $length);
    }
}
