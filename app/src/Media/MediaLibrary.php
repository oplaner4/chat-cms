<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Draft\DraftService;
use ChatCms\Error\Conflict;
use ChatCms\Error\Forbidden;
use ChatCms\Error\InvalidId;
use ChatCms\Error\MediaInUse;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotFound;
use ChatCms\Error\ValidationFailed;
use ChatCms\Fs;
use ChatCms\Ids;
use ChatCms\Media\S3\IncomingObject;
use ChatCms\Media\S3\S3Store;
use ChatCms\Paths;
use ChatCms\Role;
use ChatCms\Store\AuditLog;
use ChatCms\Store\EntryStore;
use ChatCms\Store\EntryVersion;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\WriteLock;
use Nyholm\Psr7\Stream;
use Psr\Http\Message\StreamInterface;

/**
 * The media library: files live in the MediaStore (public_html/media/<id>/ and, for listed downloads, data/files/<id>/
 * on local disk, or the bucket of media.storage), their entries (built-in type `media`) in the shared draft. URLs
 * returned here are /media/... behind the public base of media.storage (site-relative without one), or
 * /_files/<id>/<name> for a listed download.
 */
final class MediaLibrary
{
    private const string TYPE = 'media';

    public function __construct(
        private Paths $p,
        private MediaStore $store,
        private MediaUrl $urls,
        private MediaProcessor $proc,
        private DraftService $draft,
        private ManifestStore $m,
        private EntryStore $e,
        private MediaReferences $refs,
        private WriteLock $lock,
        private AuditLog $audit,
        private Clock $clock,
        /** @var (\Closure(): string)|null a source of candidate ids; only tests set it, otherwise random */
        private ?\Closure $idSource = null,
        private Intake $intake = new Intake(),
        /** the bucket direct uploads arrive in (access 'direct'); null otherwise, and addObject() is refused */
        private ?S3Store $direct = null,
    ) {
    }

    /**
     * The same as addStream() for bytes already in memory (a small import or a test).
     * @throws MediaRejected|ValidationFailed
     */
    public function add(Actor $a, string $bytes, string $alt, ?string $caption = null, string $source = 'upload', ?string $sourceHost = null, ?string $fileName = null): AddResult
    {
        return $this->addStream($a, Stream::create($bytes), $fileName, $alt, $caption, $source, $sourceHost);
    }

    /**
     * Writes the body to disk in a fresh staging folder (hashing it on the way) and processes it. Under the write lock:
     * dedupes by hash, else picks a new id and reserves it by renaming the staging folder to the id. Then, with no lock
     * held (a bucket may take minutes), the store takes the folder; then, under the lock again, the entry goes into the
     * draft (the stored files are removed when that fails).
     * @param ?int $declaredBytes the length the sender announced
     * @param ?\Closure(): void $onProgress called now and then while bytes arrive and while the store takes them
     * @throws MediaRejected|ValidationFailed
     * @throws \RuntimeException when the upload cannot be written or stored (a StorageError when the bucket refused);
     *         the staging folder is gone then
     */
    public function addStream(
        Actor $a,
        StreamInterface $body,
        ?string $fileName,
        string $alt,
        ?string $caption = null,
        string $source = 'upload',
        ?string $sourceHost = null,
        ?int $declaredBytes = null,
        ?\Closure $onProgress = null,
    ): AddResult {
        $alt = trim($alt);
        $caption = $caption === null || trim($caption) === '' ? null : trim($caption);
        $staging = $this->newStaging($this->proc->isListedDownload($fileName));
        // Touching the folder keeps the hourly clean-up (which takes folders untouched for an hour) off it.
        $tick = static function () use (&$staging, $onProgress): void {
            if (is_dir($staging)) {
                @touch($staging);
            }
            if ($onProgress !== null) {
                $onProgress();
            }
        };
        try {
            $incoming = "$staging/.incoming";
            $got = $this->intake->write($body, $incoming, $this->proc->maxBytes(), $declaredBytes, $tick);
            $pm = $this->proc->process(new IncomingFile($incoming, $fileName, $got['size'], $got['sha256'], $got['md5']), $staging);
            $errors = DraftService::mediaTextErrors($pm->mime, $alt, $caption);
            if ($errors !== []) {
                throw new ValidationFailed($errors);
            }
            $details = ['source' => $source] + ($sourceHost !== null ? ['host' => $sourceHost] : []);
            $reserved = $this->lock->run(function () use ($a, $pm, &$staging, $details): AddResult|string {
                // With a bucket, dedupe() and newId() send a few small LIST requests (one id's folder each) under the
                // lock: accepted, unlike the whole-bucket listing of the sweep, which runs before the lock.
                return $this->dedupe($a, $pm->sha256, $pm->md5, $pm->private, $pm->warnings, $details) ?? $this->reserve($staging);
            });
            if ($reserved instanceof AddResult) {
                return $reserved;
            }
            $this->store->put($reserved, $pm->private ? MediaTier::Private : MediaTier::Public, $staging, $tick);
            return $this->enterLocked($a, $reserved, $pm, $alt, $caption, $details);
        } finally {
            if (is_dir($staging)) {
                Fs::removeTree($staging);
            }
        }
    }

