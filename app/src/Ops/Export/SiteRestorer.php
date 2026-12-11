<?php

declare(strict_types=1);

namespace ChatCms\Ops\Export;

use ChatCms\Error\Busy;
use ChatCms\Fs;
use ChatCms\Install\Installer;
use ChatCms\Paths;
use ChatCms\Store\PublishLock;
use ChatCms\Store\WriteLock;

/**
 * Restores a backup made by SiteExporter (cms restore). Every entry is checked before anything is written: only
 * manifest.json, data/…, media/… and files/<media id>/<stored name> (the listed downloads; see
 * SiteExporter::privateFileAllowed(): never x.php, never a blocked or catalogue extension, whatever the site's
 * download_extensions say); no absolute path, drive letter, backslash, control character, empty, '.' or
 * '..' segment; nothing a backup never holds (data/auth/, locks/, preview/, cache/, logs/, exports/, temp files,
 * dotfiles under media/, and under data/ any name the site does not write, see SiteExporter::dataNameAllowed(): so
 * no data/.htaccess and nothing executable); no path that is both a file and a folder; regular files and folders
 * only (a symlink entry is refused). Files are written by this class, byte by byte, never through
 * ZipArchive::extractTo, and never through a symlink on the disk.
 *
 * Under the publish and the write lock, data/ is staged in data/restore.tmp.{hex}/ and each top-level item of the
 * backup replaces the site's (auth/, locks/, .htaccess and anything the backup does not hold stay; a site without
 * data/.htaccess gets the deny-all). The replaced items wait in data/restore-old.tmp.{hex}/ until every item is in
 * place; when a move fails they are moved back (and if even that fails, they are kept there and the error says
 * so). Media files are written over the site's first. The rendered release folders belong to the replaced data,
 * so they are removed: run rerender next (the CLI does) to make the restored live release live again.
 */
final class SiteRestorer
{
    private const array EXCLUDED = ['auth', 'locks', 'preview', 'cache', 'logs', 'exports', 'files'];
    private const int S_IFMT = 0170000;
    private const int S_IFREG = 0100000;
    private const int S_IFDIR = 0040000;

    private readonly \Closure $rename;

    /** @param ?\Closure(string, string): bool $rename the folder moves of the swap; tests make one fail */
    public function __construct(private readonly Paths $p, ?\Closure $rename = null)
    {
        $this->rename = $rename ?? static fn (string $from, string $to): bool => @rename($from, $to);
    }

