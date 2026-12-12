<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Clock;
use ChatCms\Error\Busy;
use ChatCms\Fs;
use ChatCms\Media\S3\StorageError;
use ChatCms\Release\Retention;
use ChatCms\Store\LockFile;
use ChatCms\Store\PublishLock;

/**
 * The hourly housekeeping that runs at the end of a normal request (shared hosting has no cron):
 * expired auth records, releases stuck in rendering, old release folders, abandoned media, old exports.
 * The media sweep lists every stored id, which costs requests on a bucket: it runs only every sweepEvery() seconds
 * (data/media-sweep-last), and stale staging folders are cleared on every run either way. With driver 's3' the same
 * daily sweep also deletes `incoming/` objects (direct uploads never completed) older than a day.
 */
final class Cleanup
{
    public const int INTERVAL = 3600;
    private const int EXPORT_MAX_AGE = 86400;
    private const int STAGING_MAX_AGE = 3600;
    private const int INCOMING_MAX_AGE = 86400;

    public function __construct(private App $app, private Clock $clock)
    {
    }

    /**
     * Runs when the last run (data/cleanup-last, a unix time) is at least INTERVAL ago and no other run holds
     * data/locks/cleanup.lock.
     *
     * @return ?array<string,int> step => count, null when skipped
     */
    public function maybeRun(): ?array
    {
        $p = $this->app->paths;
        $h = LockFile::open($p->locks() . '/cleanup.lock');
        try {
            if (!flock($h, LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                $now = $this->clock->now()->getTimestamp();
                $last = @file_get_contents($p->data . '/cleanup-last');
                if ($last !== false && preg_match('/^\d{1,12}$/D', trim($last)) === 1 && $now >= (int) trim($last) && $now - (int) trim($last) < self::INTERVAL) {
                    return null;
                }
                // Stamped before the steps: a crashing step must not make every request retry it.
                if (@file_put_contents($p->data . '/cleanup-last', (string) $now, LOCK_EX) === false) {
                    return null; // cannot record the run: better skipping than running on every request
                }
                return $this->run();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }

    /**
     * Every step; a step that throws is logged and counted as -1, the rest still run.
     *
     * @return array<string,int>
     */
    public function run(): array
    {
        $app = $this->app;
        $stagingStale = 0;
        $due = false;
        $previous = null;
        $result = [];
        $result['auth_records'] = $this->step('auth_records', fn (): int => (new AuthStore($app->paths, $this->clock))->purgeExpired());
        // Both touch release folders, so they never run while a publish, rollback or re-render holds the publish lock.
        $result['stale_releases'] = $this->step('stale_releases', fn (): int => $this->unlessPublishing(fn (): int => $app->releases->sweepStale()));
        $result['retention'] = $this->step('retention', fn (): int => $this->unlessPublishing(fn (): int => count(
            (new Retention($app->paths, $app->manifests, $app->live))->prune($app->config->retention),
        )));
        $result['abandoned_media'] = $this->step('abandoned_media', function () use ($app, &$stagingStale, &$due, &$previous): int {
            $stagingStale = $this->countStaleStaging();   // cleared right after, by either branch
            $due = $this->sweepDue($previous);
            if (!$due) {
                $app->media->clearStaleStaging();
                return 0;
            }
            try {
                return count($app->media->sweepAbandoned());
            } catch (StorageError $e) {
                // The bucket could not be listed: nothing was swept, so the stamp goes back and the next hourly run
                // tries again instead of waiting a day. Stale staging is still cleared.
                $this->restoreSweepStamp($previous);
                $app->media->clearStaleStaging();
                throw $e;
            }
        });
        $result['staging'] = $result['abandoned_media'] < 0 ? -1 : max(0, $stagingStale - $this->countStaleStaging());
        if ($app->config->storage?->isS3() === true) {
            $result['incoming'] = $this->step('incoming', fn (): int => $due ? $this->sweepIncoming($previous) : 0);
        }
        $result['exports'] = $this->step('exports', fn (): int => $this->removeOldExports());
        return $result;
    }

    /**
     * Whether the media sweep runs now: always when listing the store costs nothing (sweepEvery 0), else when
     * data/media-sweep-last (a unix time) is at least sweepEvery() seconds ago, missing, unreadable or in the future;
     * then it is stamped first, like data/cleanup-last, and `$previous` gets the stamp it replaced (null: none).
     */
    private function sweepDue(?string &$previous): bool
    {
        $every = $this->app->media->sweepEvery();
        if ($every <= 0) {
            return true;
        }
        $file = $this->app->paths->data . '/media-sweep-last';
        $now = $this->clock->now()->getTimestamp();
        $raw = @file_get_contents($file);
        $last = trim((string) $raw);
        if (preg_match('/^\d{1,12}$/D', $last) === 1 && $now >= (int) $last && $now - (int) $last < $every) {
            return false;
        }
        $previous = $raw === false ? null : $raw;
        return @file_put_contents($file, (string) $now, LOCK_EX) !== false;   // cannot record it: skip rather than list every hour
    }

    /**
     * Deletes the `incoming/` objects older than INCOMING_MAX_AGE (real time, like the bucket's); when the bucket
     * cannot be listed, the sweep stamp goes back as for the media sweep, so the next hourly run tries again.
     */
    private function sweepIncoming(?string $previous): int
    {
        try {
            return $this->app->s3?->sweepIncoming(time() - self::INCOMING_MAX_AGE) ?? 0;
        } catch (StorageError $e) {
            $this->restoreSweepStamp($previous);
            throw $e;
        }
    }

    private function restoreSweepStamp(?string $previous): void
    {
        $file = $this->app->paths->data . '/media-sweep-last';
        if ($previous === null) {
            @unlink($file);
        } else {
            @file_put_contents($file, $previous, LOCK_EX);
        }
    }

    /** @param \Closure(): int $fn @return int 0 (skipped until the next run) while a publish is running */
    private function unlessPublishing(\Closure $fn): int
    {
        try {
            return (new PublishLock($this->app->paths))->run($fn);
        } catch (Busy) {
            return 0;
        }
    }

    /** @param \Closure(): int $fn */
    private function step(string $name, \Closure $fn): int
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            $this->log($name, $e);
            return -1;
        }
    }

    private function countStaleStaging(): int
    {
        $old = time() - self::STAGING_MAX_AGE;   // real time, like sweepAbandoned()
        $n = 0;
        foreach ([$this->app->paths->mediaStaging(), $this->app->paths->filesStaging()] as $staging) {
            foreach (is_dir($staging) ? (scandir($staging) ?: []) : [] as $name) {
                $path = "$staging/$name";
                if ($name !== '.' && $name !== '..' && !is_link($path) && is_dir($path) && (int) filemtime($path) < $old) {
                    $n++;
                }
            }
        }
        return $n;
    }

    private function removeOldExports(): int
    {
        $dir = $this->app->paths->data . '/exports';
        if (!file_exists($dir)) {
            return 0;
        }
        if (!is_dir($dir)) {
            throw new \RuntimeException('exports is not a directory');
        }
        $old = $this->clock->now()->getTimestamp() - self::EXPORT_MAX_AGE;
        $n = 0;
        foreach (scandir($dir) ?: [] as $name) {
            $path = "$dir/$name";
            if ($name === '.' || $name === '..' || (int) @filemtime($path) >= $old) {
                continue;
            }
            Fs::removeTree($path);
            if (!file_exists($path) && !is_link($path)) {
                $n++;
            }
        }
        return $n;
    }

    /** Class name only: no message (it may hold a path), logging never throws. */
    private function log(string $step, \Throwable $e): void
    {
        try {
            $dir = $this->app->paths->data . '/logs';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($dir . '/cleanup.log', json_encode([
                'at' => $this->clock->now()->format('c'),
                'step' => $step,
                'class' => get_class($e),
            ], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable) {
            // logging must never throw
        }
    }
}