    /**
     * A direct upload (`access: direct`) becomes media: the object the browser put under `incoming/` is checked, then,
     * under the write lock, deduped or given a new id reserved by an empty folder of that name in the tier's staging
     * location. With no lock held, its files are copied (or, for an image, encoded and put) to their final keys; then
     * the entry goes into the draft under the lock again. When storing or entering fails, the objects of the new id
     * are removed. The incoming object is deleted in every outcome (a failure to delete it is left to the sweep).
     * @param ?\Closure(): void $onProgress called now and then while the files are stored
     * @throws MediaRejected|ValidationFailed
     * @throws S3\StorageError when the bucket refused; nothing is entered then
     * @throws \LogicException when the site is not in `direct` mode
     */
    public function addObject(Actor $a, IncomingObject $in, string $alt, ?string $caption = null, ?\Closure $onProgress = null): AddResult
    {
        $direct = $this->direct ?? throw new \LogicException('Direct uploads need media.storage with access direct');
        $folder = null;
        try {
            $checked = $this->proc->check($in);
            $alt = trim($alt);
            $caption = $caption === null || trim($caption) === '' ? null : trim($caption);
            $errors = DraftService::mediaTextErrors($checked->mime, $alt, $caption);
            if ($errors !== []) {
                throw new ValidationFailed($errors);
            }
            $details = ['source' => 'upload', 'direct' => true];
            $reserved = $this->lock->run(function () use ($a, $in, $checked, $details, &$folder): AddResult|string {
                return $this->dedupe($a, $in->sha256, $in->md5, $checked->private, [], $details) ?? $this->reserveFolder($checked->private, $folder);
            });
            if ($reserved instanceof AddResult) {
                return $reserved;
            }
            $pm = $this->storeObject($direct, $reserved, $checked, $in, (string) $folder, $onProgress);
            return $this->enterLocked($a, $reserved, $pm, $alt, $caption, $details);
        } finally {
            if ($folder !== null && is_dir($folder)) {
                Fs::removeTree($folder);
            }
            try {
                $direct->dropIncoming($in->key);
            } catch (\Throwable) {
                // the sweep of incoming/ takes it
            }
        }
    }

    /**
     * Writes the files of the checked direct upload as media `$id`, with no lock held; on failure removes what was
     * written. Touching the reserved folder keeps the hourly clean-up off it.
     */
    private function storeObject(S3Store $direct, string $id, CheckedUpload $checked, IncomingObject $in, string $folder, ?\Closure $onProgress): ProcessedMedia
    {
        $tick = static function () use ($folder, $onProgress): void {
            if (is_dir($folder)) {
                @touch($folder);
            }
            if ($onProgress !== null) {
                $onProgress();
            }
        };
        $tier = $checked->private ? MediaTier::Private : MediaTier::Public;
        try {
            return $this->proc->finish($checked, $direct->sink($id, $tier, $in, $tick));
        } catch (\Throwable $t) {
            $this->unstore($id);
            throw $t;
        }
    }

