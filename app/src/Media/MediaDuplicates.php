<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Draft\DraftService;
use ChatCms\Ids;
use ChatCms\Paths;
use ChatCms\Store\EntryStore;
use ChatCms\Store\EntryVersion;

/** Finds stored media with the same bytes as an upload. */
final class MediaDuplicates
{
    public function __construct(
        private Paths $p,
        private MediaStore $store,
        private DraftService $draft,
        private EntryStore $e,
    ) {
    }

    /**
     * A stored media entry in the same tier (checked or private) with these hashes whose folder still exists (a purged id is never reused);
     * one in the draft wins. Caller holds the write lock.
     */
    public function find(?string $sha256, string $md5, bool $private): ?EntryVersion
    {
        $dir = $this->p->entries() . '/media';
        $found = null;
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $id) {
            if (!Ids::isMediaId($id)) {
                continue;
            }
            $versions = $this->e->versions('media', $id);
            $latest = $versions === [] ? null : $this->e->get('media', $id, $versions[count($versions) - 1]);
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
}
