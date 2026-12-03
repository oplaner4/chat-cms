<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Paths;
use ChatCms\Release\Retention;
use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class RetentionTest extends TestCase
{
    private TempSite $site;
    private Paths $p;
    private ManifestStore $ms;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->p = $this->site->paths;
        $this->ms = new ManifestStore($this->p);
        for ($i = 1; $i <= 5; $i++) {
            $this->release("r_000$i", 'ready');
        }
        $this->ms->setCurrentId('r_0002');
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function release(string $id, string $status): void
    {
        $m = new Manifest();
        $m->id = $id;
        $m->status = $status;
        $this->ms->saveRelease($m);
        mkdir($this->p->rendered($id), 0777, true);
        file_put_contents($this->p->rendered($id) . '/index.html', 'x');
    }

    public function test_keeps_newest_and_current(): void
    {
        self::assertSame(['r_0001', 'r_0003'], (new Retention($this->p, $this->ms))->prune(2));
        foreach (['r_0002', 'r_0004', 'r_0005'] as $id) {
            self::assertDirectoryExists($this->p->rendered($id));
        }
        self::assertDirectoryDoesNotExist($this->p->rendered('r_0001'));
        self::assertNotNull($this->ms->release('r_0001'));
    }

    public function test_keep_below_one_means_one(): void
    {
        self::assertSame(['r_0001', 'r_0003', 'r_0004'], (new Retention($this->p, $this->ms))->prune(0));
        self::assertDirectoryExists($this->p->rendered('r_0005'));
    }

    public function test_failed_deleted_rendering_kept_and_non_release_entries_untouched(): void
    {
        $this->release('r_0006', 'failed');
        $this->release('r_0007', 'rendering');
        $releases = $this->p->public . '/releases';
        symlink('r_0005', "$releases/current");
        file_put_contents("$releases/.htaccess", 'x');
        mkdir("$releases/other");
        mkdir("$releases/r_abc");
        $ids = (new Retention($this->p, $this->ms))->prune(5);
        self::assertSame(['r_0006'], $ids);
        self::assertDirectoryExists($this->p->rendered('r_0007'));
        self::assertTrue(is_link("$releases/current"));
        self::assertFileExists("$releases/.htaccess");
        self::assertDirectoryExists("$releases/other");
        self::assertDirectoryExists("$releases/r_abc");
    }

    public function test_never_follows_symlinks(): void
    {
        $outside = sys_get_temp_dir() . '/chatcms-out-' . bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents("$outside/keep.txt", 'k');
        symlink($outside, $this->p->rendered('r_0001') . '/link');
        (new Retention($this->p, $this->ms))->prune(1);
        self::assertDirectoryDoesNotExist($this->p->rendered('r_0001'));
        self::assertFileExists("$outside/keep.txt");
        unlink("$outside/keep.txt");
        rmdir($outside);
    }

    public function test_symlink_named_like_release_is_unlinked_not_followed(): void
    {
        $outside = sys_get_temp_dir() . '/chatcms-out-' . bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents("$outside/keep.txt", 'k');
        symlink($outside, $this->p->public . '/releases/r_0099');
        self::assertSame([], (new Retention($this->p, $this->ms))->prune(5));
        self::assertFileExists("$outside/keep.txt");
        unlink($this->p->public . '/releases/r_0099');
        unlink("$outside/keep.txt");
        rmdir($outside);
    }
}
