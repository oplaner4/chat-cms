<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Media\MediaSink;

/** The MediaSink of S3Store::sink(): hands each file to the closure that copies it or puts it. */
final class S3Sink implements MediaSink
{
    public function __construct(private readonly \Closure $keep, private readonly \Closure $put)
    {
    }

    public function keep(string $name): void
    {
        ($this->keep)($name);
    }

    public function encode(string $name, \Closure $write): int
    {
        ob_start();
        try {
            $ok = $write(null);
        } finally {
            $bytes = (string) ob_get_clean();
        }
        if (!$ok || $bytes === '') {
            return 0;
        }
        ($this->put)($name, $bytes);
        return strlen($bytes);
    }
}
