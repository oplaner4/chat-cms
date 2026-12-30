<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Fs;
use ChatCms\Ids;
use ChatCms\Paths;
use ChatCms\Store\ManifestStore;

/** Not final so tests can substitute a failing prune. */
class Retention
{
    public function __construct(private Paths $p, private ManifestStore $m, private LiveSwitch $live)
    {
    }

    /**
     * Keeps the folders of the newest $keepCount releases made by people, of the newest automatic one and of the live one.
     *
     * @return list<string> ids whose rendered folders were removed
     */
    public function prune(int $keepCount): array
    {
        $keepCount = max(1, $keepCount);
        $ready = [];
        $automatic = null;
        $status = [];
        $unreadable = [];
        $nums = $this->releaseIds();
        foreach ($nums as $id) {
            try {
                $r = $this->m->release($id);
            } catch (\Throwable) {
                $unreadable[$id] = true;
                continue;
            }
            if ($r === null) {
                continue;
            }
            $status[$id] = $r->status;
            if ($r->status === 'ready') {
                if ($r->automatic) {
                    $automatic = $id;
                } else {
                    $ready[] = $id;
                }
            }
        }
        $keep = array_flip(array_slice($ready, -$keepCount));
        foreach ([$automatic, $this->m->currentId(), $this->live->liveId()] as $protected) {
            if ($protected !== null) {
                $keep[$protected] = true;
            }
        }

        $found = $this->renderedIds();

        $deleted = [];
        foreach ($found as $id) {
            if (isset($keep[$id]) || isset($unreadable[$id]) || ($status[$id] ?? null) === 'rendering') {
                continue;
            }
            Fs::removeTree($this->p->rendered($id));
            if (!file_exists($this->p->rendered($id)) && !is_link($this->p->rendered($id))) {
                $deleted[] = $id;
            }
        }
        return $deleted;
    }

    /**
     * Deletes the automatic releases, folder and record, except the newest one and the live one: they hold the same
     * content as the release they were made from. The newest always stays, so no release number is used twice.
     * Caller holds the publish lock and the write lock.
     *
     * @return list<string> ids that were deleted
     */
    public function dropAutomatic(): array
    {
        $automatic = [];
        foreach ($this->m->releases() as $r) {
            if ($r->automatic && $r->status === 'ready') {
                $automatic[] = $r->id;
            }
        }
        array_pop($automatic);
        $deleted = array_values(array_diff($automatic, [$this->m->currentId(), $this->live->liveId()]));
        foreach ($deleted as $id) {
            Fs::removeTree($this->p->rendered($id));
            $this->m->deleteRelease($id);
        }
        return $deleted;
    }

    /** @return array<int, string> release number => id of every release manifest, in number order */
    private function releaseIds(): array
    {
        $files = glob($this->p->releases() . '/r_*.json') ?: [];
        $nums = [];
        foreach ($files as $f) {
            $id = basename($f, '.json');
            if (preg_match('/^r_\d{4,}$/D', $id) === 1) {
                $nums[Ids::releaseNumber($id)] = $id;
            }
        }
        ksort($nums);
        return $nums;
    }

    /** @return array<int, string> release number => id of every rendered release folder (no links), in number order */
    private function renderedIds(): array
    {
        $found = [];
        foreach (@scandir($this->p->public . '/releases') ?: [] as $name) {
            $path = $this->p->public . '/releases/' . $name;
            if (preg_match('/^r_\d{4,}$/D', $name) === 1 && is_dir($path) && !is_link($path)) {
                $found[Ids::releaseNumber($name)] = $name;
            }
        }
        ksort($found);
        return $found;
    }
}
