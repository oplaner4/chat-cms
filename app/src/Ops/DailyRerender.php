<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\Actor;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Error\Busy;
use ChatCms\Paths;
use ChatCms\Release\ReleaseService;
use ChatCms\Release\RerenderOutcome;
use ChatCms\Role;
use ChatCms\Store\JsonFile;
use ChatCms\Store\LockFile;
use ChatCms\Store\ManifestStore;

/**
 * Renders the live site again once per day of the site's time zone ('daily_rerender' in config.php), so lists by date
 * stay current. Called at the end of requests; almost every call only reads the live release and data/daily-rerender.json.
 *
 * @phpstan-type State array{attempt_at: ?int, outcome: ?string, error: ?string, done_day: ?string, done_release: ?string}
 */
final class DailyRerender
{
    /** Seconds until an attempt that did not finish is repeated. */
    public const int RETRY_AFTER = 3600;

    private const int MAX_ERROR = 300;
    private const string KILLED = "it did not finish; the host's time or memory limit may be too low";

    public function __construct(
        private readonly Paths $p,
        private readonly Config $c,
        private readonly ManifestStore $m,
        private readonly ReleaseService $r,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Runs when a run is due and no other one is running. Never throws.
     *
     * @return ?string null when nothing was tried, else 'done', 'code_changed', 'busy' or 'failed' (see state())
     */
    public function maybeRun(): ?string
    {
        try {
            if (!$this->mayTry()) {
                return null;
            }
            $h = LockFile::open($this->p->locks() . '/daily-rerender.lock');
            try {
                // Checked again: another request may have finished a run since the first check.
                return flock($h, LOCK_EX | LOCK_NB) && $this->mayTry() ? $this->run() : null;
            } finally {
                fclose($h);
            }
        } catch (\Throwable) {
            return null;   // the state cannot be read or written: better no run than one on every request
        }
    }

    /**
     * Why the live pages were not rendered again, null when no attempt since their last render failed. A failure stays
     * until a run finishes or somebody publishes, also while the next attempt runs.
     */
    public function failure(): ?string
    {
        $state = $this->state();
        return $this->unresolved($state, $this->clock->now()->getTimestamp() - (int) $state['attempt_at'] >= self::RETRY_AFTER);
    }

    /**
     * The last attempt (a unix time, how it ended and the error that is not resolved yet) and the last finished run (its day in the site's
     * zone and the release that was live after it). An attempt that is running or was killed has outcome 'running'.
     * All null when there is no state or it is damaged.
     *
     * @return State
     */
    public function state(): array
    {
        try {
            $raw = JsonFile::read($this->file()) ?? [];
        } catch (\RuntimeException) {
            $raw = [];
        }
        $text = static fn (string $key): ?string => is_string($raw[$key] ?? null) ? $raw[$key] : null;
        return [
            'attempt_at' => is_int($raw['attempt_at'] ?? null) ? $raw['attempt_at'] : null,
            'outcome' => $text('outcome'),
            'error' => $text('error'),
            'done_day' => $text('done_day'),
            'done_release' => $text('done_release'),
        ];
    }

    private function mayTry(): bool
    {
        return $this->due($this->clock->now()) && !$this->triedLately();
    }

    /** Whether the live pages were not rendered on the day of $now yet, by a person or by a run. */
    private function due(\DateTimeImmutable $now): bool
    {
        $live = $this->c->dailyRerender ? $this->m->currentId() : null;
        if ($live === null) {
            return false;
        }
        $today = $this->day($now);
        $at = $this->m->release($live)?->at;
        if ($at !== null && $this->day(new \DateTimeImmutable($at)) === $today) {
            return false;
        }
        $state = $this->state();
        return $state['done_day'] !== $today || $state['done_release'] !== $live;
    }

    private function triedLately(): bool
    {
        $state = $this->state();
        if ($state['attempt_at'] === null || $state['outcome'] === 'done') {
            return false;
        }
        $age = $this->clock->now()->getTimestamp() - $state['attempt_at'];
        return $age >= 0 && $age < self::RETRY_AFTER;
    }

    /**
     * @param State $state
     * @param bool $dead whether an attempt with the outcome 'running' cannot be running any more
     */
    private function unresolved(array $state, bool $dead): ?string
    {
        $live = $this->m->currentId();
        $at = $live === null ? null : $this->m->release($live)?->at;
        if ($state['attempt_at'] === null || $at === null || $state['attempt_at'] < (new \DateTimeImmutable($at))->getTimestamp()) {
            return null;
        }
        return $state['error'] ?? ($dead && $state['outcome'] === 'running' ? self::KILLED : null);
    }

    /** Caller holds the lock, so an earlier attempt that is still 'running' in the state was killed. */
    private function run(): ?string
    {
        $before = $this->state();
        $start = $this->clock->now();
        // Written before the work: a run that is killed must not be repeated by every request.
        $attempt = ['attempt_at' => $start->getTimestamp(), 'outcome' => 'running', 'error' => $this->unresolved($before, true)] + $before;
        JsonFile::writeAtomic($this->file(), $attempt);
        try {
            $actor = new Actor('system', 'Daily re-render', Role::Publisher, 'cron');
            $after = match ($this->r->rerenderIfChanged($actor, $start, fn (): bool => $this->due($start))) {
                RerenderOutcome::NotDue => $before,
                RerenderOutcome::CodeChanged => ['outcome' => 'code_changed', 'error' => null] + $attempt,
                RerenderOutcome::Unchanged, RerenderOutcome::Released => ['outcome' => 'done', 'error' => null, 'done_day' => $this->day($start), 'done_release' => $this->m->currentId()] + $attempt,
            };
        } catch (Busy) {
            $after = ['outcome' => 'busy'] + $attempt;
        } catch (\Throwable $e) {
            $after = ['outcome' => 'failed', 'error' => $this->message($e)] + $attempt;
        }
        JsonFile::writeAtomic($this->file(), $after);
        return $after === $before ? null : $after['outcome'];
    }

    private function day(\DateTimeImmutable $t): string
    {
        return $t->setTimezone($this->c->zone())->format('Y-m-d');
    }

    /** The message for site_health: without the server's paths, and short. */
    private function message(\Throwable $e): string
    {
        $text = strtr($e->getMessage(), [$this->p->app => 'app', $this->p->data => 'data', $this->p->public => 'public_html']);
        return mb_substr(mb_scrub($text, 'UTF-8'), 0, self::MAX_ERROR, 'UTF-8');
    }

    private function file(): string
    {
        return $this->p->data . '/daily-rerender.json';
    }
}
