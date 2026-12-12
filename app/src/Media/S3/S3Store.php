<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Ids;
use ChatCms\Media\MediaStore;
use ChatCms\Media\MediaTier;
use ChatCms\Media\MediaTypes;

/**
 * Media in an S3 bucket: `<prefix>media/<id>/<name>` (public) and `<prefix>files/<id>/<name>` (listed downloads),
 * each object written with the headers public_html/media/.htaccess gives the local file. Keys of any other shape
 * (a probe, another site's prefix, a name that is no media id) are never listed as media and never removed.
 */
final class S3Store implements MediaStore
{
    private const int SWEEP_EVERY = 86400;

    public function __construct(private readonly Bucket $bucket, private readonly string $prefix = '')
    {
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
                $this->bucket->delete($written);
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
            if ($tier === MediaTier::Private) {
                $this->bucket->put($this->key($tier, $id, $name), $fh, 'application/octet-stream', self::attachmentNamed($name), $onProgress);
            } else {
                $disposition = MediaTypes::isInlineFile($name) ? null : 'attachment';
                $this->bucket->put($this->key($tier, $id, $name), $fh, MediaTypes::contentTypeOfFile($name), $disposition, $onProgress);
            }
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
            foreach ($this->bucket->list($this->folder($tier, $id)) as $ignored) {
                return $tier;
            }
        }
        return null;
    }

    public function remove(string $id): void
    {
        $keys = $this->keysOf($id);
        if ($keys === []) {
            return;
        }
        $this->bucket->delete($keys);
        if ($this->keysOf($id) !== []) {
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
        return $this->bucket->head($this->key($tier, $id, $name))?->size;
    }

    /** Reads the object (see Bucket::get); its chunks are to be read before the next call on this store. */
    public function fetch(MediaTier $tier, string $id, string $name, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
    {
        return $this->bucket->get($this->key($tier, $id, $name), $range, $ifNoneMatch, $ifModifiedSince, $ifMatch);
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
     * Writes, reads back the size of and deletes a probe object, `<prefix>media/.probe-<16 hex>`, which is never
     * taken for media; the bucket's error is passed on, after an attempt to delete the probe.
     * @throws StorageError
     */
    public function probe(): void
    {
        $key = $this->prefix . 'media/.probe-' . bin2hex(random_bytes(8));
        try {
            $this->bucket->put($key, 'probe', 'text/plain');
            if ($this->bucket->head($key) === null) {
                throw new StorageError('NoSuchKey', 'S3: the probe object was not there after it was written');
            }
        } catch (StorageError $e) {
            try {
                $this->bucket->delete([$key]);
            } catch (\Throwable) {
                // the first error is the one to report
            }
            throw $e;
        }
        $this->bucket->delete([$key]);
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

    /** @return list<string> every key of the id, in both tiers */
    private function keysOf(string $id): array
    {
        $keys = [];
        foreach (MediaTier::cases() as $tier) {
            foreach ($this->bucket->list($this->folder($tier, $id)) as $info) {
                $keys[] = $info->key;
            }
        }
        return $keys;
    }

    /** @return \Generator<array{MediaTier, string, string, ObjectInfo}> tier, id and name of every media object */
    private function objects(): \Generator
    {
        foreach (MediaTier::cases() as $tier) {
            $root = $this->prefix . self::tierFolder($tier) . '/';
            foreach ($this->bucket->list($root) as $info) {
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
