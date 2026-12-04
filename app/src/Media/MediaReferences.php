<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Error\InvalidId;
use ChatCms\Ids;
use ChatCms\Paths;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;

/**
 * Finds which entries mention a media id. "Mentions" = the version's data, JSON-encoded, contains the id;
 * over-matching (e.g. an id quoted in a text) only keeps files longer, which is safe. Media entries never count.
 */
final class MediaReferences
{
    private const string MEDIA = 'media';
    private const string PATTERN = '/m_[0-9a-f]{12}/';

    /** @var array<string, array<string,true>> "type/id@vN" => media ids it mentions; versions are immutable */
    private array $cache = [];

    public function __construct(private Paths $p, private EntryStore $e, private ManifestStore $m)
    {
    }

    /** @return list<string> draft keys (type/id) whose current version mentions $id */
    public function inDraft(string $id): array
    {
        return $this->keysIn($this->m->draft(), $id);
    }

    /** @return list<string> keys in the live release that mention $id */
    public function inLive(string $id): array
    {
        $current = $this->m->currentId();
        $live = $current === null ? null : $this->m->release($current);
        return $live === null ? [] : $this->keysIn($live, $id);
    }

    /** @return list<string> release ids whose manifest points at a version mentioning $id */
    public function inReleases(string $id): array
    {
        $out = [];
        foreach ($this->m->releases() as $release) {
            if ($this->keysIn($release, $id) !== []) {
                $out[] = $release->id;
            }
        }
        return $out;
    }

    /** @return list<string> "type/id@vN" for every non-media version mentioning $id */
    public function inVersions(string $id): array
    {
        $out = [];
        foreach ($this->allVersions() as [$type, $entryId, $v]) {
            if (isset($this->mentions($type, $entryId, $v)[$id])) {
                $out[] = "$type/$entryId@v$v";
            }
        }
        return $out;
    }

    /** @return array<string,true> every media id mentioned by any non-media version */
    public function everReferenced(): array
    {
        $out = [];
        foreach ($this->allVersions() as [$type, $entryId, $v]) {
            $out += $this->mentions($type, $entryId, $v);
        }
        return $out;
    }

    /** @return list<string> sorted keys of non-media entries of $m whose version mentions $id */
    private function keysIn(Manifest $m, string $id): array
    {
        $out = [];
        foreach ($m->entries as $key => $v) {
            [$type, $entryId] = explode('/', (string) $key, 2) + [1 => ''];
            if ($type === self::MEDIA) {
                continue;
            }
            if (isset($this->mentions($type, $entryId, (int) $v)[$id])) {
                $out[] = (string) $key;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** @return array<string,true> */
    private function mentions(string $type, string $entryId, int $v): array
    {
        $k = "$type/$entryId@v$v";
        if (!isset($this->cache[$k])) {
            $found = [];
            try {
                $entry = $this->e->get($type, $entryId, $v);
            } catch (InvalidId) {
                $entry = null;
            }
            if ($entry !== null) {
                $json = json_encode($entry->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
                preg_match_all(self::PATTERN, $json, $m);
                foreach ($m[0] as $mediaId) {
                    $found[$mediaId] = true;
                }
            }
            $this->cache[$k] = $found;
        }
        return $this->cache[$k];
    }

    /** @return list<array{string,string,int}> [type, id, version] for every stored non-media version, sorted */
    private function allVersions(): array
    {
        $root = $this->p->entries();
        $out = [];
        foreach (self::dirs($root) as $type) {
            if ($type === self::MEDIA || !self::valid(static fn () => Ids::typeName($type))) {
                continue;
            }
            foreach (self::dirs("$root/$type") as $entryId) {
                if ($entryId !== $type && !self::valid(static fn () => Ids::entryId($entryId))) {
                    continue;
                }
                foreach ($this->e->versions($type, $entryId) as $v) {
                    $out[] = [$type, $entryId, $v];
                }
            }
        }
        return $out;
    }

    /** @return list<string> sorted names of the sub-directories of $dir */
    private static function dirs(string $dir): array
    {
        $out = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if ($f !== '.' && $f !== '..' && is_dir("$dir/$f")) {
                $out[] = $f;
            }
        }
        return $out;
    }

    private static function valid(callable $check): bool
    {
        try {
            $check();
            return true;
        } catch (InvalidId) {
            return false;
        }
    }
}
