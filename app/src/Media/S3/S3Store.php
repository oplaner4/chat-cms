<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Error\MediaRejected;
use ChatCms\Ids;
use ChatCms\Media\MediaSink;
use ChatCms\Media\MediaStore;
use ChatCms\Media\MediaTier;
use ChatCms\Media\MediaTypes;

/**
 * Media in S3: `<prefix>media/<id>/<name>` (public) in `$bucket`, and `<prefix>files/<id>/<name>` (listed downloads)
 * in `$private` when there is one, else in `$bucket` too; each object written with the headers
 * public_html/media/.htaccess gives the local file. Direct uploads arrive under `<prefix>incoming/<upload id>/` of the
 * private bucket (else `$bucket`), are checked there and copied to their final key inside S3. Keys of any other shape
 * (a probe, `incoming/`, another site's prefix, a name that is no media id) are never listed as media and never
 * removed as media.
 */
final class S3Store implements MediaStore
{
    private const int SWEEP_EVERY = 86400;

    /** @param ?Bucket $private the bucket of the listed downloads and of `incoming/`; null: `$bucket` holds them */
    public function __construct(
        private readonly Bucket $bucket,
        private readonly string $prefix = '',
        private readonly ?Bucket $private = null,
    ) {
    }

    /**
     * Writes one object per regular file of the staging folder (dot files and folders skipped); when one fails, the
     * ones written are deleted and the error passed on. The staging folder is the caller's to remove. The id must not
     * be stored yet: a failed put deletes every key it attempted, which would take an existing object of the same name.
     */
    public function put(string $id, MediaTier $tier, string $stagingDir, ?\Closure $onProgress = null): void
    {
        $written = [];
        try {
            foreach (self::filesOf($stagingDir) as $name) {
                $written[] = $this->key($tier, $id, $name);   // before the put: a put that failed late may have landed
                $this->putFile($tier, $id, $name, "$stagingDir/$name", $onProgress);
            }
        } catch (\Throwable $e) {
            try {
                $this->bucketOf($tier)->delete($written);
            } catch (\Throwable) {
                // the sweep finds what is left; the first error is the one to report
            }
            throw $e;
        }
    }