    /**
     * A new id, reserved until the upload ends by the empty folder `<staging of the tier>/<id>` (idTaken() looks
     * there); `$folder` is set to it. Caller holds the write lock.
     */
    private function reserveFolder(bool $private, ?string &$folder): string
    {
        $id = $this->newId();
        $path = ($private ? $this->p->filesStaging() : $this->p->mediaStaging()) . "/$id";
        if (!@mkdir($path, $private ? 0770 : 0775, true)) {
            throw new \RuntimeException('Cannot reserve a media id');
        }
        $folder = $path;
        return $id;
    }

    private function newStaging(bool $private): string
    {
        $staging = ($private ? $this->p->filesStaging() : $this->p->mediaStaging()) . '/' . bin2hex(random_bytes(8));
        if (!@mkdir($staging, $private ? 0770 : 0775, true) && !is_dir($staging)) {
            throw new \RuntimeException('Cannot create a media staging folder');
        }
        return $staging;
    }

    /**
     * The stored media with the same bytes, its entry put back into the draft when it was removed; null when none.
     * Caller holds the write lock.
     * @param list<string> $warnings
     * @param array<string,mixed> $details
     */
    private function dedupe(Actor $a, ?string $sha256, string $md5, bool $private, array $warnings, array $details): ?AddResult
    {
        $dup = $this->findDuplicate($sha256, $md5, $private);
        if ($dup === null) {
            return null;
        }
        if (!$this->draft->mediaExists($dup->id)) {
            $this->draft->putMedia($a, $dup->id, $dup->data, null, 'media.restore', true, $details);
        }
        return new AddResult($dup->id, true, $warnings);
    }

    /**
     * A new id, reserved until the upload ends by renaming its staging folder to it (newId() skips staging folders of
     * that name), so no other upload picks it while this one is stored outside the lock. Caller holds the write lock.
     */
    private function reserve(string &$staging): string
    {
        $id = $this->newId();
        $reserved = dirname($staging) . "/$id";
        if (!@rename($staging, $reserved)) {
            throw new \RuntimeException('Cannot reserve a media id');
        }
        $staging = $reserved;
        return $id;
    }

    /**
     * enter() under the write lock; when the lock itself fails (enter() never ran), removes what was stored too.
     * @param array<string,mixed> $details
     */
    private function enterLocked(Actor $a, string $id, ProcessedMedia $pm, string $alt, ?string $caption, array $details): AddResult
    {
        $entered = false;
        try {
            return $this->lock->run(function () use ($a, $id, $pm, $alt, $caption, $details, &$entered): AddResult {
                $entered = true;
                return $this->enter($a, $id, $pm, $alt, $caption, $details);
            });
        } catch (\Throwable $t) {
            if (!$entered) {
                $this->unstore($id);
            }
            throw $t;
        }
    }

    /**
     * Puts the entry of the stored media into the draft; when that fails, removes what was stored. Caller holds the
     * write lock.
     * @param array<string,mixed> $details
     */
    private function enter(Actor $a, string $id, ProcessedMedia $pm, string $alt, ?string $caption, array $details): AddResult
    {
        try {
            $this->draft->putMedia($a, $id, self::entryData($id, $pm, $alt, $caption), null, 'media.add', true, $details);
        } catch (\Throwable $t) {
            // A fresh id cannot be referenced yet, unless the draft was already saved before the failure.
            if (!$this->draft->mediaExists($id)) {
                $this->unstore($id);
            }
            throw $t;
        }
        return new AddResult($id, false, $pm->warnings);
    }

    /** Removes a fresh upload's stored files after a failure, swallowing an error of its own. */
    private function unstore(string $id): void
    {
        try {
            // Only the store that took the put: with driver local, no request to the bucket.
            $this->store instanceof BothStores ? $this->store->removeMain($id) : $this->store->remove($id);
        } catch (\Throwable) {
            // the original failure is the one to report; the sweep finds what is left
        }
    }

