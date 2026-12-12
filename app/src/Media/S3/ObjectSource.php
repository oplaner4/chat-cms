<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Media\ByteSource;

/**
 * Random access to an S3 object, for the content checks. An object of at most WHOLE_MAX is fetched whole by the
 * first read, in one GET, and kept. A larger one is read in ranges of at least RANGE_MIN bytes, and the newest
 * SPANS ranges are kept, so a ZIP's end, directory and named entry cost a few requests. An answer other than
 * 200/206, or fewer bytes than asked inside the object, is `StorageError('changed')`: the object was replaced or
 * removed while it was read. Given the ETag of the object that was checked, every GET carries it as `If-Match`, so
 * an object replaced by other bytes of the same size is `changed` too (S3 answers 412).
 */
final class ObjectSource implements ByteSource
{
    /** An object of at most this many bytes is read in one request. */
    public const int WHOLE_MAX = 8 * 1_048_576;

    /** The smallest range fetched, so the small reads around a ZIP's directory share one request. */
    private const int RANGE_MIN = 262_144;

    /** Ranges kept of a large object. */
    private const int SPANS = 4;

    /** The whole of a small object, once read. */
    private ?string $whole = null;

    /** @var list<array{int, string}> offset and bytes of the ranges kept of a large object, oldest first */
    private array $spans = [];

    public function __construct(
        private readonly Bucket $bucket,
        private readonly string $key,
        private readonly int $size,
        private readonly ?string $etag = null,
    ) {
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
        if ($length === 0) {
            return '';
        }
        if ($this->size <= self::WHOLE_MAX) {
            $this->whole ??= $this->fetch(null, $this->size);
            return substr($this->whole, $offset, $length);
        }
        return $this->kept($offset, $length) ?? $this->readRange($offset, $length);
    }

    /**
     * The whole object. A small one already read is returned from the copy; either way the source holds no copy
     * afterwards (whoever asks for all of it decides how long it lives).
     */
    public function all(): string
    {
        $whole = $this->whole ?? $this->fetch(null, $this->size);
        $this->whole = null;
        $this->spans = [];
        return $whole;
    }

    private function kept(int $offset, int $length): ?string
    {
        foreach ($this->spans as [$start, $bytes]) {
            if ($offset >= $start && $offset + $length <= $start + strlen($bytes)) {
                return substr($bytes, $offset - $start, $length);
            }
        }
        return null;
    }

    private function readRange(int $offset, int $length): string
    {
        $want = min(max($length, self::RANGE_MIN), $this->size - $offset);
        $bytes = $this->fetch('bytes=' . $offset . '-' . ($offset + $want - 1), $want);
        if ($want <= self::WHOLE_MAX) {
            $this->spans[] = [$offset, $bytes];
            if (count($this->spans) > self::SPANS) {
                array_shift($this->spans);
            }
        }
        return $want === $length ? $bytes : substr($bytes, 0, $length);
    }

    /** Exactly `$expected` bytes of the object, the whole of it without a range. */
    private function fetch(?string $range, int $expected): string
    {
        $fetched = $this->bucket->get($this->key, $range, ifMatch: $this->etag);
        if ($fetched->status !== 200 && $fetched->status !== 206) {
            throw new StorageError('changed', "The object changed while it was read (HTTP {$fetched->status})");
        }
        $bytes = '';
        foreach ($fetched->chunks as $chunk) {
            $bytes .= $chunk;
            if (strlen($bytes) > $expected) {
                break;
            }
        }
        if (strlen($bytes) !== $expected) {
            throw new StorageError('changed', 'The object changed while it was read: ' . strlen($bytes) . " bytes, $expected expected");
        }
        return $bytes;
    }
}
