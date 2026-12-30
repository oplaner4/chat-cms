<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Paths;
use ChatCms\Release\LiveSwitch;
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

    private function retention(): Retention
    {
        return new Retention($this->p, $this->ms, new LiveSwitch($this->p, $this->ms));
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
        self::assertSame(['r_0001', 'r_0003'], ($this->retention())->prune(2));
        foreach (['r_0002', 'r_0004', 'r_0005'] as $id) {
            self::assertDirectoryExists($this->p->rendered($id));
        }
        self::assertDirectoryDoesNotExist($this->p->rendered('r_0001'));
        self::assertNotNull($this->ms->release('r_0001'));
    }

    public function test_keep_below_one_means_one(): void
    {
        self::assertSame(['r_0001', 'r_0003', 'r_0004'], ($this->retention())->prune(0));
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
        $ids = ($this->retention())->prune(5);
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
        ($this->retention())->prune(1);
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
        self::assertSame([], ($this->retention())->prune(5));
        self::assertFileExists("$outside/keep.txt");
        unlink($this->p->public . '/releases/r_0099');
        unlink("$outside/keep.txt");
        rmdir($outside);
    }

    public function test_live_pointer_survives_when_current_json_disagrees(): void
    {
        symlink('r_0001', $this->p->public . '/releases/current');
        $this->ms->setCurrentId('r_0005');
        self::assertSame(['r_0002', 'r_0003', 'r_0004'], $this->retention()->prune(1));
        self::assertDirectoryExists($this->p->rendered('r_0001'));
    }

    public function test_corrupt_manifest_keeps_folder_but_orphan_folder_deleted(): void
    {
        file_put_contents($this->p->releases() . '/r_0003.json', '{broken');
        mkdir($this->p->rendered('r_0008'));
        $ids = $this->retention()->prune(1);
        self::assertSame(['r_0001', 'r_0004', 'r_0008'], $ids);
        self::assertDirectoryExists($this->p->rendered('r_0003'));
    }

    public function test_reports_only_actually_removed(): void
    {
        $dir = $this->p->rendered('r_0001');
        chmod($dir, 0555);
        $ids = $this->retention()->prune(1);
        chmod($dir, 0755);
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root ignores permissions');
        }
        self::assertNotContains('r_0001', $ids);
        self::assertDirectoryExists($dir);
    }

    /** r_0001 to r_0006 with r_0002, r_0004 and r_0005 automatic. */
    private function withAutomatic(string $live): void
    {
        $this->release('r_0006', 'ready');
        foreach (['r_0002', 'r_0004', 'r_0005'] as $id) {
            $m = $this->ms->release($id);
            $m->automatic = true;
            $this->ms->saveRelease($m);
        }
        $this->ms->setCurrentId($live);
    }

    public function test_automatic_releases_do_not_count(): void
    {
        $this->withAutomatic('r_0006');
        self::assertSame(['r_0002', 'r_0004'], $this->retention()->prune(3));
        foreach (['r_0001', 'r_0003', 'r_0005', 'r_0006'] as $id) {
            self::assertDirectoryExists($this->p->rendered($id));
        }
    }

    public function test_drop_automatic_keeps_the_newest(): void
    {
        $this->withAutomatic('r_0006');
        self::assertSame(['r_0002', 'r_0004'], $this->retention()->dropAutomatic());
        self::assertSame(['r_0001', 'r_0003', 'r_0005', 'r_0006'], array_map(static fn (Manifest $m): string => $m->id, $this->ms->releases()));
        self::assertDirectoryDoesNotExist($this->p->rendered('r_0002'));
        self::assertDirectoryDoesNotExist($this->p->rendered('r_0004'));
        self::assertDirectoryExists($this->p->rendered('r_0005'));
    }

    public function test_drop_automatic_keeps_the_live_one(): void
    {
        $this->withAutomatic('r_0002');
        self::assertSame(['r_0004'], $this->retention()->dropAutomatic());
        self::assertNotNull($this->ms->release('r_0002'));
        self::assertDirectoryExists($this->p->rendered('r_0002'));
    }
}
