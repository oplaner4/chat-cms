<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** Writes the files of one processed upload into a staging folder; the upload is renamed into it when kept. */
final class StagingSink implements MediaSink
{
    /** @var list<string> paths of the files encode() wrote */
    private array $written = [];

    public function __construct(private readonly string $dir, private readonly string $incomingPath)
    {
    }

    public function keep(string $name): void
    {
        if (!@rename($this->incomingPath, "$this->dir/$name")) {
            throw new \RuntimeException('Could not store a media file');
        }
    }

    public function encode(string $name, \Closure $write): int
    {
        $this->written[] = $file = "$this->dir/$name";
        $ok = $write($file);
        clearstatcache(true, $file);
        return $ok && is_file($file) ? (int) filesize($file) : 0;
    }

    /** Removes the files encode() wrote (processing failed after some were written). */
    public function discard(): void
    {
        foreach ($this->written as $f) {
            @unlink($f);
        }
        $this->written = [];
    }
}
