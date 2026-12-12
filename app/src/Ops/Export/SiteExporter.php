<?php

declare(strict_types=1);

namespace ChatCms\Ops\Export;

use ChatCms\Actor;
use ChatCms\Auth\AuthStore;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Ids;
use ChatCms\Media\DownloadExtensions;
use ChatCms\Paths;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\WriteLock;

/**
 * Backups (export_site, cms backup): a zip in data/exports/ with
 *   data/…         data/ without auth/, locks/, preview/, cache/, logs/ and exports/ (secrets, locks, derived files)
 *   media/…        public_html/media/ without dotfiles (.staging/, the shipped .htaccess), only while its files
 *                  take at most export_max_media_bytes
 *   files/<id>/<name>  the listed downloads of data/files/ (private; dotfolders such as .staging are skipped, and
 *                  so is any name the restorer would refuse); with media/ they count toward export_max_media_bytes
 *                  and are left out together
 *   manifest.json  {created_at, release, media_included, media_store}
 * With media.storage.driver 's3' the media and listed downloads are in the bucket: the zip holds data/ and the
 * manifest only (media_included false, media_store 's3'; export_max_media_bytes is not consulted). Otherwise
 * media_store is 'local' (driver local with media.storage set included).
 * Symlinks are never followed; under data/ only names the site writes are taken (see dataNameAllowed(): no
 * dotfiles such as data/.htaccess, no temp files of interrupted writes, nothing executable). The three newest
 * exports are kept; clean-up deletes any export after 24 hours.
 *
 * Download links: AuthStore kind 'export_links', keyed by the secret url_token, 15 minutes, bound to the actor
 * who asked; claimDownload() uses one up.
 */
final class SiteExporter
{
    public const int LINK_TTL = 900;
    private const string KIND = 'export_links';
    private const array EXCLUDED = ['auth', 'locks', 'preview', 'cache', 'logs', 'exports', 'files'];
    private const string FILE = '/^export-\d{8}-\d{6}-[0-9a-f]{8}\.zip$/D';
    private const string TOKEN = '/^[0-9a-f]{64}$/D';
    private const int KEEP = 3;

    /**
     * A name the site itself writes under data/: folders are letters, digits, '_' and '-'; files may add a .json
     * or .log extension (installed, live-mode, r_0001.json, audit-2026.log). The restorer refuses anything else.
     */
    public static function dataNameAllowed(string $name, bool $isFile): bool
    {
        return preg_match($isFile ? '/^[A-Za-z0-9_-]+(\.(json|log))?$/D' : '/^[A-Za-z0-9_-]+$/D', $name) === 1;
    }

    /** A private download as the site stores it: files/<media id>/<stored name>. Export writes and restore accepts exactly this. */
    public static function privateFileAllowed(string $id, string $name): bool
    {
        return Ids::isMediaId($id) && DownloadExtensions::servableName($name);
    }

    private readonly \Closure $zipAvailable;

    /** @param ?\Closure(): bool $zipAvailable tests replace the ext-zip check */
    public function __construct(
        private readonly Paths $paths,
        private readonly Config $config,
        private readonly ManifestStore $manifests,
        private readonly AuthStore $store,
        private readonly Clock $clock,
        ?\Closure $zipAvailable = null,
    ) {
        $this->zipAvailable = $zipAvailable ?? static fn (): bool => class_exists(\ZipArchive::class);
    }

    /** ext-zip is loaded. */
    public function available(): bool
    {
        return ($this->zipAvailable)();
    }

    /** The folder exports are written to. */
    public function dir(): string
    {
        return $this->paths->data . '/exports';
    }

    /**
     * Builds a zip under the write lock, so no save lands half-way through (a consistent snapshot).
     *
     * @return array{file:string, bytes:int, media_included:bool, media_bytes:int, media_store:'s3'|'local'} file is the name only;
     *         media_bytes is 0 when media_store is 's3'
     */
    public function build(): array
    {
        if (!$this->available()) {
            throw new \RuntimeException('The zip extension is not installed');
        }
        $p = $this->paths;
        return (new WriteLock($p))->run(function () use ($p): array {
            $dir = $this->dir();
            if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create the exports folder');
            }
            $data = self::files($p->data, self::EXCLUDED, true);
            $inBucket = $this->config->storage?->isS3() === true;
            $media = !$inBucket && is_dir($p->media()) ? self::files($p->media(), [], false) : [];
            $private = !$inBucket && is_dir($p->files()) ? self::privateFiles(self::files($p->files(), [], false)) : [];
            $mediaBytes = self::bytes($media) + self::bytes($private);
            $withMedia = !$inBucket && $mediaBytes <= $this->config->exportMaxMediaBytes;
            $store = $inBucket ? 's3' : 'local';

            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $name = 'export-' . $now->format('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
            $folders = ['data' => $data] + ($withMedia ? ['media' => $media, 'files' => $private] : []);
            $manifest = ['created_at' => $now->format('Y-m-d\TH:i:s\Z'), 'release' => $this->manifests->currentId(), 'media_included' => $withMedia, 'media_store' => $store];
            self::writeZip("$dir/$name", $folders, $manifest);
            $this->pruneExports($name);
            return ['file' => $name, 'bytes' => (int) filesize("$dir/$name"), 'media_included' => $withMedia, 'media_bytes' => $mediaBytes, 'media_store' => $store];
        });
    }

    /** @param array<string, string> $files relative path => absolute path */
    private static function bytes(array $files): int
    {
        $sum = 0;
        foreach ($files as $abs) {
            $sum += (int) filesize($abs);
        }
        return $sum;
    }

