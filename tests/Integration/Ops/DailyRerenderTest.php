<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\Config;
use ChatCms\Ops\DailyRerender;
use ChatCms\Release\ReleaseService;
use ChatCms\Store\LockFile;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Tests\Support\TodayRoute;
use PHPUnit\Framework\TestCase;

/** Published at 11:00 in Prague (10:00 UTC) on 2026-12-03; the local midnight is 23:00 UTC. */
final class DailyRerenderTest extends TestCase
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
        $this->today = new TodayRoute($this->clock, 'Europe/Prague');
        $this->rel = $this->s->releases(renderer: $this->s->rendererWith($this->today));
        $this->s->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => []], null);
        $this->publish();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function publish(): void
    {
        $this->rel->publish(Actors::publisher(), 'x', $this->s->manifests->draft()->revision);
    }

    private function daily(bool $on = true, ?ReleaseService $rel = null): DailyRerender
    {
        $config = new Config('https://example.com', false, 20, [], timezone: 'Europe/Prague', dailyRerender: $on);
        return new DailyRerender($this->site->paths, $config, $this->s->manifests, $rel ?? $this->rel, $this->clock);
    }

    private function file(): string
    {
        return $this->site->paths->data . '/daily-rerender.json';
    }

    private function live(): ?string
    {
        return $this->s->manifests->currentId();
    }

    public function test_off_does_nothing(): void
    {
        $this->clock->advance('+2 days');
        self::assertNull($this->daily(on: false)->maybeRun());
        self::assertFileDoesNotExist($this->file());
    }

    public function test_not_installed_does_nothing(): void
    {
        unlink($this->site->paths->releases() . '/current.json');
        $this->clock->advance('+2 days');
        self::assertNull($this->daily()->maybeRun());
        self::assertFileDoesNotExist($this->file());
    }

    public function test_due_after_local_midnight(): void
    {
        $this->clock->advance('+12 hours 59 minutes 59 seconds');
        self::assertNull($this->daily()->maybeRun());
        $this->clock->advance('+1 second');
        self::assertSame('done', $this->daily()->maybeRun());
        self::assertSame('r_0002', $this->live());
        self::assertSame('2026-12-04', file_get_contents($this->site->paths->rendered('r_0002') . '/today.html'));
    }

    public function test_a_publish_today_is_enough(): void
    {
        $this->clock->advance('+14 hours');
        $this->publish();
        self::assertNull($this->daily()->maybeRun());
    }

    public function test_runs_once_a_day_also_without_changes(): void
    {
        $rel = $this->s->releases();   // without today.html every day looks the same
        $rel->publish(Actors::publisher(), 'plain', $this->s->manifests->draft()->revision);
        $this->clock->advance('+1 day');
        self::assertSame('done', $this->daily(rel: $rel)->maybeRun());
        $this->clock->advance('+2 hours');
        self::assertNull($this->daily(rel: $rel)->maybeRun());
        $state = $this->daily()->state();
        self::assertSame('done', $state['outcome']);
        self::assertSame('2026-12-04', $state['done_day']);
        self::assertSame('r_0002', $state['done_release']);
        self::assertSame('r_0002', $this->live());
        $this->clock->advance('+1 day');
        self::assertSame('done', $this->daily(rel: $rel)->maybeRun());
    }

    public function test_due_again_after_a_rollback(): void
    {
        $this->clock->advance('+1 day');
        self::assertSame('done', $this->daily()->maybeRun());
        $this->rel->rollback(Actors::publisher(), 'r_0001');
        self::assertSame('done', $this->daily()->maybeRun());
        self::assertSame('r_0003', $this->live());
    }

    public function test_a_failure_is_retried_after_an_hour(): void
    {
        $this->clock->advance('+1 day');
        $this->today->during = static fn () => throw new \RuntimeException('boom');
        self::assertSame('failed', $this->daily()->maybeRun());
        self::assertSame('boom', $this->daily()->state()['error']);
        self::assertSame('r_0001', $this->live());
        $this->clock->advance('+3599 seconds');
        self::assertNull($this->daily()->maybeRun());
        $this->clock->advance('+1 second');
        self::assertSame('failed', $this->daily()->maybeRun());
    }

    public function test_a_publish_after_a_failure_needs_no_run(): void
    {
        $this->clock->advance('+1 day');
        $this->today->during = static fn () => throw new \RuntimeException('boom');
        $this->daily()->maybeRun();
        $this->today->during = null;
        $this->publish();
        $this->clock->advance('+2 hours');
        self::assertNull($this->daily()->maybeRun());
    }

    public function test_changed_code(): void
    {
        $this->site->writeTemplate('404.html.twig', 'half-finished');
        $this->clock->advance('+1 day');
        self::assertSame('code_changed', $this->daily()->maybeRun());
        self::assertSame('r_0001', $this->live());
    }

    public function test_a_busy_publish(): void
    {
        $this->clock->advance('+1 day');
        $this->s->publishLock->run(function (): void {
            self::assertSame('busy', $this->daily()->maybeRun());
        });
        self::assertNull($this->daily()->state()['error']);
        self::assertSame('r_0001', $this->live());
    }

    public function test_a_second_run_at_the_same_time_does_nothing(): void
    {
        $this->clock->advance('+1 day');
        $h = LockFile::open($this->site->paths->locks() . '/daily-rerender.lock');
        self::assertTrue(flock($h, LOCK_EX | LOCK_NB));
        self::assertNull($this->daily()->maybeRun());
        self::assertFileDoesNotExist($this->file());
        fclose($h);
        self::assertSame('done', $this->daily()->maybeRun());
    }

    public function test_a_damaged_state_file_counts_as_none(): void
    {
        $this->clock->advance('+1 day');
        foreach (['not json', '{"attempt_at": "x", "done_day": 5}'] as $damaged) {
            file_put_contents($this->file(), $damaged);
            self::assertSame(['attempt_at' => null, 'outcome' => null, 'error' => null, 'done_day' => null, 'done_release' => null], $this->daily()->state());
        }
        self::assertSame('done', $this->daily()->maybeRun());
        self::assertSame('done', json_decode((string) file_get_contents($this->file()), true)['outcome']);
    }

    public function test_no_run_when_the_state_cannot_be_written(): void
    {
        mkdir($this->file());
        $this->clock->advance('+1 day');
        self::assertNull(@$this->daily()->maybeRun());   // rename() warns before the exception
        self::assertSame('r_0001', $this->live());
    }

    public function test_the_error_has_no_server_path(): void
    {
        $p = $this->site->paths;
        $this->clock->advance('+1 day');
        $this->today->during = static fn () => throw new \RuntimeException("Cannot read $p->app/a, $p->data/b, $p->public/c " . str_repeat('ž', 400));
        self::assertSame('failed', $this->daily()->maybeRun());
        $error = (string) $this->daily()->state()['error'];
        self::assertStringStartsWith('Cannot read app/a, data/b, public_html/c ž', $error);
        self::assertStringNotContainsString($this->site->root(), $error);
        self::assertSame(300, mb_strlen($error, 'UTF-8'));
    }

    public function test_crossing_midnight(): void
    {
        $this->clock->advance('+1 day +12 hours +59 minutes');   // 23:59 in Prague on 2026-12-04
        $this->today->during = function (): void {
            $this->clock->advance('+5 minutes');
            $this->today->during = null;
        };
        self::assertSame('done', $this->daily()->maybeRun());
        self::assertSame('2026-12-04', $this->daily()->state()['done_day']);
        self::assertSame('done', $this->daily()->maybeRun());
        self::assertSame('2026-12-05', $this->daily()->state()['done_day']);
        self::assertSame('2026-12-05', file_get_contents($this->site->paths->rendered((string) $this->live()) . '/today.html'));
    }

    public function test_an_attempt_in_the_future_does_not_block(): void
    {
        $this->clock->advance('+1 day');
        file_put_contents($this->file(), json_encode(['attempt_at' => $this->clock->now()->getTimestamp() + 86400, 'outcome' => 'failed']));
        self::assertSame('done', $this->daily()->maybeRun());
    }

    public function test_the_app_wires_it(): void
    {
        $app = $this->site->boot(new Config('https://example.com', false, 20, [], dailyRerender: true));
        self::assertNull($app->dailyRerender()->maybeRun());   // published today
    }

    /** A run the host kills leaves the state as it was while the pages rendered. */
    private function killedRun(): void
    {
        $during = '';
        $this->today->during = function () use (&$during): void {
            $during = (string) file_get_contents($this->file());
        };
        self::assertSame('done', $this->daily()->maybeRun());
        $this->today->during = null;
        $this->s->manifests->setCurrentId('r_0001');
        file_put_contents($this->file(), $during);
    }

    public function test_runs_killed_every_hour_stay_a_failure(): void
    {
        $this->clock->advance('+1 day');
        $this->killedRun();
        self::assertNull($this->daily()->failure(), 'it may still be running');
        $this->clock->advance('+1 hour');
        self::assertStringContainsString('did not finish', (string) $this->daily()->failure());
        $this->killedRun();
        $this->clock->advance('+1 minute');
        self::assertStringContainsString('did not finish', (string) $this->daily()->failure());
        $this->clock->advance('+1 hour');
        self::assertSame('done', $this->daily()->maybeRun());
        self::assertNull($this->daily()->failure());
    }

    public function test_a_failure_stays_known_during_the_next_attempt(): void
    {
        $this->clock->advance('+1 day');
        $this->today->during = static fn () => throw new \RuntimeException('boom');
        $this->daily()->maybeRun();
        $this->clock->advance('+1 hour');
        $this->s->publishLock->run(fn () => self::assertSame('busy', $this->daily()->maybeRun()));
        self::assertSame('boom', $this->daily()->failure());
    }

    public function test_a_publish_ends_a_failure_for_good(): void
    {
        $this->clock->advance('+1 day');
        $this->today->during = static fn () => throw new \RuntimeException('boom');
        $this->daily()->maybeRun();
        $this->today->during = null;
        $this->clock->advance('+1 minute');
        $this->publish();
        self::assertNull($this->daily()->failure());
        $this->clock->advance('+1 day');
        $this->s->publishLock->run(fn () => self::assertSame('busy', $this->daily()->maybeRun()));
        self::assertNull($this->daily()->failure());
    }
}
