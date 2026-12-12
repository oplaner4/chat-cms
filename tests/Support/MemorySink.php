<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\Media\MediaSink;

/** Collects what a processed upload writes: the names it keeps and the new files' bytes. */
final class MemorySink implements MediaSink
{
    /** @var list<string> */
    public array $kept = [];

    /** @var array<string,string> name => bytes */
    public array $files = [];

    public function keep(string $name): void
    {
        $this->kept[] = $name;
    }

    public function encode(string $name, \Closure $write): int
    {
        ob_start();
        try {
            $ok = $write(null);
        } finally {
            $bytes = (string) ob_get_clean();
        }
        if (!$ok) {
            return 0;
        }
        $this->files[$name] = $bytes;
        return strlen($bytes);
    }
}
