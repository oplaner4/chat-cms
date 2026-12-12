<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use Psr\Http\Message\StreamInterface;

/**
 * A response body read from the chunks of a bucket answer as the emitter asks for them, never held whole in memory.
 * Read-only and not seekable (like RangeStream: the emitter would seek to the Content-Range start in a body that is
 * already the range). An error of the chunks is passed on to the reader.
 */
final class ChunkStream implements StreamInterface
{
    private \Generator $chunks;
    private string $buffer = '';
    private int $position = 0;
    private bool $closed = false;

    /** @param iterable<string> $chunks */
    public function __construct(iterable $chunks, private readonly ?int $size)
    {
        $this->chunks = (static fn (): \Generator => yield from $chunks)();
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->closed = true;
        $this->buffer = '';
    }

    public function detach()
    {
        $this->close();
        return null;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return !$this->fill(1);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('The stream is not seekable');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('The stream is not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('The stream is not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new \RuntimeException('The stream is closed');
        }
        if ($length < 1 || !$this->fill($length)) {
            return '';
        }
        $out = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($out));
        $this->position += strlen($out);
        return $out;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $out .= $this->read(65536);
        }
        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }

    /** Takes chunks until `$length` bytes are buffered or there are no more; whether anything is buffered. */
    private function fill(int $length): bool
    {
        while (!$this->closed && strlen($this->buffer) < $length && $this->chunks->valid()) {
            $this->buffer .= (string) $this->chunks->current();
            $this->chunks->next();
        }
        return $this->buffer !== '';
    }
}
