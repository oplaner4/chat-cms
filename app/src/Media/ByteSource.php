<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** Random access to the bytes of a file or a string, without holding more than the requested range. */
interface ByteSource
{
    public function size(): int;

    /**
     * At most $length bytes from $offset: fewer at the end, '' past it.
     *
     * @throws \InvalidArgumentException on a negative offset or length
     */
    public function read(int $offset, int $length): string;
}
