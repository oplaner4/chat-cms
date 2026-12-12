<?php

declare(strict_types=1);

namespace ChatCms\Media;

final class FileSource implements ByteSource
{
    /** @var resource */
    private $handle;
    private readonly int $size;

    public function __construct(string $path)
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open the file for reading');
        }
        $stat = fstat($handle);
        if ($stat === false) {
            fclose($handle);
            throw new \RuntimeException('Cannot read the file size');
        }
        $this->handle = $handle;
        $this->size = $stat['size'];
    }

    public function __destruct()
    {
        fclose($this->handle);
    }

    public function size(): int
    {
        return $this->size;
    }

    public function read(int $offset, int $length): string
    {
        if ($offset < 0 || $length < 0) {
            throw new \InvalidArgumentException('Offset and length must not be negative');
        }
        $length = min($length, max(0, $this->size - $offset));
        if ($length === 0 || fseek($this->handle, $offset) !== 0) {
            return '';
        }
        $bytes = '';
        while (strlen($bytes) < $length && !feof($this->handle)) {
            $chunk = fread($this->handle, $length - strlen($bytes));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
