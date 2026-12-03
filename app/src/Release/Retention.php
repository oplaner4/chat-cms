<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Ids;
use ChatCms\Paths;
use ChatCms\Store\ManifestStore;

/** Not final so tests can substitute a failing prune. */
class Retention
{
    public function __construct(private Paths $p, private ManifestStore $m, private LiveSwitch $live)
    {
    }

    /** @return list<string> ids whose rendered folders were removed */
    public function prune(int $keepCount): array
    {
        $keepCount = max(1, $keepCount);
        $ready = [];
        $status = [];
        $unreadable = [];
        $files = glob($this->p->releases() . '/r_*.json') ?: [];
        $nums = [];
        foreach ($files as $f) {
            $id = basename($f, '.json');
            if (preg_match('/^r_\d{4,}$/D', $id) === 1) {
                $nums[Ids::releaseNumber($id)] = $id;
            }
        }
        ksort($nums);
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
                $ready[] = $id;
            }
        }
        $keep = array_flip(array_slice($ready, -$keepCount));
        foreach ([$this->m->currentId(), $this->live->liveId()] as $protected) {
            if ($protected !== null) {
                $keep[$protected] = true;
            }
        }

        $found = [];
        foreach (@scandir($this->p->public . '/releases') ?: [] as $name) {
            $path = $this->p->public . '/releases/' . $name;
            if (preg_match('/^r_\d{4,}$/D', $name) === 1 && is_dir($path) && !is_link($path)) {
                $found[Ids::releaseNumber($name)] = $name;
            }
        }
        ksort($found);

        $deleted = [];
        foreach ($found as $id) {
            if (isset($keep[$id]) || isset($unreadable[$id]) || ($status[$id] ?? null) === 'rendering') {
                continue;
            }
            $this->removeTree($this->p->rendered($id));
            if (!file_exists($this->p->rendered($id)) && !is_link($this->p->rendered($id))) {
                $deleted[] = $id;
            }
        }
        return $deleted;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                $this->removeTree("$path/$f");
            }
        }
        @rmdir($path);
    }
}
