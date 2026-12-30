<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Release;

use ChatCms\Error\Busy;
use ChatCms\Release\LiveSwitch;
use ChatCms\Release\ReleaseService;
use ChatCms\Release\RerenderOutcome;
use ChatCms\Store\Manifest;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Tests\Support\TodayRoute;
use PHPUnit\Framework\TestCase;

final class RerenderIfChangedTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;
    private SiteServices $s;
    private TodayRoute $today;
    private ReleaseService $rel;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->s = new SiteServices($this->site, $this->clock);
        $this->today = new TodayRoute($this->clock);
        $this->rel = $this->s->releases(renderer: $this->s->rendererWith($this->today));
        $this->savePage('Hello');
        $this->publish('First');
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function savePage(string $text, ?int $base = null): void
    {
        $this->s->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [['type' => 'text', 'body' => $text]]], $base);
    }

    private function publish(string $note): Manifest
    {
        return $this->rel->publish(Actors::publisher(), $note, $this->s->manifests->draft()->revision);
    }

    private function runNow(?ReleaseService $rel = null, bool $due = true): RerenderOutcome
    {
        return ($rel ?? $this->rel)->rerenderIfChanged(Actors::publisher('cron'), $this->clock->now(), static fn (): bool => $due);
    }

    /** @return list<string> */
    private function ids(): array
    {
        return array_map(static fn (Manifest $m): string => $m->id, $this->s->manifests->releases());
    }

    /** @return list<string> the folders in releases/, dotfiles included */
    private function folders(): array
    {
        $dir = $this->site->paths->public . '/releases';
        return array_values(array_filter(scandir($dir), static fn (string $f): bool => preg_match('/^\.?r_/', $f) === 1));
    }

    private function assertUntouched(): void
    {
        self::assertSame(['r_0001'], $this->ids());
        self::assertSame(['r_0001'], $this->folders());
        self::assertSame('r_0001', $this->s->manifests->currentId());
        self::assertSame('r_0001', $this->s->switch->liveId());
    }

    public function test_same_output_makes_no_release(): void
    {
        $rows = count($this->s->audit->read(100));
        self::assertSame(RerenderOutcome::Unchanged, $this->runNow());
        $this->assertUntouched();
        self::assertCount($rows, $this->s->audit->read(100));
    }

    public function test_changed_output_makes_an_automatic_release(): void
    {
        $this->clock->advance('+1 day');
        self::assertSame(RerenderOutcome::Released, $this->runNow());
        self::assertSame('r_0002', $this->s->manifests->currentId());
        self::assertSame('r_0002', $this->s->switch->liveId());
        self::assertSame('2026-12-04', file_get_contents($this->site->paths->rendered('r_0002') . '/today.html'));
        $m = $this->s->manifests->release('r_0002');
        self::assertSame('ready', $m->status);
        self::assertTrue($m->automatic);
        self::assertSame('Daily re-render', $m->note);
        self::assertSame('2026-12-04T10:00:00Z', $m->at);
        self::assertSame($this->s->manifests->release('r_0001')->entries, $m->entries);
        self::assertFalse($this->rel->codeChanged());
        $row = $this->s->audit->read(1)[0];
        self::assertSame('release.daily', $row['action']);
        self::assertSame(['release' => 'r_0002', 'from' => 'r_0001'], $row['details']);
    }

    public function test_the_next_one_replaces_the_older_automatic_release(): void
    {
        foreach ([1, 2] as $_) {
            $this->clock->advance('+1 day');
            self::assertSame(RerenderOutcome::Released, $this->runNow());
        }
        self::assertSame(['r_0001', 'r_0003'], $this->ids());
        self::assertSame(['r_0001', 'r_0003'], $this->folders());
        self::assertSame('r_0004', $this->publish('Next')->id);
    }

    public function test_a_missing_live_folder_makes_a_release(): void
    {
        \ChatCms\Fs::removeTree($this->site->paths->rendered('r_0001'));
        self::assertSame(RerenderOutcome::Released, $this->runNow());
        self::assertSame('r_0002', $this->s->switch->liveId());
    }

    public function test_the_draft_stays_private(): void
    {
        $this->savePage('Secret plans', 1);
        $revision = $this->s->manifests->draft()->revision;
        $this->clock->advance('+1 day');
        self::assertSame(RerenderOutcome::Released, $this->runNow());
        self::assertStringContainsString('Hello', (string) file_get_contents($this->site->paths->rendered('r_0002') . '/index.html'));
        self::assertStringNotContainsString('Secret plans', (string) file_get_contents($this->site->paths->rendered('r_0002') . '/index.html'));
        self::assertSame($revision, $this->s->manifests->draft()->revision);
        self::assertCount(1, $this->s->draft->changes()->changes);
    }

    public function test_changed_code_stops(): void
    {
        $this->site->writeTemplate('404.html.twig', 'half-finished');
        $this->clock->advance('+1 day');
        self::assertSame(RerenderOutcome::CodeChanged, $this->runNow());
        $this->assertUntouched();
    }

    public function test_not_due_stops(): void
    {
        $this->clock->advance('+1 day');
        self::assertSame(RerenderOutcome::NotDue, $this->runNow(due: false));
        $this->assertUntouched();
    }

    public function test_a_failed_render_changes_nothing(): void
    {
        $this->clock->advance('+1 day');
        $this->today->during = static fn () => throw new \RuntimeException('boom');
        try {
            $this->runNow();
            self::fail('Expected the render to fail');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        $this->assertUntouched();
    }

    public function test_a_busy_lock(): void
    {
        $this->clock->advance('+1 day');
        $this->s->publishLock->run(function (): void {
            $this->expectException(Busy::class);
            $this->runNow();
        });
    }

    public function test_a_failure_before_current_json_leaves_no_release(): void
    {
        $this->clock->advance('+1 day');
        // While the pages render, a folder takes the place of the new release's record: saving it then fails.
        $record = $this->site->paths->releases() . '/r_0002.json';
        $this->today->during = static fn (): bool => mkdir($record);
        try {
            @$this->runNow();   // rename() warns before the exception
            self::fail('Expected saving the release to fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('r_0002.json', $e->getMessage());
        }
        rmdir($record);
        $this->assertUntouched();
    }

    public function test_a_failed_switch_after_current_json_keeps_the_release(): void
    {
        $dir = $this->site->paths->public . '/releases';
        $switch = new LiveSwitch($this->site->paths, $this->s->manifests, static function (string $target, string $link) use ($dir): bool {
            rename("$dir/current", "$dir/current.kept");
            mkdir("$dir/current");
            touch("$dir/current/blocker");
            return symlink($target, $link);
        });
        $this->clock->advance('+1 day');
        try {
            $this->runNow($this->s->releases(switch: $switch, renderer: $this->s->rendererWith($this->today)));
            self::fail('Expected the pointer switch to fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot switch', $e->getMessage());
        }
        unlink("$dir/current/blocker");
        rmdir("$dir/current");
        rename("$dir/current.kept", "$dir/current");
        self::assertSame('r_0002', $this->s->manifests->currentId());
        self::assertSame('ready', $this->s->manifests->release('r_0002')->status);
        self::assertTrue($this->s->switch->repair());
        self::assertSame('r_0002', $this->s->switch->liveId());
    }

    public function test_leftovers_of_a_crash_are_replaced(): void
    {
        mkdir($this->site->paths->rendered('r_0002'));
        touch($this->site->paths->rendered('r_0002') . '/old.html');
        mkdir($this->site->paths->public . '/releases/.r_0002.tmp.0123456789ab');
        $this->clock->advance('+1 day');
        self::assertSame(RerenderOutcome::Released, $this->runNow());
        self::assertFileDoesNotExist($this->site->paths->rendered('r_0002') . '/old.html');
        self::assertSame(['r_0001', 'r_0002'], $this->folders());
    }

    public function test_code_changed_while_rendering_stops(): void
    {
        $this->clock->advance('+1 day');
        $this->today->during = fn () => $this->site->writeTemplate('404.html.twig', 'half-finished');
        self::assertSame(RerenderOutcome::CodeChanged, $this->runNow());
        $this->assertUntouched();
    }
}
