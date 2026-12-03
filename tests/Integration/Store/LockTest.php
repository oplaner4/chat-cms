<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Store;

use ChatCms\Error\Busy;
use ChatCms\Store\PublishLock;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class LockTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_publish_lock_is_exclusive(): void
    {
        $l = new PublishLock($this->site->paths);
        $l->run(function () {
            $this->expectException(Busy::class);
            (new PublishLock($this->site->paths))->run(fn() => null);
        });
    }

    public function test_publish_lock_released_after_run_and_after_exception(): void
    {
        $l = new PublishLock($this->site->paths);
        try {
            $l->run(fn() => throw new \LogicException('x'));
        } catch (\LogicException) {
        }
        self::assertSame(5, (new PublishLock($this->site->paths))->run(fn() => 5));
    }

    public function test_write_lock_is_reentrant(): void
    {
        $l = new WriteLock($this->site->paths);
        self::assertSame(3, $l->run(fn() => $l->run(fn() => 3)));
        // separate instance on the same path is also re-entrant within the process
        self::assertSame(4, $l->run(fn() => (new WriteLock($this->site->paths))->run(fn() => 4)));
    }

    public function test_write_lock_released_after_exception(): void
    {
        $l = new WriteLock($this->site->paths);
        try {
            $l->run(fn() => throw new \LogicException('x'));
        } catch (\LogicException) {
        }
        // a second process-independent handle must be able to lock now
        $h = fopen($this->site->paths->locks() . '/write.lock', 'c');
        self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
        fclose($h);
    }
}
