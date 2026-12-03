<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Paths;

final class WriteLock
{
    /** @var array<string,int> process-wide depth per lock path */
    private static array $depth = [];

    public function __construct(private Paths $p)
    {
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function run(callable $fn): mixed
    {
        $path = $this->p->locks() . '/write.lock';
        if ((self::$depth[$path] ?? 0) > 0) {
            self::$depth[$path]++;
            try {
                return $fn();
            } finally {
                self::$depth[$path]--;
            }
        }
        $h = LockFile::open($path);
        try {
            if (!flock($h, LOCK_EX)) {
                throw new \RuntimeException("Cannot lock $path");
            }
            self::$depth[$path] = 1;
            try {
                return $fn();
            } finally {
                unset(self::$depth[$path]);
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }
}
