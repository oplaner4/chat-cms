<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Error\Busy;
use ChatCms\Paths;

final class PublishLock
{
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
        $h = LockFile::open($this->p->locks() . '/publish.lock');
        try {
            if (!flock($h, LOCK_EX | LOCK_NB)) {
                throw new Busy('Another publish is running');
            }
            try {
                return $fn();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }
}
