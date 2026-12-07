<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Store;

use ChatCms\Error\InvalidId;
use ChatCms\Store\EntryStore;
use ChatCms\Store\VersionMeta;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class EntryStoreTest extends TestCase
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

    private function meta(): VersionMeta
    {
        return VersionMeta::from(Actors::editor(), new FixedClock('2026-12-03T10:00:00Z'), 'n');
    }

    public function test_append_assigns_increasing_versions_and_never_overwrites(): void
    {
        $s = new EntryStore($this->site->paths);
        $m = $this->meta();
        self::assertSame(1, $s->append('page', 'home', ['a' => 1], $m));
        self::assertSame(2, $s->append('page', 'home', ['a' => 2], $m));
        self::assertSame(['a' => 1], $s->get('page', 'home', 1)->data);
        self::assertSame([1, 2], $s->versions('page', 'home'));
        self::assertNull($s->get('page', 'home', 3));
        $v = $s->get('page', 'home', 2);
        self::assertSame('github:ed', $v->meta->by);
        self::assertSame('2026-12-03T10:00:00Z', $v->meta->at);
        self::assertSame('n', $v->meta->note);
        self::assertSame(2, $v->version);
    }

    public function test_append_skips_existing_version_file(): void
    {
        $s = new EntryStore($this->site->paths);
        $s->append('page', 'home', ['a' => 1], $this->meta());
        // simulate a stale reader: a file v2 appears that versions() cannot see yet is impossible,
        // so create v2 directly and check that v3 is chosen without touching v2
        file_put_contents($this->site->paths->entries() . '/page/home/v2.json', 'KEEP');
        self::assertSame(3, $s->append('page', 'home', ['a' => 3], $this->meta()));
        self::assertSame('KEEP', file_get_contents($this->site->paths->entries() . '/page/home/v2.json'));
    }

    public function test_no_temp_files_remain_after_append(): void
    {
        $s = new EntryStore($this->site->paths);
        $s->append('page', 'home', ['a' => 1], $this->meta());
        self::assertSame(['.', '..', 'v1.json'], scandir($this->site->paths->entries() . '/page/home'));
    }

    public function test_stray_temp_file_is_ignored(): void
    {
        $s = new EntryStore($this->site->paths);
        $s->append('page', 'home', ['a' => 1], $this->meta());
        $s->append('page', 'home', ['a' => 2], $this->meta());
        file_put_contents($this->site->paths->entries() . '/page/home/.v3.tmp.abc', '');
        self::assertSame([1, 2], $s->versions('page', 'home'));
        self::assertSame(3, $s->append('page', 'home', ['a' => 3], $this->meta()));
        self::assertSame(['a' => 3], $s->get('page', 'home', 3)->data);
    }

    public function test_rename_fallback_when_hard_links_unavailable(): void
    {
        $s = new EntryStore($this->site->paths, fn() => false);
        self::assertSame(1, $s->append('page', 'home', ['a' => 1], $this->meta()));
        self::assertSame(2, $s->append('page', 'home', ['a' => 2], $this->meta()));
        self::assertSame(['a' => 2], $s->get('page', 'home', 2)->data);
        self::assertSame('n', $s->get('page', 'home', 2)->meta->note);
        self::assertSame(['.', '..', 'v1.json', 'v2.json'], scandir($this->site->paths->entries() . '/page/home'));
    }

    public function test_media_and_singleton_ids(): void
    {
        $s = new EntryStore($this->site->paths);
        self::assertSame(1, $s->append('media', 'm_0123456789ab', [], $this->meta()));
        self::assertSame(1, $s->append('siteSettings', 'siteSettings', [], $this->meta()));
    }

    public function test_rejects_unsafe_ids(): void
    {
        $this->expectException(InvalidId::class);
        (new EntryStore($this->site->paths))->append('page', '../../x', [], $this->meta());
    }

    public function test_rejects_unsafe_type(): void
    {
        $this->expectException(InvalidId::class);
        (new EntryStore($this->site->paths))->versions('../x', 'home');
    }

    public function test_two_processes_get_distinct_versions(): void
    {
        $p = $this->site->paths;
        $cmd = fn(int $i) => ['php', __DIR__ . '/../../Support/append_version.php', $p->app, $p->data, $p->public, (string) $i];
        $procs = array_map(fn($i) => proc_open($cmd($i), [], $pipes), range(1, 8));
        foreach ($procs as $proc) {
            while (proc_get_status($proc)['running']) {
                usleep(1000);
            }
            proc_close($proc);
        }
        $s = new EntryStore($p);
        self::assertSame(range(1, 80), $s->versions('page', 'home'));
        $seen = [];
        foreach (range(1, 80) as $v) {
            $seen[] = $s->get('page', 'home', $v)->data['n'];
        }
        self::assertCount(80, array_unique($seen));
    }

    /** Shared hosts often list link in disable_functions; PHP 8 then throws Error, which @ does not silence. */
    public function test_appends_when_link_is_disabled(): void
    {
        $p = $this->site->paths;
        $cmd = [PHP_BINARY, '-d', 'disable_functions=link', __DIR__ . '/../../Support/append_version.php', $p->app, $p->data, $p->public, '1'];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $out);
        $s = new EntryStore($p);
        self::assertSame(range(1, 10), $s->versions('page', 'home'));
        self::assertSame(['n' => '1-10'], $s->get('page', 'home', 10)->data);
    }
}
