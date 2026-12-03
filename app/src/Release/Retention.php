<?php

declare(strict_types=1);

namespace ChatCms\Release;

use ChatCms\Ids;
use ChatCms\Paths;
use ChatCms\Store\ManifestStore;

final class Retention
{
    public function __construct(private Paths $p, private ManifestStore $m)
    {
    }

    /** @return list<string> ids whose rendered folders were removed */
    public function prune(int $keepCount): array
    {
        $keepCount = max(1, $keepCount);
        $ready = [];
        $status = [];
        foreach ($this->m->releases() as $r) {
            $status[$r->id] = $r->status;
            if ($r->status === 'ready') {
                $ready[] = $r->id;
            }
        }
        $keep = array_flip(array_slice($ready, -$keepCount));
        $current = $this->m->currentId();
        if ($current !== null) {
            $keep[$current] = true;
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
            if (isset($keep[$id]) || ($status[$id] ?? null) === 'rendering') {
                continue;
            }
            $this->removeTree($this->p->rendered($id));
            $deleted[] = $id;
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
        rmdir($path);
    }
}
