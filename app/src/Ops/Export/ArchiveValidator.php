<?php

declare(strict_types=1);

namespace ChatCms\Ops\Export;

use ChatCms\Ids;

/**
 * Checks every entry of a backup before SiteRestorer writes anything; which entries are allowed is described there.
 * Reads the zip only.
 */
final class ArchiveValidator
{
    private const array EXCLUDED = ['auth', 'locks', 'preview', 'cache', 'logs', 'exports', 'files'];
    private const int S_IFMT = 0170000;
    private const int S_IFREG = 0100000;
    private const int S_IFDIR = 0040000;

    /** @param bool $forBucket the media go to a bucket, which keeps only media/<media id>/<name> */
    public function __construct(private readonly bool $forBucket)
    {
    }

    /**
     * Each entry is checked in this order; the first failing check gives the message: readable name, safe name,
     * allowed place, regular file or folder. Then no path may be both a file and a folder, and manifest.json must
     * be there.
     *
     * @return array<string, int> entry name => index, files only
     * @throws \RuntimeException
     */
    public function validate(\ZipArchive $zip): array
    {
        $files = [];
        $folders = [];   // every folder an entry needs, path => entry name as shown
        $hasManifest = false;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i, \ZipArchive::FL_UNCHANGED);
            if (!is_string($name)) {
                throw new \RuntimeException('The backup has an unreadable entry.');
            }
            $shown = self::shown($name);
            $isDir = str_ends_with($name, '/');
            $path = $isDir ? substr($name, 0, -1) : $name;
            $segments = self::safeSegments($path, $shown);
            if (self::checkPlace($segments, $path, $isDir, $shown)) {
                $hasManifest = true;
            }
            foreach (self::parentFolders($segments, $isDir) as $folder) {
                $folders[$folder] = $shown;
            }
            self::checkFileType($zip, $i, $isDir, $shown);
            if ($this->forBucket && $segments[0] === 'media' && !self::mediaIdShape(array_slice($segments, 1), !$isDir)) {
                // A bucket keeps only media/<id>/<name> objects.
                throw new \RuntimeException("The backup has an entry a backup never holds: $shown");
            }
            if (!$isDir && isset($segments[1])) {
                $files[$path] = $i;
            }
        }
        foreach ($files as $path => $_) {
            if (isset($folders[$path])) {
                throw new \RuntimeException('The backup has a path that is both a file and a folder: ' . self::shown($path));
            }
        }
        if (!$hasManifest) {
            throw new \RuntimeException('The file is not a chat-cms backup (no manifest.json).');
        }
        return $files;
    }

    /**
     * @return non-empty-list<string> the path's segments, each neither empty, '.' nor '..'
     * @throws \RuntimeException
     */
    private static function safeSegments(string $path, string $shown): array
    {
        if ($path === '' || $path[0] === '/' || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]|^[A-Za-z]:/', $path) === 1) {
            throw new \RuntimeException("The backup has an entry with an unsafe name: $shown");
        }
        $segments = explode('/', $path);
        foreach ($segments as $s) {
            if ($s === '' || $s === '.' || $s === '..') {
                throw new \RuntimeException("The backup has an entry with an unsafe name: $shown");
            }
        }
        return $segments;
    }

    /**
     * Refuses an entry outside manifest.json, data/, media/ and files/, or one a backup never holds.
     *
     * @param non-empty-list<string> $segments
     * @return bool whether the entry is the manifest
     * @throws \RuntimeException
     */
    private static function checkPlace(array $segments, string $path, bool $isDir, string $shown): bool
    {
        if ($path === 'manifest.json' && !$isDir) {
            return true;
        }
        if (!in_array($segments[0], ['data', 'media', 'files'], true)) {
            throw new \RuntimeException("The backup has an entry outside data/, media/ and files/: $shown");
        }
        if (self::neverHeld($segments, $path, $isDir)) {
            throw new \RuntimeException("The backup has an entry a backup never holds: $shown");
        }
        return false;
    }

    /** @param non-empty-list<string> $segments a path under data/ or media/ */
    private static function neverHeld(array $segments, string $path, bool $isDir): bool
    {
        $sub = $segments[1] ?? null;
        if ($sub === null) {
            return false;
        }
        if (str_contains($path, '.tmp.')) {
            return true;
        }
        $below = array_slice($segments, 1);
        if ($segments[0] === 'files') {
            return !self::privatePathAllowed($below, !$isDir);
        }
        if ($segments[0] === 'data') {
            return in_array($sub, self::EXCLUDED, true) || !self::dataPathAllowed($below, !$isDir);
        }
        return array_filter($below, static fn (string $s): bool => $s[0] === '.') !== [];
    }

    /**
     * The folders below data/ or media/ that the entry needs (itself included when it is a folder).
     *
     * @param non-empty-list<string> $segments
     * @return list<string>
     */
    private static function parentFolders(array $segments, bool $isDir): array
    {
        $out = [];
        for ($n = 2; $n < count($segments) + ($isDir ? 1 : 0); $n++) {
            $out[] = implode('/', array_slice($segments, 0, $n));
        }
        return $out;
    }

    /** Refuses a symlink or special file; a Unix type of 0 (not recorded) passes. */
    private static function checkFileType(\ZipArchive $zip, int $i, bool $isDir, string $shown): void
    {
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === \ZipArchive::OPSYS_UNIX) {
            $type = ($attr >> 16) & self::S_IFMT;
            if ($type !== 0 && $type !== ($isDir ? self::S_IFDIR : self::S_IFREG)) {
                throw new \RuntimeException("The backup has a link or special file: $shown");
            }
        }
    }

    /** @param list<string> $segments the path below files/: a folder files/<media id>, or a file in it */
    private static function privatePathAllowed(array $segments, bool $isFile): bool
    {
        return self::mediaIdShape($segments, $isFile)
            && (count($segments) === 1 || SiteExporter::privateFileAllowed($segments[0], $segments[1]));
    }

    /**
     * The path below media/ or files/ is the folder itself, a folder <media id>, or a file in one.
     *
     * @param list<string> $segments
     */
    private static function mediaIdShape(array $segments, bool $isFile): bool
    {
        return match (count($segments)) {
            0 => !$isFile,
            1 => !$isFile && Ids::isMediaId($segments[0]),
            2 => $isFile && Ids::isMediaId($segments[0]),
            default => false,
        };
    }

    /** @param list<string> $segments the path below data/ */
    private static function dataPathAllowed(array $segments, bool $isFile): bool
    {
        $last = count($segments) - 1;
        foreach ($segments as $i => $s) {
            if (!SiteExporter::dataNameAllowed($s, $isFile && $i === $last)) {
                return false;
            }
        }
        return true;
    }

    /** The entry name as shown in an error: printable, at most 200 bytes. */
    private static function shown(string $name): string
    {
        $clean = (string) preg_replace('/[\x00-\x1f\x7f]/', '?', $name);
        return strlen($clean) > 200 ? substr($clean, 0, 200) . '…' : $clean;
    }
}
