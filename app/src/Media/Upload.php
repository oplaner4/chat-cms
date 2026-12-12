<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** A received file, wherever it lies. */
interface Upload
{
    /** The name it came with, null when none was sent. */
    public function name(): ?string;

    public function size(): int;

    /** Null when the bytes never passed through PHP. */
    public function sha256(): ?string;

    public function md5(): string;

    /** For the content check: parts only. */
    public function source(): ByteSource;

    /**
     * getimagesize()'s answer for the file, false when it has none.
     * @return array<int|string,mixed>|false
     */
    public function imageInfo(): array|false;

    /** The whole file. Called once, and only after the image memory rule passed. */
    public function bytes(): string;
}
