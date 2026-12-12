<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** Where the files of one processed upload go. */
interface MediaSink
{
    /** The upload itself becomes the stored file `$name`, unchanged. */
    public function keep(string $name): void;

    /**
     * A new file `$name`. `$write` is called once with a path to write to, or with null to write to the output
     * buffer; it returns false when the encoder failed. Returns the file's size in bytes: 0 when nothing was written.
     * @param \Closure(?string): bool $write
     */
    public function encode(string $name, \Closure $write): int;
}