    /**
     * @return bool whether the site's own data/users.json was kept (it always is when the site has one: a backup must not
     *              let back in people removed since; on a fresh site the backup's copy is used)
     * @throws \RuntimeException with a person-readable reason; nothing is written when validation fails
     */
    public function restore(string $zipPath, bool $replace = false): bool
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('The zip extension is not installed; upload data/ (with data/files/) and public_html/media/ by FTP instead.');
        }
        if (is_file($this->p->data . '/installed') && !$replace) {
            throw new \RuntimeException('This site is already installed; pass --replace to overwrite its content with the backup.');
        }
        $zip = new \ZipArchive();
        if (!is_file($zipPath) || $zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('The file is not a readable zip file.');
        }
        try {
            $files = $this->validate($zip);
            return (new PublishLock($this->p))->run(fn (): bool => (new WriteLock($this->p))->run(fn (): bool => $this->extract($zip, $files)));
        } catch (Busy) {
            throw new \RuntimeException('A publish is running; try again in a moment.');
        } finally {
            $zip->close();
        }
    }

    /**
     * Each entry is checked in this order; the first failing check gives the message: readable name, safe name,
     * allowed place, regular file or folder. Then no path may be both a file and a folder, and manifest.json must
     * be there.
     *
     * @return array<string, int> entry name => index, files only
     * @throws \RuntimeException
     */
    private function validate(\ZipArchive $zip): array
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

    /** Caller holds the publish and the write lock. @param array<string, int> $files @return bool users.json kept */
    private function extract(\ZipArchive $zip, array $files): bool
    {
        $data = $this->p->data;
        self::mkdir($data);
        $stage = "$data/restore.tmp." . bin2hex(random_bytes(6));
        $old = "$data/restore-old.tmp." . bin2hex(random_bytes(6));
        $swapped = false;
        try {
            self::mkdir($stage);
            foreach ($files as $name => $index) {
                if (str_starts_with($name, 'data/')) {
                    $this->write($zip, $index, $stage, substr($name, 5));
                }
            }
            foreach ($files as $name => $index) {
                if (str_starts_with($name, 'media/')) {
                    $this->write($zip, $index, $this->p->media(), substr($name, 6));
                }
            }
            // Private downloads are added to the site's own; data/files/ is not a staged item, so the swap leaves it alone.
            foreach ($files as $name => $index) {
                if (str_starts_with($name, 'files/')) {
                    $this->write($zip, $index, $this->p->files(), substr($name, 6));
                }
            }
            $kept = $this->keepUsers($stage);
            $this->swap($stage, $old);
            $swapped = true;
            if (!is_file("$data/.htaccess")
                && @file_put_contents("$data/.htaccess", Installer::DENY_ALL) !== strlen(Installer::DENY_ALL)) {
                // data/ may sit under the web root: never leave it servable.
                throw new \RuntimeException('Cannot write data/.htaccess.');
            }
            $this->removeRenderedReleases();
            return $kept;
        } finally {
            Fs::removeTree($stage);
            // After a failed swap $old is empty once everything went back; if not, it holds the site's data.
            if ($swapped || !is_dir($old) || (scandir($old) ?: []) === ['.', '..']) {
                Fs::removeTree($old);
            }
        }
    }

    /** The site's users.json survives a restore, so nobody removed since the backup gets back in. */
    private function keepUsers(string $stage): bool
    {
        $current = $this->p->data . '/users.json';
        if (!is_file($current) || is_link($current)) {
            return false;
        }
        $bytes = @file_get_contents($current);
        if ($bytes === false || @file_put_contents("$stage/users.json", $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('Cannot keep data/users.json.');
        }
        return true;
    }

    /**
     * The staged top-level items replace the site's, one rename each; the site's wait in $old. On a failed move
     * everything done so far is undone. When that fails too, $old stays and the error names it.
     */
    private function swap(string $stage, string $old): void
    {
        $data = $this->p->data;
        $rename = $this->rename;
        self::mkdir($old);
        $moved = [];    // site items now in $old
        $placed = [];   // staged items now in data/
        try {
            foreach (array_diff(scandir($stage) ?: [], ['.', '..']) as $item) {
                if (file_exists("$data/$item") || is_link("$data/$item")) {
                    if (!$rename("$data/$item", "$old/$item")) {
                        throw new \RuntimeException("Cannot replace data/$item.");
                    }
                    $moved[] = $item;
                }
                if (!$rename("$stage/$item", "$data/$item")) {
                    throw new \RuntimeException("Cannot move data/$item into place.");
                }
                $placed[] = $item;
            }
        } catch (\Throwable $e) {
            $undone = true;
            foreach (array_reverse($placed) as $item) {
                $undone = $rename("$data/$item", "$stage/$item") && $undone;
            }
            foreach (array_reverse($moved) as $item) {
                $undone = $rename("$old/$item", "$data/$item") && $undone;
            }
            if (!$undone) {
                throw new \RuntimeException($e->getMessage() . ' The site\'s previous data could not all be put back: what is missing from data/ is in data/' . basename($old) . '/.', 0, $e);
            }
            throw new \RuntimeException($e->getMessage() . ' Nothing was changed in data/ (files/ of the backup may already have been added to data/files/).', 0, $e);
        }
    }

    /** @param list<string> $segments the path below files/: a folder files/<media id>, or a file in it */
    private static function privatePathAllowed(array $segments, bool $isFile): bool
    {
        return match (count($segments)) {
            1 => !$isFile && preg_match('/^m_[0-9a-f]{12}$/D', $segments[0]) === 1,
            2 => $isFile && SiteExporter::privateFileAllowed($segments[0], $segments[1]),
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

    /** One file of the backup at $root/$rel; refuses to write through a symlink that is already on the disk. */
    private function write(\ZipArchive $zip, int $index, string $root, string $rel): void
    {
        self::mkdir($root);
        $dir = $root;
        $parts = explode('/', $rel);
        $file = array_pop($parts);
        foreach ($parts as $part) {
            $dir .= "/$part";
            if (is_link($dir)) {
                throw new \RuntimeException('A folder of the site is a symlink; the backup is not written through it.');
            }
            self::mkdir($dir);
        }
        $target = "$dir/$file";
        if (is_link($target) || is_dir($target)) {
            throw new \RuntimeException('A file of the backup would replace a symlink or a folder of the site.');
        }
        $in = $zip->getStream((string) $zip->getNameIndex($index, \ZipArchive::FL_UNCHANGED));
        $tmp = "$dir/.$file.tmp." . bin2hex(random_bytes(6));
        $out = $in === false ? false : @fopen($tmp, 'x');
        try {
            if ($in === false || $out === false || stream_copy_to_stream($in, $out) === false) {
                throw new \RuntimeException('Cannot write a file of the backup.');
            }
        } finally {
            is_resource($in) && fclose($in);
            is_resource($out) && fclose($out);
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write a file of the backup.');
        }
    }

    /**
     * The release folders were rendered from the data just replaced (and a backup's release ids may name other
     * content), so none can be trusted any more; rerender renders the live release afresh.
     */
    private function removeRenderedReleases(): void
    {
        $dir = $this->p->public . '/releases';
        foreach (array_merge(glob("$dir/r_*", GLOB_NOSORT) ?: [], glob("$dir/.r_*.tmp.*", GLOB_NOSORT) ?: []) as $release) {
            if (preg_match('/^(r_[0-9]{4,}|\.r_[0-9]{4,}\.tmp\.[0-9a-f]+)$/D', basename($release)) === 1) {
                Fs::removeTree($release);
            }
        }
    }

    /** The entry name as shown in an error: printable, at most 200 bytes. */
    private static function shown(string $name): string
    {
        $clean = (string) preg_replace('/[\x00-\x1f\x7f]/', '?', $name);
        return strlen($clean) > 200 ? substr($clean, 0, 200) . '…' : $clean;
    }

    private static function mkdir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create a folder for the backup.');
        }
    }
}