    /**
     * @return list<array{id:string, url:string, mime:string, width:?int, height:?int, bytes:int, alt:string, caption:?string, version:int, at:string}>
     *         media in the draft, most recently changed first
     */
    public function list(int $limit = 100, int $offset = 0): array
    {
        $draft = $this->m->draft();
        $rows = [];
        foreach ($draft->entries as $key => $v) {
            [$type, $id] = explode('/', (string) $key, 2) + [1 => ''];
            if ($type !== self::TYPE || !Ids::isMediaId($id)) {
                continue;
            }
            $rows[] = [$draft->changedAt[(string) $key] ?? 0, $id, (int) $v];
        }
        usort($rows, static fn (array $x, array $y): int => [$y[0], $x[1]] <=> [$x[0], $y[1]]);
        $out = [];
        foreach (array_slice($rows, max(0, $offset), max(0, $limit)) as [, $id, $v]) {
            $entry = $this->e->get(self::TYPE, $id, $v);
            if ($entry !== null) {
                $out[] = $this->summary($entry);
            }
        }
        return $out;
    }

    /**
     * @return array{id:string, url:string, mime:string, width:?int, height:?int, bytes:int, alt:string, caption:?string, version:int, at:string,
     *               variants:array<int,string>, used_in_draft:list<string>, used_live:list<string>}
     * @throws NotFound|InvalidId
     */
    public function get(string $id): array
    {
        Ids::mediaId($id);
        $entry = $this->draft->get(self::TYPE, $id);
        $variants = [];
        foreach ((array) ($entry->data['variants'] ?? []) as $w => $file) {
            $variants[(int) $w] = $this->urls->variant((string) $file);
        }
        ksort($variants);
        return $this->summary($entry) + [
            'variants' => $variants,
            'used_in_draft' => $this->refs->inDraft($id),
            'used_live' => $this->refs->inLive($id),
        ];
    }

    /**
     * Changes alt text and/or caption. null keeps the current value; an empty caption removes it.
     * @throws Conflict|ValidationFailed|NotFound|InvalidId
     */
    public function update(Actor $a, string $id, int $baseVersion, ?string $alt, ?string $caption): int
    {
        Ids::mediaId($id);
        return $this->lock->run(function () use ($a, $id, $baseVersion, $alt, $caption): int {
            $data = $this->draft->get(self::TYPE, $id)->data;
            if ($alt !== null) {
                $data['alt'] = trim($alt);
            }
            if ($caption !== null) {
                if (trim($caption) === '') {
                    unset($data['caption']);
                } else {
                    $data['caption'] = trim($caption);
                }
            }
            return $this->draft->putMedia($a, $id, $data, $baseVersion, 'media.update', true);
        });
    }

    /**
     * Removes the media from the draft only; files and versions stay.
     * @throws MediaInUse|NotFound|InvalidId
     */
    public function delete(Actor $a, string $id): void
    {
        Ids::mediaId($id);
        $this->lock->run(function () use ($a, $id): void {
            if (!$this->draft->mediaExists($id)) {
                throw new NotFound("media/$id (not in the draft)");
            }
            $usedBy = $this->refs->inDraft($id);
            if ($usedBy !== []) {
                throw new MediaInUse($id, $usedBy);
            }
            $this->draft->removeMedia($a, $id, 'media.delete', true);
        });
    }

