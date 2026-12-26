<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Error\MediaRejected;

/** Direct uploads on arrival: the objects under `<prefix>incoming/` of the incoming bucket (see S3Store). */
final class IncomingUploads
{
    public function __construct(private readonly Bucket $bucket, private readonly string $prefix)
    {
    }

    /** `<prefix>incoming/<upload id>/<32 random hex>`: where a direct upload's bytes arrive, in the incoming bucket. */
    public function key(string $uploadId): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $uploadId) !== 1) {
            throw new \InvalidArgumentException('Not an upload id');
        }
        return $this->prefix . "incoming/$uploadId/" . bin2hex(random_bytes(16));
    }

    /** A link that writes `$key` of the incoming bucket with exactly `$size` bytes (see Bucket::signedPut). */
    public function signedPut(string $key, int $size, int $ttl): string
    {
        return $this->bucket->signedPut($key, $size, $ttl);
    }

    /**
     * The object a direct upload left at `$key`, for the content check. Its MD5 is the ETag when that is one (a plain
     * PUT); otherwise the object is streamed once through both hashes, never held.
     * @throws MediaRejected when there is no object, or one of another size
     * @throws StorageError
     */
    public function arrived(string $key, ?string $name, int $size): IncomingObject
    {
        $bucket = $this->bucket;
        $info = $bucket->head($key);
        if ($info === null) {
            throw new MediaRejected('not_uploaded', 'No file has arrived for this upload link yet. Upload the file first, then complete the upload.');
        }
        if ($info->size !== $size) {
            throw new MediaRejected('empty', 'The file did not arrive completely. Please try again.');
        }
        $md5 = trim($info->etag, '"');
        $sha256 = null;
        if (preg_match('/^[0-9a-f]{32}$/D', $md5) !== 1) {
            [$sha256, $md5] = self::hashes($bucket, $key, $size, $info->etag);
        }
        return new IncomingObject($key, $name, $size, $sha256, $md5, $info->etag, new ObjectSource($bucket, $key, $size, $info->etag));
    }

    /** Deletes a direct upload's object; a missing one is fine. */
    public function drop(string $key): void
    {
        $this->bucket->delete([$key]);
    }

    /** Deletes every object under `<prefix>incoming/` changed before `$olderThan` (unix time); returns how many. */
    public function sweep(int $olderThan): int
    {
        $bucket = $this->bucket;
        $old = [];
        foreach ($bucket->list($this->prefix . 'incoming/') as $info) {
            if ($info->modified < $olderThan) {
                $old[] = $info->key;
            }
        }
        if ($old !== []) {
            $bucket->delete($old);
        }
        return count($old);
    }

    /**
     * Writes `<prefix>incoming/.probe-<16 hex>` (text/plain) in the incoming bucket, calls `$check` with its key
     * without the prefix and returns what it returns. The probe is deleted in every case; a delete that fails is left
     * to the incoming sweep. Like every `incoming/` object it is never listed as media.
     * @template T
     * @param \Closure(string): T $check
     * @return T
     * @throws StorageError when the probe cannot be written
     */
    public function withProbe(\Closure $check): mixed
    {
        $path = 'incoming/.probe-' . bin2hex(random_bytes(8));
        $bucket = $this->bucket;
        try {
            $bucket->put($this->prefix . $path, 'probe', 'text/plain');
            return $check($path);
        } finally {
            try {
                $bucket->delete([$this->prefix . $path]);
            } catch (\Throwable) {
                // the first error is the one to report; the sweep removes what is left
            }
        }
    }

    /**
     * SHA-256 and MD5 of the object, streamed once; read only while it has the ETag the HEAD gave.
     * @return array{string, string}
     * @throws StorageError `changed` when it was replaced or removed meanwhile
     */
    private static function hashes(Bucket $bucket, string $key, int $size, string $etag): array
    {
        $fetched = $bucket->get($key, ifMatch: $etag);
        if ($fetched->status !== 200) {
            throw new StorageError('changed', "The object changed before it was read (HTTP {$fetched->status})");
        }
        $sha256 = hash_init('sha256');
        $md5 = hash_init('md5');
        $read = 0;
        foreach ($fetched->chunks as $chunk) {
            hash_update($sha256, $chunk);
            hash_update($md5, $chunk);
            $read += strlen($chunk);
        }
        if ($read !== $size) {
            throw new StorageError('changed', "The object changed while it was read: $read bytes, $size expected");
        }
        return [hash_final($sha256), hash_final($md5)];
    }
}
