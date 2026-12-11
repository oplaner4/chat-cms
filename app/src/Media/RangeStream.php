<?php

declare(strict_types=1);

namespace ChatCms\Media;

use Psr\Http\Message\StreamInterface;

/**
 * Read-only window of an open file: starts at $start and yields at most $length bytes. Not seekable on purpose:
 * the emitter would seek to the Content-Range start in the already positioned window.
 */
final class RangeStream implements StreamInterface
{
    private int $left;
    /** @var resource|null */
    private $handle;

    /** @param resource $handle */
    public function __construct($handle, int $start, private readonly int $length)
    {
        if (fseek($handle, $start) !== 0) {
            throw new \RuntimeException('Cannot seek in the file');
        }
        $this->handle = $handle;
        $this->left = $length;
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
        if ($this->handle !== null) {
            fclose($this->handle);
        }
        $this->handle = null;
        $this->left = 0;
    }

    public function detach()
    {
        $handle = $this->handle;
        $this->handle = null;
        $this->left = 0;
        return $handle;
    }

    public function getSize(): int
    {
        return $this->length;
    }

    public function tell(): int
    {
        return $this->length - $this->left;
    }

    public function eof(): bool
    {
        return $this->left <= 0 || $this->handle === null || feof($this->handle);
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
        return $this->handle !== null;
    }

    public function read(int $length): string
    {
        if ($this->handle === null) {
            throw new \RuntimeException('The stream is closed');
        }
        if ($length < 1 || $this->left <= 0) {
            return '';
        }
        $data = fread($this->handle, min($length, $this->left));
        if ($data === false) {
            throw new \RuntimeException('Cannot read the file');
        }
        $this->left -= strlen($data);
        return $data;
    }

    public function getContents(): string
    {
        $out = '';
        while (!$this->eof()) {
            $chunk = $this->read(8192);
            if ($chunk === '') {
                break;
            }
            $out .= $chunk;
        }
        return $out;
    }

    public function getMetadata(?string $key = null)
    {
        $meta = $this->handle === null ? [] : stream_get_meta_data($this->handle);
        return $key === null ? $meta : ($meta[$key] ?? null);
    }
}
