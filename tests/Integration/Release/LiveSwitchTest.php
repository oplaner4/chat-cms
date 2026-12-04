<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Error\InvalidId;
use ChatCms\Error\NotFound;
use ChatCms\Paths;
use ChatCms\Release\LiveSwitch;
use ChatCms\Store\LockFile;
use ChatCms\Store\ManifestStore;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class LiveSwitchTest extends TestCase
{
    private TempSite $site;
    private Paths $p;
    private ManifestStore $ms;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->p = $this->site->paths;
        $this->ms = new ManifestStore($this->p);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function fakeRendered(string $id): void
    {
        mkdir($this->p->rendered($id), 0777, true);
        file_put_contents($this->p->rendered($id) . '/index.html', $id);
    }

    public function test_points_symlink_and_records_current(): void
    {
        $p = $this->p;
        $this->fakeRendered('r_0001');
        $this->fakeRendered('r_0002');
        $sw = new LiveSwitch($p, $this->ms);
        self::assertNull($sw->liveId());
        $sw->point('r_0001');
        $sw->point('r_0002');
        self::assertSame('r_0002', readlink($p->public . '/releases/current'));
        self::assertSame('r_0002', $this->ms->currentId());
        self::assertSame('symlink', $sw->mode());
        self::assertSame('r_0002', $sw->liveId());
        self::assertSame([], glob($p->public . '/releases/current.tmp.*'));
        self::assertSame([], glob($p->public . '/releases/.current.tmp.*', GLOB_NOSORT));
    }

    public function test_live_marker_is_written_on_point_and_repair(): void
    {
        $marker = $this->p->public . '/releases/.live';
        $this->fakeRendered('r_0001');
        $sw = new LiveSwitch($this->p, $this->ms);
        $sw->ensureMarker();
        self::assertFileDoesNotExist($marker, 'nothing is live yet');

        $sw->point('r_0001');
        self::assertFileExists($marker);

        // A site live before the marker existed: repair writes it without switching anything.
        unlink($marker);
        self::assertFalse($sw->repair());
        self::assertFileExists($marker);

        // The front controller's upgrade path: the marker only, no pointer change.
        unlink($marker);
        $sw->ensureMarker();
        self::assertFileExists($marker);
        self::assertSame('r_0001', $sw->liveId());

        // htaccess mode too.
        $this->fakeRendered('r_0002');
        unlink($marker);
        (new LiveSwitch($this->p, $this->ms, static fn (): bool => false))->point('r_0002');
        self::assertSame('htaccess', $sw->mode());
        self::assertFileExists($marker);
    }

    public function test_refuses_missing_folder_and_bad_id(): void
    {
        try {
            (new LiveSwitch($this->p, $this->ms))->point('r_0009');
            self::fail('expected NotFound');
        } catch (NotFound) {
        }
        self::assertNull($this->ms->currentId());
        $this->expectException(InvalidId::class);
        (new LiveSwitch($this->p, $this->ms))->point('../x');
    }

    public function test_symlinked_folder_does_not_count(): void
    {
        $this->fakeRendered('r_0001');
        symlink('r_0001', $this->p->rendered('r_0002'));
        $this->expectException(NotFound::class);
        (new LiveSwitch($this->p, $this->ms))->point('r_0002');
    }

    public function test_falls_back_to_htaccess_when_symlink_fails(): void
    {
        $p = $this->p;
        $this->fakeRendered('r_0001');
        $this->fakeRendered('r_0002');
        $sw = new LiveSwitch($p, $this->ms, fn() => false);
        $sw->point('r_0001');
        $sw->point('r_0002');
        self::assertSame('htaccess', $sw->mode());
        self::assertSame(
            self::pointerFile('r_0002'),
            file_get_contents($p->public . '/releases/.htaccess')
        );
        self::assertSame('r_0002', $sw->liveId());
        self::assertFalse(is_link($p->public . '/releases/current'));
        self::assertSame('htaccess', (new LiveSwitch($p, $this->ms))->mode());
        self::assertSame('htaccess', trim((string) file_get_contents($p->data . '/live-mode')));
    }

    public function test_throwing_symlink_falls_back_and_never_retries(): void
    {
        $this->fakeRendered('r_0001');
        $calls = 0;
        $sw = new LiveSwitch($this->p, $this->ms, function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('no');
        });
        $sw->point('r_0001');
        $sw->point('r_0001');
        self::assertSame(1, $calls);
        self::assertSame('htaccess', $sw->mode());
        self::assertSame([], glob($this->p->public . '/releases/.current.tmp.*', GLOB_NOSORT));
    }

    public function test_htaccess_mode_removes_leftover_current_symlink(): void
    {
        $this->fakeRendered('r_0001');
        symlink('r_0001', $this->p->public . '/releases/current');
        file_put_contents($this->p->data . '/live-mode', "htaccess\n");
        $sw = new LiveSwitch($this->p, $this->ms);
        $sw->point('r_0001');
        self::assertFalse(is_link($this->p->public . '/releases/current'));
        self::assertSame('r_0001', $sw->liveId());
    }

    public function test_live_id_null_for_foreign_symlink(): void
    {
        mkdir($this->p->public . '/releases', 0777, true);
        symlink('/etc', $this->p->public . '/releases/current');
        self::assertNull((new LiveSwitch($this->p, $this->ms))->liveId());
    }

    public function test_repair_restores_pointer(): void
    {
        $p = $this->p;
        $this->fakeRendered('r_0001');
        $this->fakeRendered('r_0002');
        $sw = new LiveSwitch($p, $this->ms);
        self::assertFalse($sw->repair());
        $sw->point('r_0002');
        unlink($p->public . '/releases/current');
        symlink('r_0001', $p->public . '/releases/current');
        self::assertTrue($sw->repair());
        self::assertSame('r_0002', $sw->liveId());
        self::assertSame('r_0002', $this->ms->currentId());
        self::assertFalse($sw->repair());
    }

    /** What point() writes today in htaccess mode. */
    private static function pointerFile(string $id): string
    {
        // Its own RewriteEngine replaces the root rules below releases/, so it repeats the root's rules for direct
        // requests to release folders and for dotfiles.
        return "RewriteEngine On\n"
            . "RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
            . "RewriteCond %{THE_REQUEST} ^\\S+\\s[^?\\s]*(releases|%|/\\.) [NC]\n"
            . "RewriteRule ^ - [R=404,L]\n"
            . "RewriteRule (^|/)\\. - [R=404,L]\n"
            . "RewriteRule ^current/(.*)\$ $id/\$1 [L]\n";
    }

    /** A site switched to htaccess mode by an older version: its pointer file has only the rewrite line. */
    private function oldPointer(string $id): string
    {
        $this->fakeRendered($id);
        (new LiveSwitch($this->p, $this->ms, static fn (): bool => false))->point($id);
        $file = $this->p->public . '/releases/.htaccess';
        file_put_contents($file, "RewriteEngine On\nRewriteRule ^current/(.*)\$ $id/\$1 [L]\n");
        return $file;
    }

    public function test_repair_rewrites_an_outdated_pointer_file_without_switching(): void
    {
        $file = $this->oldPointer('r_0001');
        $sw = new LiveSwitch($this->p, $this->ms);
        self::assertFalse($sw->repair());
        self::assertSame(self::pointerFile('r_0001'), file_get_contents($file));
        self::assertSame('r_0001', $sw->liveId());
    }

    public function test_upgrade_rewrites_a_pointer_file_without_the_request_line_condition(): void
    {
        // The format written before THE_REQUEST narrowed the 404 gate: upgrade() rolls the new one out.
        $file = $this->oldPointer('r_0001');
        file_put_contents($file, "RewriteEngine On\n"
            . "RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n"
            . "RewriteRule ^ - [R=404,L]\n"
            . "RewriteRule (^|/)\\. - [R=404,L]\n"
            . "RewriteRule ^current/(.*)\$ r_0001/\$1 [L]\n");
        $sw = new LiveSwitch($this->p, $this->ms);
        self::assertTrue($sw->pointerFileOutdated());
        $sw->upgrade();
        self::assertSame(self::pointerFile('r_0001'), file_get_contents($file));
        self::assertStringContainsString('THE_REQUEST', (string) file_get_contents($file));
    }

    public function test_upgrade_rewrites_an_outdated_pointer_file_under_the_publish_lock(): void
    {
        $file = $this->oldPointer('r_0001');
        $sw = new LiveSwitch($this->p, $this->ms);

        // A publish is running: the pointer file is left alone (it may be switching it right now).
        $h = LockFile::open($this->p->locks() . '/publish.lock');
        self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
        $sw->upgrade();
        self::assertStringNotContainsString('REDIRECT_STATUS', (string) file_get_contents($file));
        flock($h, LOCK_UN);
        fclose($h);

        $sw->upgrade();
        self::assertSame(self::pointerFile('r_0001'), file_get_contents($file));
        self::assertSame('r_0001', $sw->liveId());
    }

    public function test_upgrade_never_switches_a_pointer_that_differs_from_current(): void
    {
        $file = $this->oldPointer('r_0001');
        $this->fakeRendered('r_0002');
        $this->ms->setCurrentId('r_0002');   // a switch that failed halfway: repair()'s job under a publish, not upgrade's
        (new LiveSwitch($this->p, $this->ms))->upgrade();
        self::assertSame("RewriteEngine On\nRewriteRule ^current/(.*)\$ r_0001/\$1 [L]\n", file_get_contents($file));
    }

    public function test_upgrade_writes_the_marker_and_leaves_symlink_mode_alone(): void
    {
        $this->fakeRendered('r_0001');
        $sw = new LiveSwitch($this->p, $this->ms);
        $sw->point('r_0001');
        unlink($this->p->public . '/releases/.live');
        $sw->upgrade();
        self::assertFileExists($this->p->public . '/releases/.live');
        self::assertFileDoesNotExist($this->p->public . '/releases/.htaccess');
        self::assertSame('r_0001', $sw->liveId());
    }

    public function test_repair_throws_when_folder_missing(): void
    {
        $this->fakeRendered('r_0001');
        $sw = new LiveSwitch($this->p, $this->ms);
        $sw->point('r_0001');
        unlink($this->p->rendered('r_0001') . '/index.html');
        rmdir($this->p->rendered('r_0001'));
        unlink($this->p->public . '/releases/current');
        $this->expectException(NotFound::class);
        $sw->repair();
    }

    public function test_rename_failure_throws_and_keeps_symlink_mode(): void
    {
        $this->fakeRendered('r_0001');
        $releases = $this->p->public . '/releases';
        mkdir("$releases/current");
        file_put_contents("$releases/current/f", 'x');
        $sw = new LiveSwitch($this->p, $this->ms);
        try {
            $sw->point('r_0001');
            self::fail('expected RuntimeException');
        } catch (\RuntimeException) {
        }
        self::assertSame('symlink', $sw->mode());
        self::assertFileDoesNotExist($this->p->data . '/live-mode');
        self::assertSame([], glob("$releases/.current.tmp.*", GLOB_NOSORT));
        self::assertFileExists("$releases/current/f");
    }
}