    /** Writes one file as the object `$name` of the id, streamed from `$path`. */
    public function putFile(MediaTier $tier, string $id, string $name, string $path, ?\Closure $onProgress = null): void
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            throw new \RuntimeException("Cannot read the staged file $name");
        }
        try {
            [$type, $disposition] = self::headers($tier, $name);
            $this->bucketOf($tier)->put($this->key($tier, $id, $name), $fh, $type, $disposition, $onProgress);
        } finally {
            fclose($fh);
        }
    }

    public function exists(string $id): bool
    {
        return $this->tierOf($id) !== null;
    }

    public function tierOf(string $id): ?MediaTier
    {
        foreach (MediaTier::cases() as $tier) {
            foreach ($this->bucketOf($tier)->list($this->folder($tier, $id)) as $ignored) {
                return $tier;
            }
        }
        return null;
    }

    public function remove(string $id): void
    {
        $found = false;
        foreach (MediaTier::cases() as $tier) {
            $keys = $this->keysOf($tier, $id);
            if ($keys !== []) {
                $this->bucketOf($tier)->delete($keys);
                $found = true;
            }
        }
        if (!$found) {
            return;
        }
        if ($this->keysOf(MediaTier::Public, $id) !== [] || $this->keysOf(MediaTier::Private, $id) !== []) {
            throw new \RuntimeException("Cannot remove the media objects of $id");
        }
    }

    public function stored(): array
    {
        $out = [];
        foreach ($this->objects() as [, $id, , $info]) {
            $out[$id] = max($out[$id] ?? 0, $info->modified);
        }
        return $out;
    }

    public function sweepEvery(): int
    {
        return self::SWEEP_EVERY;
    }

    /** The object's size in bytes, null when there is none. */
    public function sizeOf(MediaTier $tier, string $id, string $name): ?int
    {
        return $this->bucketOf($tier)->head($this->key($tier, $id, $name))?->size;
    }

    /** Reads the object (see Bucket::get); its chunks are to be read before the next call on this store. */
    public function fetch(MediaTier $tier, string $id, string $name, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
    {
        return $this->bucketOf($tier)->get($this->key($tier, $id, $name), $range, $ifNoneMatch, $ifModifiedSince, $ifMatch);
    }

    /** @return array<string, int> "<media|files>/<id>/<name>" => size, for every media object of both tiers */
    public function sizes(): array
    {
        $out = [];
        foreach ($this->objects() as [$tier, $id, $name, $info]) {
            $out[self::tierFolder($tier) . "/$id/$name"] = $info->size;
        }
        return $out;
    }

    /**
     * In each bucket (the private one too), writes, reads back the size of and deletes a probe object,
     * `<prefix>media/.probe-<16 hex>`, which is never taken for media; the bucket's error is passed on, after an
     * attempt to delete the probe. With `$tier`, only the bucket of that tier (Private: the private bucket when there
     * is one, else the bucket).
     * @throws StorageError
     */
    public function probe(?MediaTier $tier = null): void
    {
        if ($tier !== null) {
            self::probeBucket($this->bucketOf($tier), $this->prefix);
            return;
        }
        self::probeBucket($this->bucket, $this->prefix);
        if ($this->private !== null && $this->private !== $this->bucket) {
            self::probeBucket($this->private, $this->prefix);
        }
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
    public function withIncomingProbe(\Closure $check): mixed
    {
        $path = 'incoming/.probe-' . bin2hex(random_bytes(8));
        $bucket = $this->incomingBucket();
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

    /** `<prefix>incoming/<upload id>/<32 random hex>`: where a direct upload's bytes arrive, in the incoming bucket. */
    public function incomingKey(string $uploadId): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $uploadId) !== 1) {
            throw new \InvalidArgumentException('Not an upload id');
        }
        return $this->prefix . "incoming/$uploadId/" . bin2hex(random_bytes(16));
    }

    /** A link that writes `$key` of the incoming bucket with exactly `$size` bytes (see Bucket::signedPut). */
    public function signedPut(string $key, int $size, int $ttl): string
    {
        return $this->incomingBucket()->signedPut($key, $size, $ttl);
    }

    /** A link that reads the listed download `$name` of `$id` for `$ttl` seconds. */
    public function signedGet(string $id, string $name, int $ttl): string
    {
        return $this->bucketOf(MediaTier::Private)->signedGet($this->key(MediaTier::Private, $id, $name), $ttl);
    }

    /**
     * The object a direct upload left at `$key`, for the content check. Its MD5 is the ETag when that is one (a plain
     * PUT); otherwise the object is streamed once through both hashes, never held.
     * @throws MediaRejected when there is no object, or one of another size
     * @throws StorageError
     */
    public function incoming(string $key, ?string $name, int $size): IncomingObject
    {
        $bucket = $this->incomingBucket();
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

    /**
     * Where the files of the checked upload `$in` go, as media `$id` of `$tier`: `keep` copies the incoming object to
     * its final key inside S3 (across buckets when the tiers differ), only while it is the object that was checked
     * (else `StorageError('changed')`); `encode` puts what the encoder writes to the output buffer. Both write the
     * headers `putFile` gives; `$onProgress` is called before and after each.
     */
    public function sink(string $id, MediaTier $tier, IncomingObject $in, ?\Closure $onProgress = null): MediaSink
    {
        $progress = $onProgress ?? static function (): void {
        };
        $keep = function (string $name) use ($id, $tier, $in, $progress): void {
            [$type, $disposition] = self::headers($tier, $name);
            $progress();
            $from = $this->incomingBucket()->name();
            $this->bucketOf($tier)->copy($from, $in->key, $this->key($tier, $id, $name), $in->size, $type, $disposition, $in->etag);
            $progress();
        };
        $put = function (string $name, string $bytes) use ($id, $tier, $progress, $onProgress): void {
            [$type, $disposition] = self::headers($tier, $name);
            $progress();
            $this->bucketOf($tier)->put($this->key($tier, $id, $name), $bytes, $type, $disposition, $onProgress);
            $progress();
        };
        return new class ($keep, $put) implements MediaSink {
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
        };
    }

    /** Deletes a direct upload's object; a missing one is fine. */
    public function dropIncoming(string $key): void
    {
        $this->incomingBucket()->delete([$key]);
    }

    /** Deletes every object under `<prefix>incoming/` changed before `$olderThan` (unix time); returns how many. */
    public function sweepIncoming(int $olderThan): int
    {
        $bucket = $this->incomingBucket();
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

    /** @throws StorageError */
    private static function probeBucket(Bucket $bucket, string $prefix): void
    {
        $key = $prefix . 'media/.probe-' . bin2hex(random_bytes(8));
        try {
            $bucket->put($key, 'probe', 'text/plain');
            if ($bucket->head($key) === null) {
                throw new StorageError('NoSuchKey', 'S3: the probe object was not there after it was written');
            }
        } catch (StorageError $e) {
            try {
                $bucket->delete([$key]);
            } catch (\Throwable) {
                // the first error is the one to report
            }
            throw $e;
        }
        $bucket->delete([$key]);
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

    /**
     * The type and disposition an object of `$tier` named `$name` is written with: the catalogue type, `attachment`
     * except inline images; a listed download `application/octet-stream`, `attachment; filename="<name>"`.
     * @return array{string, ?string}
     */
    private static function headers(MediaTier $tier, string $name): array
    {
        if ($tier === MediaTier::Private) {
            return ['application/octet-stream', self::attachmentNamed($name)];
        }
        return [MediaTypes::contentTypeOfFile($name), MediaTypes::isInlineFile($name) ? null : 'attachment'];
    }

    private function bucketOf(MediaTier $tier): Bucket
    {
        return $tier === MediaTier::Private ? $this->incomingBucket() : $this->bucket;
    }

    /** Where direct uploads arrive: the private bucket when there is one. */
    private function incomingBucket(): Bucket
    {
        return $this->private ?? $this->bucket;
    }

    /** @return list<string> the names of the regular files of the folder, without dot files */
    private static function filesOf(string $dir): array
    {
        $names = @scandir($dir);
        if ($names === false) {
            throw new \RuntimeException('Cannot read the staged media folder');
        }
        return array_values(array_filter(
            $names,
            static fn (string $n): bool => $n[0] !== '.' && is_file("$dir/$n") && !is_link("$dir/$n"),
        ));
    }

    /**
     * `attachment; filename="<name>"`. The library stores only slug names here (DownloadExtensions::servableName);
     * the quoting still escapes `"` and `\` and replaces anything outside printable ASCII, so no name can break the
     * header.
     */
    private static function attachmentNamed(string $name): string
    {
        $safe = (string) preg_replace('/[^\x20-\x7e]/', '_', addcslashes($name, '"\\'));
        return "attachment; filename=\"$safe\"";
    }

    /** @return list<string> every key of the id in the tier */
    private function keysOf(MediaTier $tier, string $id): array
    {
        $keys = [];
        foreach ($this->bucketOf($tier)->list($this->folder($tier, $id)) as $info) {
            $keys[] = $info->key;
        }
        return $keys;
    }

    /** @return \Generator<array{MediaTier, string, string, ObjectInfo}> tier, id and name of every media object */
    private function objects(): \Generator
    {
        foreach (MediaTier::cases() as $tier) {
            $root = $this->prefix . self::tierFolder($tier) . '/';
            foreach ($this->bucketOf($tier)->list($root) as $info) {
                $parts = explode('/', substr($info->key, strlen($root)));
                if (count($parts) === 2 && Ids::isMediaId($parts[0]) && $parts[1] !== '') {
                    yield [$tier, $parts[0], $parts[1], $info];
                }
            }
        }
    }

    private function folder(MediaTier $tier, string $id): string
    {
        return $this->prefix . self::tierFolder($tier) . "/$id/";
    }

    private function key(MediaTier $tier, string $id, string $name): string
    {
        return $this->folder($tier, $id) . $name;
    }

    private static function tierFolder(MediaTier $tier): string
    {
        return $tier === MediaTier::Private ? 'files' : 'media';
    }
}
