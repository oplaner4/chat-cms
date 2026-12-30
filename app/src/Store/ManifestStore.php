<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Ids;
use ChatCms\Paths;

final class ManifestStore
{
    public function __construct(private Paths $p)
    {
    }

    public function draft(): Manifest
    {
        $a = JsonFile::read($this->p->releases() . '/draft.json');
        return $a === null ? new Manifest() : Manifest::fromArray($a);
    }

    /** Does NOT bump revision. */
    public function saveDraft(Manifest $m): void
    {
        JsonFile::writeAtomic($this->p->releases() . '/draft.json', $m->toArray());
    }

    public function release(string $id): ?Manifest
    {
        Ids::releaseNumber($id);
        $a = JsonFile::read($this->p->releases() . "/$id.json");
        return $a === null ? null : Manifest::fromArray($a);
    }

    public function saveRelease(Manifest $m): void
    {
        Ids::releaseNumber($m->id);
        JsonFile::writeAtomic($this->p->releases() . "/{$m->id}.json", $m->toArray());
    }

    /** Removes the record of a release; a missing one is fine. The caller sees to it that the release is not in use. */
    public function deleteRelease(string $id): void
    {
        Ids::releaseNumber($id);
        $file = $this->p->releases() . "/$id.json";
        if (!@unlink($file) && file_exists($file)) {
            throw new \RuntimeException("Cannot remove $file");
        }
    }

    /** @return list<Manifest> ascending by number */
    public function releases(): array
    {
        $byNumber = [];
        foreach (glob($this->p->releases() . '/r_*.json') ?: [] as $f) {
            $id = basename($f, '.json');
            try {
                $n = Ids::releaseNumber($id);
            } catch (\ChatCms\Error\InvalidId) {
                continue;
            }
            $m = $this->release($id);
            if ($m !== null) {
                $byNumber[$n] = $m;
            }
        }
        ksort($byNumber);
        return array_values($byNumber);
    }

    /** Caller holds WriteLock. */
    public function nextReleaseId(): string
    {
        $max = 0;
        foreach (glob($this->p->releases() . '/r_*.json') ?: [] as $f) {
            try {
                $max = max($max, Ids::releaseNumber(basename($f, '.json')));
            } catch (\ChatCms\Error\InvalidId) {
            }
        }
        return Ids::release($max + 1);
    }

    public function currentId(): ?string
    {
        $a = JsonFile::read($this->p->releases() . '/current.json');
        if ($a === null) {
            return null;
        }
        $id = $a['id'] ?? null;
        try {
            if (!is_string($id)) {
                throw new \ChatCms\Error\InvalidId('release', json_encode($id) ?: '');
            }
            Ids::releaseNumber($id);
        } catch (\ChatCms\Error\InvalidId $e) {
            throw new \RuntimeException('current.json is corrupt: ' . $e->getMessage(), 0, $e);
        }
        return $id;
    }

    public function setCurrentId(string $id): void
    {
        Ids::releaseNumber($id);
        JsonFile::writeAtomic($this->p->releases() . '/current.json', ['id' => $id]);
    }
}