    /**
     * Writes the zip next to $target and renames it into place, so a failed export leaves no partial file.
     *
     * @param array<string, array<string, string>> $folders zip folder => (relative path => absolute path)
     * @param array<string, mixed> $manifest
     */
    private static function writeZip(string $target, array $folders, array $manifest): void
    {
        $tmp = "$target.tmp." . bin2hex(random_bytes(6));
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('Cannot create the export file');
        }
        try {
            foreach ($folders as $folder => $files) {
                foreach ($files as $rel => $abs) {
                    self::add($zip, $abs, "$folder/$rel");
                }
            }
            if (!$zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n")) {
                throw new \RuntimeException('Cannot write the export file');
            }
            // The files are read here, still under the caller's write lock.
            if (!$zip->close() || !@rename($tmp, $target)) {
                throw new \RuntimeException('Cannot write the export file');
            }
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    /**
     * A one-time download link for an export, for $a only.
     *
     * @return array{download_id:string, url_token:string, expires_at:string}
     */
    public function issueDownload(Actor $a, string $file): array
    {
        if (preg_match(self::FILE, $file) !== 1 || !is_file($this->dir() . "/$file")) {
            throw new \InvalidArgumentException('Unknown export file');
        }
        $token = bin2hex(random_bytes(32));
        $downloadId = bin2hex(random_bytes(16));
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()->getTimestamp() + self::LINK_TTL);
        $this->store->put(self::KIND, $token, ['download_id' => $downloadId, 'file' => $file, 'actor' => $a->id, 'used' => false, 'expires_at' => $expiresAt], self::LINK_TTL);
        return ['download_id' => $downloadId, 'url_token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * Uses the link up and returns the zip's absolute path. Null when the link is unknown, expired, used, or
     * another user's (which leaves it usable for its owner).
     */
    public function claimDownload(string $token, string $actorId): ?string
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $claimed = null;
        $this->store->updateExisting(self::KIND, $token, function (array $rec) use ($actorId, &$claimed): array {
            if (($rec['actor'] ?? null) === $actorId && ($rec['used'] ?? true) === false) {
                $claimed = $rec;
                $rec['used'] = true;
            }
            return $rec;
        }, max(1, $this->secondsLeft($this->store->get(self::KIND, $token))));
        if ($claimed === null) {
            return null;
        }
        $this->store->delete(self::KIND, $token);
        return $this->path($claimed);
    }

    /** Like claimDownload(), but leaves the link as it is (HEAD requests, link checkers). */
    public function checkDownload(string $token, string $actorId): ?string
    {
        if (preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        $rec = $this->store->get(self::KIND, $token);
        if ($rec === null || ($rec['actor'] ?? null) !== $actorId || ($rec['used'] ?? true) !== false) {
            return null;
        }
        return $this->path($rec);
    }

    /** @param array<mixed> $rec */
    private function path(array $rec): ?string
    {
        $file = $rec['file'] ?? null;
        if (!is_string($file) || preg_match(self::FILE, $file) !== 1) {
            return null;
        }
        $path = $this->dir() . "/$file";
        return is_file($path) && !is_link($path) ? $path : null;
    }

    /** @param ?array<mixed> $rec */
    private function secondsLeft(?array $rec): int
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', (string) ($rec['expires_at'] ?? ''), new \DateTimeZone('UTC'));
        return $d === false ? 0 : $d->getTimestamp() - $this->clock->now()->getTimestamp();
    }

    /** Keeps $new and the newest KEEP - 1 other exports (names start with their time); other files are not touched. */
    private function pruneExports(string $new): void
    {
        $others = array_values(array_filter(
            scandir($this->dir()) ?: [],
            static fn (string $f): bool => $f !== $new && preg_match(self::FILE, $f) === 1,
        ));
        sort($others, SORT_STRING);
        foreach (array_slice($others, 0, max(0, count($others) - (self::KEEP - 1))) as $old) {
            @unlink($this->dir() . "/$old");
        }
    }

    /**
     * @param array<string, string> $files relative path => absolute path
     * @return array<string, string> only <media id>/<stored name> files
     */
    private static function privateFiles(array $files): array
    {
        return array_filter($files, static function (string $rel): bool {
            $parts = explode('/', $rel);
            return count($parts) === 2 && self::privateFileAllowed($parts[0], $parts[1]);
        }, ARRAY_FILTER_USE_KEY);
    }

    private static function add(\ZipArchive $zip, string $abs, string $entry): void
    {
        if (!$zip->addFile($abs, $entry)) {
            throw new \RuntimeException('Cannot add a file to the export');
        }
    }

    /**
     * Regular files under $root, relative path => absolute path, sorted. Symlinks, names starting with '.' and
     * *.tmp.* names are skipped, as are the top-level names in $exclude and, with $dataNames, every name
     * dataNameAllowed() refuses.
     *
     * @param list<string> $exclude
     * @return array<string, string>
     */
    private static function files(string $root, array $exclude, bool $dataNames, string $rel = ''): array
    {
        $out = [];
        $names = scandir($rel === '' ? $root : "$root/$rel");
        if ($names === false) {
            throw new \RuntimeException('Cannot read a folder for the export');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || str_contains($name, '.tmp.') || $name[0] === '.'
                || ($rel === '' && in_array($name, $exclude, true))) {
                continue;
            }
            $r = $rel === '' ? $name : "$rel/$name";
            $abs = "$root/$r";
            if (is_link($abs)) {
                continue;
            }
            if (is_dir($abs)) {
                if (!$dataNames || self::dataNameAllowed($name, false)) {
                    $out += self::files($root, $exclude, $dataNames, $r);
                }
            } elseif (is_file($abs) && (!$dataNames || self::dataNameAllowed($name, true))) {
                $out[$r] = $abs;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }
}