    /**
     * Publisher only. Without $confirm reports the impact and changes nothing; with it refuses while the
     * draft uses the media, else removes the draft entry and then the folder media/<id>/.
     * @return array{purged:bool, live_affected:bool, releases:list<string>, versions:list<string>, used_in_draft:list<string>}
     * @throws Forbidden|MediaInUse|NotFound|InvalidId
     */
    public function purge(Actor $a, string $id, bool $confirm): array
    {
        if (!$a->role->allows(Role::Publisher)) {
            throw new Forbidden(Role::Publisher);
        }
        Ids::mediaId($id);
        return $this->lock->run(function () use ($a, $id, $confirm): array {
            $stored = $this->store instanceof BothStores ? $this->store->heldAnywhere($id) : $this->store->tierOf($id) !== null;
            $known = $this->draft->mediaExists($id) || $stored;
            if (!$known) {
                throw new NotFound("media/$id");
            }
            $impact = [
                'live_affected' => $this->refs->inLive($id) !== [],
                'releases' => $this->refs->inReleases($id),
                'versions' => $this->refs->inVersions($id),
                'used_in_draft' => $this->refs->inDraft($id),
            ];
            if (!$confirm) {
                return ['purged' => false] + $impact;
            }
            if ($impact['used_in_draft'] !== []) {
                throw new MediaInUse($id, $impact['used_in_draft']);
            }
            $this->draft->removeMedia($a, $id, 'media.purge_entry', true);
            try {
                if ($stored) {
                    $this->store->remove($id);
                }
            } finally {
                // Audited even when a store failed (a bucket outage): the entry is gone and a copy may be; a retry
                // sees what is left and finishes.
                $this->audit->append($a, 'media.purge', ['id' => $id] + $impact);
            }
            return ['purged' => true] + $impact;
        });
    }

    /** The fewest seconds between two sweeps (sweepAbandoned lists every stored id): 0 when listing costs nothing. */
    public function sweepEvery(): int
    {
        return $this->store->sweepEvery();
    }

    /**
     * Deletes media never referenced by any non-media version whose first version is older than 7 days
     * (also removing it from the draft), and clears stale staging folders (older than 1 hour). The store is listed
     * before the write lock is taken (a bucket listing may take long, and chat saves wait for the lock); each listed
     * id is then judged under the lock by what the references and entries say at that moment.
     * @return list<string> swept ids
     * @throws S3\StorageError when the bucket cannot be listed: nothing is swept then
     */
    public function sweepAbandoned(): array
    {
        $stored = $this->store->stored();
        return $this->lock->run(function () use ($stored): array {
            $cutoff = $this->clock->now()->modify('-7 days');
            $referenced = $this->refs->everReferenced();
            $swept = [];
            foreach ($stored as $name => $storedAt) {
                $name = (string) $name;
                if (isset($referenced[$name]) || !$this->abandoned($name, $storedAt, $cutoff)) {
                    continue;
                }
                $this->draft->removeMedia(null, $name, 'media.sweep', true);
                try {
                    $this->store->remove($name);
                } catch (\RuntimeException) {
                    continue;   // one stuck folder must not stop the sweep; the next run tries again
                }
                $swept[] = $name;
            }
            $this->clearStaleStaging();
            return $swept;
        });
    }

    /** Whether an unreferenced media folder is old enough to sweep. */
    private function abandoned(string $id, int $storedAt, \DateTimeImmutable $cutoff): bool
    {
        $versions = $this->e->versions(self::TYPE, $id);
        if ($versions === []) {
            // Orphan folder without any entry: judged by the file system's own time, not the injected clock.
            return $storedAt < time() - 7 * 86400;
        }
        // The latest version: media brought back by a re-upload gets a fresh 7 days.
        try {
            $latest = $this->e->get(self::TYPE, $id, $versions[count($versions) - 1]);
            $created = $latest === null ? null : new \DateTimeImmutable($latest->meta->at);
        } catch (\Throwable) {
            $created = null;   // unreadable or malformed: keep it and carry on
        }
        return $created !== null && $created < $cutoff;
    }

    /**
     * Removes staging folders untouched for 1 hour, in both staging locations (an upload in progress touches its own
     * now and then).
     */
    public function clearStaleStaging(): void
    {
        $this->lock->run(function (): void {
            $old = time() - 3600;
            foreach ([$this->p->mediaStaging(), $this->p->filesStaging()] as $staging) {
                foreach (is_dir($staging) ? (scandir($staging) ?: []) : [] as $name) {
                    $path = "$staging/$name";
                    if ($name !== '.' && $name !== '..' && !is_link($path) && is_dir($path) && (int) filemtime($path) < $old) {
                        Fs::removeTree($path);
                    }
                }
            }
        });
    }

