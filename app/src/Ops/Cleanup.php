<?php

declare(strict_types=1);

namespace ChatCms\Ops;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Clock;
use ChatCms\Error\Busy;
use ChatCms\Release\Retention;
use ChatCms\Store\LockFile;
use ChatCms\Store\PublishLock;

/**
 * The hourly housekeeping that runs at the end of a normal request (shared hosting has no cron):
 * expired auth records, releases stuck in rendering, old release folders, abandoned media, old exports.
 */
final class Cleanup
{
    public const INTERVAL = 3600;
    private const EXPORT_MAX_AGE = 86400;
    private const STAGING_MAX_AGE = 3600;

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
        $result = [];
        $result['auth_records'] = $this->step('auth_records', fn (): int => (new AuthStore($app->paths, $this->clock))->purgeExpired());
        // Both touch release folders, so they never run while a publish, rollback or re-render holds the publish lock.
        $result['stale_releases'] = $this->step('stale_releases', fn (): int => $this->unlessPublishing(fn (): int => $app->releases->sweepStale()));
        $result['retention'] = $this->step('retention', fn (): int => $this->unlessPublishing(fn (): int => count(
            (new Retention($app->paths, $app->manifests, $app->live))->prune($app->config->retention),
        )));
        $result['abandoned_media'] = $this->step('abandoned_media', function () use ($app, &$stagingStale): int {
            $stagingStale = $this->countStaleStaging();   // sweepAbandoned clears them right after
            return count($app->media->sweepAbandoned());
        });
        $result['staging'] = $result['abandoned_media'] < 0 ? -1 : max(0, $stagingStale - $this->countStaleStaging());
        $result['exports'] = $this->step('exports', fn (): int => $this->removeOldExports());
        return $result;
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
        $staging = $this->app->paths->mediaStaging();
        $old = time() - self::STAGING_MAX_AGE;   // real time, like sweepAbandoned()
        $n = 0;
        foreach (is_dir($staging) ? (scandir($staging) ?: []) : [] as $name) {
            $path = "$staging/$name";
            if ($name !== '.' && $name !== '..' && !is_link($path) && is_dir($path) && (int) filemtime($path) < $old) {
                $n++;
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
            self::removeTree($path);
            if (!file_exists($path) && !is_link($path)) {
                $n++;
            }
        }
        return $n;
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            @unlink($path);
            return;
        }
        foreach (scandir($path) ?: [] as $f) {
            if ($f !== '.' && $f !== '..') {
                self::removeTree("$path/$f");
            }
        }
        @rmdir($path);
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
