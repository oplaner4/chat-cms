<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\App;
use ChatCms\Ops\DailyRerender;

/** Whether 'daily_rerender' keeps the live pages current. */
final class DailyRerenderCheck
{
    private const string ID = 'daily_rerender';

    public function __construct(private App $app)
    {
    }

    public function run(): CheckResult
    {
        if (!$this->app->config->dailyRerender) {
            return new CheckResult(self::ID, 'ok', 'The daily re-render is off');
        }
        $live = $this->app->manifests->currentId();
        $at = $live === null ? null : $this->app->manifests->release($live)?->at;
        if ($at === null) {
            return new CheckResult(self::ID, 'ok', 'The daily re-render starts once the site is installed');
        }
        $state = $this->app->dailyRerender()->state();
        $rendered = new \DateTimeImmutable($at);
        $failure = $this->failure($state, $rendered->getTimestamp());
        if ($failure !== null) {
            return new CheckResult(self::ID, 'fail', "The last daily re-render failed, so lists by date may be out of date: $failure");
        }
        if ($state['outcome'] === 'code_changed' && $this->app->releases->codeChanged()) {
            return new CheckResult(self::ID, 'warn', 'The daily re-render waits because templates or schema changed: run the rerender tool (or cms render)');
        }
        $zone = $this->app->config->zone();
        $day = $rendered->setTimezone($zone)->format('Y-m-d');
        if ($state['done_release'] === $live) {
            $day = max($day, (string) $state['done_day']);
        }
        if ($day < $this->app->clock->now()->setTimezone($zone)->modify('-1 day')->format('Y-m-d')) {
            return new CheckResult(self::ID, 'warn', "The pages were last rendered on $day: nothing seems to call /_tick. Set up a call every hour, see Daily re-render in docs/operating.md");
        }
        return new CheckResult(self::ID, 'ok', "The pages are rendered again every day ({$zone->getName()} time), last on $day");
    }

    /**
     * Why the last attempt failed, null when it did not or when the live release is newer.
     *
     * @param array{attempt_at: ?int, outcome: ?string, error: ?string, done_day: ?string, done_release: ?string} $state
     */
    private function failure(array $state, int $renderedAt): ?string
    {
        if ($state['attempt_at'] === null || $state['attempt_at'] < $renderedAt) {
            return null;
        }
        $killed = $state['outcome'] === 'running'
            && $this->app->clock->now()->getTimestamp() - $state['attempt_at'] >= DailyRerender::RETRY_AFTER;
        return match (true) {
            $killed => "it did not finish; the host's time limit may be too short",
            $state['outcome'] === 'failed' => $state['error'] ?? 'unknown error',
            default => null,
        };
    }
}
