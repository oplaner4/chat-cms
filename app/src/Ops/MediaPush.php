<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\Ids;
use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use ChatCms\Paths;
use ChatCms\Store\EntryStore;
use ChatCms\Store\ManifestStore;

/**
 * cms media push: copies the local media (public_html/media/<id>/ and data/files/<id>/) into the bucket, and with
 * --remove-local deletes the local copies the bucket holds. Only regular files directly in a folder named like a media
 * id are looked at: dot files and folders (.staging, .htaccess), links and anything below are never read, uploaded or
 * deleted. Files are named as their keys, `media/<id>/<name>` and `files/<id>/<name>`, never by their local path.
 */
final class MediaPush
{
    public const string REMOVE_NEEDS_S3 = "--remove-local deletes the files the site serves while media.storage.driver is 'local'; set media.storage.driver to 's3' first";
    /** A file of a folder no media entry uses goes without a bucket copy only when older than this (the sweep's 7 days). */
    private const int ORPHAN_AGE = 7 * 86400;

    /** @param bool $s3Driver whether media.storage.driver is 's3' (the site serves media from the bucket) */
    public function __construct(
        private readonly Paths $p,
        private readonly S3Store $s3,
        private readonly EntryStore $entries,
        private readonly ManifestStore $manifests,
        private readonly bool $s3Driver,
    ) {
    }

    /** @throws \RuntimeException "the bucket cannot be used (<S3 code>)" when the probe object cannot be written, read and deleted */
    public function probe(): void
    {
        try {
            $this->s3->probe();
        } catch (StorageError $e) {
            throw new \RuntimeException("the bucket cannot be used ($e->s3Code)", 0, $e);
        }
    }

    /**
     * Uploads every local media file whose object is missing or has another size (one listing of the bucket up front);
     * a file that fails is recorded and the run goes on. `$report` gets one line per file.
     *
     * @param ?\Closure(string): void $report
     * @return array{uploaded: int, skipped: int, failed: list<string>}
     */
    public function push(?\Closure $report = null): array
    {
        $report ??= static function (string $line): void {
        };
        $there = $this->s3->sizes();
        $out = ['uploaded' => 0, 'skipped' => 0, 'failed' => []];
        foreach (self::localFolders($this->p) as [$tier, $id, $folder]) {
            foreach (self::filesOf($folder) as $name) {
                $key = self::key($tier, $id, $name);
                if (($there[$key] ?? null) === @filesize("$folder/$name")) {
                    $out['skipped']++;
                    $report("Already there $key");
                    continue;
                }
                try {
                    $this->s3->putFile($tier, $id, $name, "$folder/$name");
                    $out['uploaded']++;
                    $report("Uploaded $key");
                } catch (\Throwable $e) {
                    $code = $e instanceof StorageError ? $e->s3Code : 'error';
                    $out['failed'][] = "$key: $code";
                    $report("Failed $key: $code");
                }
            }
        }
        return $out;
    }

    /**
     * Deletes each local media file whose object exists with the same size (one listing of the bucket up front); in a
     * folder whose id has no media entry at all, also a file older than 7 days (no entry uses it); then removes the
     * media folders left empty. Every other file stays and is counted as kept.
     *
     * @param ?\Closure(string): void $report
     * @return array{removed: int, kept: int, folders: int}
     * @throws \RuntimeException with driver 'local' (the site still serves the local files)
     */
    public function removeLocal(?\Closure $report = null): array
    {
        if (!$this->s3Driver) {
            throw new \RuntimeException(self::REMOVE_NEEDS_S3);
        }
        $report ??= static function (string $line): void {
        };
        $there = $this->s3->sizes();
        $out = ['removed' => 0, 'kept' => 0, 'folders' => 0];
        foreach (self::localFolders($this->p) as [$tier, $id, $folder]) {
            $unused = !$this->hasEntry($id);
            $note = $unused ? ' (no media entry uses it)' : '';
            foreach (self::filesOf($folder) as $name) {
                $key = self::key($tier, $id, $name);
                $why = $this->whyKeep($there[$key] ?? null, "$folder/$name", $id, $unused);
                if ($why === null && @unlink("$folder/$name")) {
                    $out['removed']++;
                    $report("Removed $key$note");
                    continue;
                }
                $out['kept']++;
                $report("Kept $key: " . ($why ?? 'cannot be deleted'));
            }
            if (self::isEmpty($folder) && @rmdir($folder)) {
                $out['folders']++;
                $report('Removed folder ' . self::key($tier, $id, ''));
            }
        }
        return $out;
    }

    /**
     * Why the local file must stay: null when its object is there with the same size, or when no media entry uses it
     * and it is older than 7 days (by the file system's own time, as the sweep judges an orphan folder).
     */
    private function whyKeep(?int $objectSize, string $path, string $id, bool $unused): ?string
    {
        if ($objectSize !== null && $objectSize === @filesize($path)) {
            return null;
        }
        $why = $objectSize === null ? 'not in the bucket' : 'another size in the bucket';
        if ($unused) {
            $mtime = @filemtime($path);
            return $mtime !== false && $mtime < time() - self::ORPHAN_AGE ? null : "$why; no media entry uses it, but it is newer than 7 days";
        }
        // Deleted or purged media: the user may remove it by hand once no release needs it.
        return $this->manifests->draft()->version('media', $id) === null ? "$why (media removed from the draft)" : $why;
    }

    /** Whether any version of a media entry exists under this id (as MediaLibrary sees an id as taken). */
    private function hasEntry(string $id): bool
    {
        return $this->entries->versions('media', $id) !== [] || file_exists($this->p->entries() . "/media/$id");
    }

    /**
     * Every local media file push looks at, as its key ("<media|files>/<id>/<name>") => its path.
     *
     * @return \Generator<string, string>
     */
    public static function localFiles(Paths $p): \Generator
    {
        foreach (self::localFolders($p) as [$tier, $id, $folder]) {
            foreach (self::filesOf($folder) as $name) {
                yield self::key($tier, $id, $name) => "$folder/$name";
            }
        }
    }

    /** @return \Generator<array{MediaTier, string, string}> tier, id and path of each local media folder (no links) */
    private static function localFolders(Paths $p): \Generator
    {
        foreach (MediaTier::cases() as $tier) {
            $root = $tier === MediaTier::Private ? $p->files() : $p->media();
            foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $id) {
                $folder = "$root/$id";
                if (Ids::isMediaId($id) && !is_link($folder) && is_dir($folder)) {
                    yield [$tier, $id, $folder];
                }
            }
        }
    }

    /** @return list<string> the regular files directly in the folder, without dot files and links */
    private static function filesOf(string $folder): array
    {
        return array_values(array_filter(
            scandir($folder) ?: [],
            static fn (string $n): bool => $n[0] !== '.' && !is_link("$folder/$n") && is_file("$folder/$n"),
        ));
    }

    private static function isEmpty(string $folder): bool
    {
        return array_diff(scandir($folder) ?: ['?'], ['.', '..']) === [];
    }

    private static function key(MediaTier $tier, string $id, string $name): string
    {
        return ($tier === MediaTier::Private ? 'files' : 'media') . "/$id/$name";
    }
}
