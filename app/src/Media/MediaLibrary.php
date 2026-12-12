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
 * The media library: files live in public_html/media/<id>/ (listed downloads in data/files/<id>/), their entries (built-in type `media`)
 * in the shared draft. URLs returned here are site-relative (/media/..., or /_files/<id>/<name> for a listed download).
 */
final class MediaLibrary
{
    private const string TYPE = 'media';

    public function __construct(
        private Paths $p,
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
     * Writes the body to disk in a fresh staging folder (hashing it on the way), processes it, then under the write lock:
     * dedupes by hash, else moves the folder to media/<id> and puts the entry into the draft.
     * @param ?int $declaredBytes the length the sender announced
     * @param ?\Closure(): void $onProgress called now and then while bytes arrive
     * @throws MediaRejected|ValidationFailed
     * @throws \RuntimeException when the upload cannot be written or stored; the staging folder is gone then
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
        try {
            $incoming = "$staging/.incoming";
            $got = $this->intake->write($body, $incoming, $this->proc->maxBytes(), $declaredBytes, $onProgress);
            $pm = $this->proc->process(new IncomingFile($incoming, $fileName, $got['size'], $got['sha256'], $got['md5']), $staging);
            $errors = DraftService::mediaTextErrors($pm->mime, $alt, $caption);
            if ($errors !== []) {
                throw new ValidationFailed($errors);
            }
            $details = ['source' => $source] + ($sourceHost !== null ? ['host' => $sourceHost] : []);
            return $this->lock->run(fn (): AddResult => $this->store($a, $pm, $staging, $alt, $caption, $details));
        } finally {
            if (is_dir($staging)) {
                Fs::removeTree($staging);
            }
        }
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
     * Caller holds the write lock.
     * @param array<string,mixed> $details
     */
    private function store(Actor $a, ProcessedMedia $pm, string $staging, string $alt, ?string $caption, array $details): AddResult
    {
        $dup = $this->findDuplicate($pm->sha256, $pm->md5, $pm->private);
        if ($dup !== null) {
            if (!$this->draft->mediaExists($dup->id)) {
                $this->draft->putMedia($a, $dup->id, $dup->data, null, 'media.restore', true, $details);
            }
            return new AddResult($dup->id, true, $pm->warnings);
        }
        $id = $this->newId();
        $target = ($pm->private ? $this->p->files() : $this->p->media()) . "/$id";
        if (!@rename($staging, $target)) {
            throw new \RuntimeException('Cannot move the staged media into place');
        }
        try {
            $this->draft->putMedia($a, $id, self::entryData($id, $pm, $alt, $caption), null, 'media.add', true, $details);
        } catch (\Throwable $t) {
            // A fresh id cannot be referenced yet, unless the draft was already saved before the failure.
            if (!$this->draft->mediaExists($id)) {
                Fs::removeTree($target);
            }
            throw $t;
        }
        return new AddResult($id, false, $pm->warnings);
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
                $out[] = self::summary($entry);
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
            $variants[(int) $w] = '/media/' . $file;
        }
        ksort($variants);
        return self::summary($entry) + [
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
            $folder = $this->folderOf($id);
            $known = $this->draft->mediaExists($id) || $folder !== null;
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
            if ($folder !== null) {
                Fs::removeTree($folder);
                if (file_exists($folder)) {
                    throw new \RuntimeException("Cannot remove the media folder of $id");
                }
            }
            $this->audit->append($a, 'media.purge', ['id' => $id] + $impact);
            return ['purged' => true] + $impact;
        });
    }

    /**
     * Deletes media never referenced by any non-media version whose first version is older than 7 days
     * (also removing it from the draft), and clears stale staging folders (older than 1 hour).
     * @return list<string> swept ids
     */
    public function sweepAbandoned(): array
    {
        return $this->lock->run(function (): array {
            $cutoff = $this->clock->now()->modify('-7 days');
            $referenced = $this->refs->everReferenced();
            $swept = [];
            foreach ([$this->p->media(), $this->p->files()] as $root) {
                foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $name) {
                    if (!Ids::isMediaId($name) || isset($referenced[$name])) {
                        continue;
                    }
                    $folder = "$root/$name";
                    if (is_link($folder) || !is_dir($folder) || !$this->abandoned($name, $folder, $cutoff)) {
                        continue;
                    }
                    $this->draft->removeMedia(null, $name, 'media.sweep', true);
                    Fs::removeTree($folder);
                    $swept[] = $name;
                }
            }
            $this->clearStaleStaging();
            return $swept;
        });
    }

    /** Whether an unreferenced media folder is old enough to sweep. */
    private function abandoned(string $id, string $folder, \DateTimeImmutable $cutoff): bool
    {
        $versions = $this->e->versions(self::TYPE, $id);
        if ($versions === []) {
            // Orphan folder without any entry: judged by the file system's own time, not the injected clock.
            return (int) filemtime($folder) < time() - 7 * 86400;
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

    /** Removes staging folders older than 1 hour, in both storage locations. Caller holds the write lock. */
    private function clearStaleStaging(): void
    {
        $old = time() - 3600;
        foreach ([$this->p->mediaStaging(), $this->p->filesStaging()] as $staging) {
            foreach (is_dir($staging) ? (scandir($staging) ?: []) : [] as $name) {
                $path = "$staging/$name";
                if ($name !== '.' && $name !== '..' && !is_link($path) && is_dir($path) && (int) filemtime($path) < $old) {
                    Fs::removeTree($path);
                }
            }
        }
    }

    /**
     * A stored media entry in the same tier (checked or private) with these hashes whose folder still exists (a purged id is never reused);
     * one in the draft wins. Caller holds the write lock.
     */
    private function findDuplicate(string $sha256, string $md5, bool $private): ?EntryVersion
    {
        $dir = $this->p->entries() . '/' . self::TYPE;
        $found = null;
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $id) {
            if (!Ids::isMediaId($id) || $this->folderOf($id) === null) {
                continue;
            }
            $versions = $this->e->versions(self::TYPE, $id);
            $latest = $versions === [] ? null : $this->e->get(self::TYPE, $id, $versions[count($versions) - 1]);
            if ($latest === null || !self::matches($latest->data, $sha256, $md5)
                || (($latest->data['store'] ?? null) === 'private') !== $private) {
                continue;
            }
            if ($this->draft->mediaExists($id)) {
                return $latest;
            }
            $found ??= $latest;
        }
        return $found;
    }

    /** One rule on every path: the sha256 when the entry has one, else the md5 (direct uploads only know that). */
    private static function matches(array $data, string $sha256, string $md5): bool
    {
        return isset($data['sha256']) ? $data['sha256'] === $sha256 : ($data['md5'] ?? null) === $md5;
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

    /** An id is taken by a folder in either location or by an entry, so a purged id is never reused. */
    private function idTaken(string $id): bool
    {
        return file_exists($this->p->media() . "/$id")
            || file_exists($this->p->files() . "/$id")
            || file_exists($this->p->entries() . '/' . self::TYPE . "/$id");
    }

    /** The existing folder of a media id, in public_html/media or data/files. */
    private function folderOf(string $id): ?string
    {
        foreach ([$this->p->media(), $this->p->files()] as $root) {
            $folder = "$root/$id";
            if (is_dir($folder) && !is_link($folder)) {
                return $folder;
            }
        }
        return null;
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
        $data += ['bytes' => $pm->bytes, 'sha256' => $pm->sha256, 'md5' => $pm->md5, 'alt' => $alt];
        if ($caption !== null) {
            $data['caption'] = $caption;
        }
        return $data;
    }

    /** @return array{id:string, url:string, mime:string, width:?int, height:?int, bytes:int, alt:string, caption:?string, version:int, at:string} */
    private static function summary(EntryVersion $e): array
    {
        $d = $e->data;
        return [
            'id' => $e->id,
            'url' => MediaUrl::of($d),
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
