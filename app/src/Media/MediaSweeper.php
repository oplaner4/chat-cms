<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Clock;
use ChatCms\Draft\DraftService;
use ChatCms\Fs;
use ChatCms\Paths;
use ChatCms\Store\EntryStore;
use ChatCms\Store\WriteLock;

/** Cleans up the media library: media nothing ever referred to, and staging folders an upload left behind. */
final class MediaSweeper
{
    public function __construct(
        private Paths $p,
        private MediaStore $store,
        private DraftService $draft,
        private EntryStore $e,
        private MediaReferences $refs,
        private WriteLock $lock,
        private Clock $clock,
    ) {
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
        $versions = $this->e->versions('media', $id);
        if ($versions === []) {
            // Orphan folder without any entry: judged by the file system's own time, not the injected clock.
            return $storedAt < time() - 7 * 86400;
        }
        // The latest version: media brought back by a re-upload gets a fresh 7 days.
        try {
            $latest = $this->e->get('media', $id, $versions[count($versions) - 1]);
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
}