    /**
     * A stored media entry in the same tier (checked or private) with these hashes whose folder still exists (a purged id is never reused);
     * one in the draft wins. Caller holds the write lock.
     */
    private function findDuplicate(?string $sha256, string $md5, bool $private): ?EntryVersion
    {
        $dir = $this->p->entries() . '/' . self::TYPE;
        $found = null;
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $id) {
            if (!Ids::isMediaId($id)) {
                continue;
            }
            $versions = $this->e->versions(self::TYPE, $id);
            $latest = $versions === [] ? null : $this->e->get(self::TYPE, $id, $versions[count($versions) - 1]);
            if ($latest === null || !self::matches($latest->data, $sha256, $md5)
                || (($latest->data['store'] ?? null) === 'private') !== $private
                || $this->store->tierOf($id) === null) {
                continue;
            }
            if ($this->draft->mediaExists($id)) {
                return $latest;
            }
            $found ??= $latest;
        }
        return $found;
    }

    /**
     * One rule on every path: when both the entry and the upload have a sha256, those decide; otherwise both must
     * have an md5 and those must match (a direct upload only knows its md5).
     * @param array<string,mixed> $data the entry's data
     */
    private static function matches(array $data, ?string $sha256, string $md5): bool
    {
        if (isset($data['sha256']) && $sha256 !== null) {
            return $data['sha256'] === $sha256;
        }
        return isset($data['md5']) && $data['md5'] === $md5;
    }

    /** Caller holds the write lock. */
    private function newId(): string
    {
        for ($i = 0; $i < 100; $i++) {
            $id = $this->idSource !== null ? ($this->idSource)() : 'm_' . bin2hex(random_bytes(6));
            if (!$this->idTaken($id)) {
                return $id;
            }
        }
        throw new \RuntimeException('Cannot allocate a media id');
    }

    /**
     * An id is taken by stored media, by an entry (so a purged id is never reused) or by a staging folder of that name
     * (an upload being stored under it).
     */
    private function idTaken(string $id): bool
    {
        return file_exists($this->p->entries() . '/' . self::TYPE . "/$id")
            || file_exists($this->p->mediaStaging() . "/$id")
            || file_exists($this->p->filesStaging() . "/$id")
            || $this->store->exists($id);
    }

    /** @return array<string,mixed> */
    private static function entryData(string $id, ProcessedMedia $pm, string $alt, ?string $caption): array
    {
        $variants = [];
        foreach ($pm->variants as $w => $file) {
            $variants[(string) $w] = "$id/$file";   // int-like keys: JSON object {"800": ...}
        }
        ksort($variants);
        $data = ['file' => "$id/{$pm->file}", 'variants' => $variants, 'mime' => $pm->mime];
        if ($pm->private) {
            $data['store'] = 'private';
        }
        if ($pm->width !== null && $pm->height !== null) {
            $data['width'] = $pm->width;
            $data['height'] = $pm->height;
        }
        $data['bytes'] = $pm->bytes;
        if ($pm->sha256 !== null) {
            $data['sha256'] = $pm->sha256;
        }
        $data += ['md5' => $pm->md5, 'alt' => $alt];
        if ($caption !== null) {
            $data['caption'] = $caption;
        }
        return $data;
    }

    /** @return array{id:string, url:string, mime:string, width:?int, height:?int, bytes:int, alt:string, caption:?string, version:int, at:string} */
    private function summary(EntryVersion $e): array
    {
        $d = $e->data;
        return [
            'id' => $e->id,
            'url' => $this->urls->of($d),
            'mime' => (string) ($d['mime'] ?? ''),
            'width' => isset($d['width']) ? (int) $d['width'] : null,
            'height' => isset($d['height']) ? (int) $d['height'] : null,
            'bytes' => (int) ($d['bytes'] ?? 0),
            'alt' => (string) ($d['alt'] ?? ''),
            'caption' => isset($d['caption']) ? (string) $d['caption'] : null,
            'version' => $e->version,
            'at' => $e->meta->at,
        ];
    }
}
