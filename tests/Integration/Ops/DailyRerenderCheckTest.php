<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Ops\Health\CheckResult;
use ChatCms\Ops\Health\DailyRerenderCheck;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class DailyRerenderCheckTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->site = TempSite::createDemo();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->app()->installer->install();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function app(bool $on = true): App
    {
        return App::boot($this->site->paths, new Config('https://example.com', false, 20, [], timezone: 'Europe/Prague', dailyRerender: $on), $this->clock);
    }

    private function check(bool $on = true): CheckResult
    {
        $r = (new DailyRerenderCheck($this->app($on)))->run();
        self::assertSame('daily_rerender', $r->id);
        self::assertStringNotContainsString($this->site->root(), $r->message);
        return $r;
    }

    /** @param array<string, mixed> $state */
    private function state(array $state, int $age = 0): void
    {
        file_put_contents($this->site->paths->data . '/daily-rerender.json', json_encode($state + ['attempt_at' => $this->clock->now()->getTimestamp() - $age]));
    }

    private function assertCheck(string $status, string $text): void
    {
        $r = $this->check();
        self::assertSame($status, $r->status, $r->message);
        self::assertStringContainsString($text, $r->message);
    }

    public function test_off(): void
    {
        $this->clock->advance('+9 days');
        $this->state(['outcome' => 'failed', 'error' => 'boom']);
        $r = $this->check(on: false);
        self::assertSame('ok', $r->status);
        self::assertSame('The daily re-render is off', $r->message);
    }

    public function test_up_to_date_today_and_yesterday(): void
    {
        $this->assertCheck('ok', 'Europe/Prague');
        $this->clock->advance('2026-12-04T22:59:59Z');   // still the day after in Prague
        $this->assertCheck('ok', 'Europe/Prague');
    }

    public function test_nothing_calls_it(): void
    {
        $this->clock->advance('2026-12-04T23:00:00Z');   // two days later in Prague
        $this->assertCheck('warn', '/_tick');
    }

    public function test_a_run_counts_as_fresh_only_for_the_live_release(): void
    {
        $this->clock->advance('+5 days');
        $this->state(['outcome' => 'done', 'done_day' => '2026-12-08', 'done_release' => 'r_0001']);
        $this->assertCheck('ok', 'Europe/Prague');
        $this->state(['outcome' => 'done', 'done_day' => '2026-12-08', 'done_release' => 'r_0009']);
        $this->assertCheck('warn', '/_tick');
    }

    public function test_changed_code_until_a_rerender(): void
    {
        $this->clock->advance('+1 day');
        $this->state(['outcome' => 'code_changed']);
        $this->site->writeTemplate('extra.html.twig', 'new');
        $this->assertCheck('warn', 'rerender');
        $this->app()->releases->rerender(Actors::publisher());
        $this->assertCheck('ok', 'Europe/Prague');
    }

    public function test_a_failure_until_a_publish(): void
    {
        $this->clock->advance('+1 day');
        $this->state(['outcome' => 'failed', 'error' => 'about.html: boom']);
        $this->assertCheck('fail', 'about.html: boom');
        $this->clock->advance('+1 minute');
        $app = $this->app();
        $app->releases->publish(Actors::publisher(), 'x', $app->manifests->draft()->revision);
        $this->assertCheck('ok', 'Europe/Prague');
    }

    public function test_a_killed_run_is_a_failure_after_an_hour(): void
    {
        $this->clock->advance('+1 day');
        $this->state(['outcome' => 'running'], age: 10);
        $this->assertCheck('ok', 'Europe/Prague');
        $this->state(['outcome' => 'running'], age: 3601);
        $this->assertCheck('fail', 'did not finish');
    }

    public function test_a_second_attempt_after_a_killed_one_is_still_a_failure(): void
    {
        $this->clock->advance('+1 day');
        $this->state(['outcome' => 'running', 'error' => 'it did not finish'], age: 60);
        $this->assertCheck('fail', 'did not finish');
    }
}
