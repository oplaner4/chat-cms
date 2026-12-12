<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Ops\Cleanup;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class CleanupTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-04T10:00:00Z');
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function app(int $retention = 20): App
    {
        return App::boot($this->site->paths, new Config('https://example.com', false, $retention, [], [], null, Config::MEDIA_DEFAULTS), $this->clock);
    }

    private function cleanup(int $retention = 20): Cleanup
    {
        return new Cleanup($this->app($retention), $this->clock);
    }

    private function savePage(App $app, string $title, ?string $image = null, ?int $base = null): int
    {
        $hero = ['type' => 'hero', 'title' => $title] + ($image === null ? [] : ['image' => $image]);
        return $app->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => $title, 'description' => 'D', 'blocks' => [$hero]], $base);
    }

    public function test_runs_at_most_hourly(): void
    {
        $c = $this->cleanup();
        $first = $c->maybeRun();
        self::assertIsArray($first);
        self::assertSame(['auth_records', 'stale_releases', 'retention', 'abandoned_media', 'staging', 'exports'], array_keys($first));
        self::assertSame((string) $this->clock->now()->getTimestamp(), file_get_contents($this->site->paths->data . '/cleanup-last'));
        self::assertNull($c->maybeRun());
        $this->clock->advance('+3599 seconds');
        self::assertNull($c->maybeRun());
        $this->clock->advance('+2 seconds');
        self::assertIsArray($c->maybeRun());
    }

    public function test_cleanup_keeps_what_is_live(): void
    {
        $p = $this->site->paths;
        $big = $this->app(30);
        $imageId = $big->media->add(Actors::editor(), ImageFixtures::png(10, 10), 'x')->id;
        $v = $this->savePage($big, 'T0', $imageId);
        $ids = [];
        for ($i = 1; $i <= 22; $i++) {
            $v = $this->savePage($big, "T$i", $i === 1 ? $imageId : null, $v);
            $ids[] = $big->releases->publish(Actors::publisher(), "n$i", $big->manifests->draft()->revision)->id;
        }
        self::assertCount(22, glob($p->public . '/releases/r_*', GLOB_ONLYDIR));
        self::assertSame($ids[21], $big->live->liveId());

        // The live pointer sits on the oldest release (e.g. a later release failed to switch): its folder must survive.
        $big->live->point($ids[0]);
        self::assertSame($ids[0], $big->live->liveId());

        $store = new AuthStore($p, $this->clock);
        $store->put('sessions', 'live', ['u' => 1], 86400 * 3);
        $store->put('sessions', 'dead', ['u' => 1], 60);
        $store->put('refresh_tokens', 'live', ['u' => 1], 86400 * 30);
        $store->put('refresh_tokens', 'dead', ['u' => 1], 120);

        // Media used only by an old page version stays; a 2-day-old unused upload stays.
        $unused = $big->media->add(Actors::editor(), ImageFixtures::png(11, 11), 'u')->id;

        $this->clock->advance('+2 days');
        $result = $this->cleanup(20)->run();

        self::assertSame(2, $result['auth_records']);
        self::assertNull($store->get('sessions', 'dead'));
        self::assertNull($store->get('refresh_tokens', 'dead'));
        self::assertSame(['u' => 1], $store->get('sessions', 'live'));
        self::assertSame(['u' => 1], $store->get('refresh_tokens', 'live'));

        $kept = array_filter(glob($p->public . '/releases/r_*', GLOB_ONLYDIR), 'is_dir');
        $names = array_map('basename', $kept);
        sort($names);
        self::assertContains($ids[0], $names, 'the live release is kept although it is older than the newest 20');
        self::assertCount(21, $names, 'newest 20 plus the one the pointer names');
        self::assertSame(1, $result['retention']);
        self::assertNotContains($ids[1], $names);
        self::assertDirectoryExists($p->media() . "/$imageId", 'used by an old page version');
        self::assertDirectoryExists($p->media() . "/$unused", 'unused for 2 days only');
    }

    public function test_stale_rendering_release_becomes_failed(): void
    {
        $app = $this->app();
        $this->savePage($app, 'T');
        $r = $app->releases->publish(Actors::publisher(), 'one', $app->manifests->draft()->revision);
        $m = $app->manifests->release($r->id);
        $m->status = 'rendering';
        $app->manifests->saveRelease($m);
        $this->clock->advance('+11 minutes');
        $result = $this->cleanup()->run();
        self::assertSame(1, $result['stale_releases']);
        self::assertSame('failed', $app->manifests->release($r->id)->status);
    }

    public function test_removes_old_exports_and_tmp_files(): void
    {
        $p = $this->site->paths;
        mkdir($p->data . '/exports', 0775, true);
        $now = $this->clock->now()->getTimestamp();
        file_put_contents($p->data . '/exports/old.zip', 'x');
        file_put_contents($p->data . '/exports/new.zip', 'x');
        touch($p->data . '/exports/old.zip', $now - 25 * 3600);
        touch($p->data . '/exports/new.zip', $now - 3600);
        mkdir($p->data . '/auth/sessions', 0770, true);
        file_put_contents($p->data . '/auth/sessions/abc.json.tmp.123', '{');
        touch($p->data . '/auth/sessions/abc.json.tmp.123', time() - 3600);

        $result = $this->cleanup()->run();

        self::assertSame(1, $result['exports']);
        self::assertFileDoesNotExist($p->data . '/exports/old.zip');
        self::assertFileExists($p->data . '/exports/new.zip');
        self::assertFileDoesNotExist($p->data . '/auth/sessions/abc.json.tmp.123');
    }

    public function test_cleanup_failure_never_reaches_response(): void
    {
        $p = $this->site->paths;
        file_put_contents($p->data . '/exports', 'not a directory');
        $result = $this->cleanup()->maybeRun();
        self::assertIsArray($result);
        self::assertSame(-1, $result['exports']);
        self::assertSame(0, $result['auth_records']);
        self::assertSame(0, $result['retention']);
        $log = (string) file_get_contents($p->data . '/logs/cleanup.log');
        self::assertStringContainsString('RuntimeException', $log);
        self::assertStringContainsString('exports', $log);
        self::assertStringNotContainsString($this->site->root(), $log);
    }

    public function test_second_runner_skips_while_locked(): void
    {
        $p = $this->site->paths;
        mkdir($p->locks(), 0775, true);
        $code = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; fgets(STDIN);';
        $proc = proc_open([PHP_BINARY, '-r', $code, $p->locks() . '/cleanup.lock'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        try {
            self::assertSame("locked\n", fgets($pipes[1]));
            self::assertNull($this->cleanup()->maybeRun());
            self::assertFileDoesNotExist($p->data . '/cleanup-last');
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($proc);
        }
        self::assertIsArray($this->cleanup()->maybeRun(), 'free again');
    }

    public function test_future_cleanup_last_counts_as_stale(): void
    {
        file_put_contents($this->site->paths->data . '/cleanup-last', (string) ($this->clock->now()->getTimestamp() + 5000));
        self::assertIsArray($this->cleanup()->maybeRun());
    }

    public function test_release_steps_skip_while_a_publish_runs(): void
    {
        $p = $this->site->paths;
        $big = $this->app(30);
        $v = $this->savePage($big, 'T0');
        for ($i = 1; $i <= 3; $i++) {
            $v = $this->savePage($big, "T$i", null, $v);
            $big->releases->publish(Actors::publisher(), "n$i", $big->manifests->draft()->revision);
        }
        $code = '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\\n"; fgets(STDIN);';
        $proc = proc_open([PHP_BINARY, '-r', $code, $p->locks() . '/publish.lock'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        try {
            self::assertSame("locked\n", fgets($pipes[1]));
            $result = $this->cleanup(1)->run();
            self::assertSame(0, $result['retention']);
            self::assertSame(0, $result['stale_releases']);
            self::assertCount(3, glob($p->public . '/releases/r_*', GLOB_ONLYDIR));
            self::assertFileDoesNotExist($p->data . '/logs/cleanup.log');
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($proc);
        }
        self::assertSame(2, $this->cleanup(1)->run()['retention']);
    }

    public function test_stale_staging_is_counted_and_cleared(): void
    {
        $stale = $this->site->paths->mediaStaging() . '/x';
        mkdir($stale, 0775, true);
        touch($stale, time() - 7200);
        $result = $this->cleanup()->run();
        self::assertSame(1, $result['staging']);
        self::assertDirectoryDoesNotExist($stale);
    }

    public function test_stale_private_staging_is_counted_and_cleared(): void
    {
        $stale = $this->site->paths->filesStaging() . '/x';
        mkdir($stale, 0770, true);
        touch($stale, time() - 7200);
        $result = $this->cleanup()->run();
        self::assertSame(1, $result['staging']);
        self::assertDirectoryDoesNotExist($stale);
    }

    public function test_media_sweep_runs_once_a_day_on_s3(): void
    {
        $bucket = new FakeBucket();
        $lists = 0;
        $bucket->failOn = static function (string $method, string $key) use (&$lists): ?StorageError {
            if ($method === 'list' && $key === 'media/') {
                $lists++;
            }
            return null;
        };
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS, storage: $storage), $this->clock, null, $bucket);
        $c = new Cleanup($app, $this->clock);
        $stale = $this->site->paths->mediaStaging() . '/x';

        foreach ([['+0 seconds', 1], ['+1 hour', 1], ['+25 hours', 2]] as [$after, $expected]) {
            $this->clock->advance($after);
            mkdir($stale, 0775, true);
            touch($stale, time() - 7200);
            $result = $c->run();
            self::assertSame($expected, $lists, "listings after $after");
            self::assertDirectoryDoesNotExist($stale, 'stale staging is cleared on every run');
            self::assertSame(1, $result['staging']);
            self::assertSame(0, $result['abandoned_media']);
        }
        self::assertSame((string) $this->clock->now()->getTimestamp(), file_get_contents($this->site->paths->data . '/media-sweep-last'));
    }

    public function test_local_sweep_runs_every_time(): void
    {
        $c = $this->cleanup();
        $c->run();
        $orphan = $this->site->paths->media() . '/m_bbbbbbbbbbbb';
        mkdir($orphan, 0775, true);
        touch($orphan, time() - 8 * 86400);
        $this->clock->advance('+1 hour');
        self::assertSame(1, $c->run()['abandoned_media']);
        self::assertDirectoryDoesNotExist($orphan);
        self::assertFileDoesNotExist($this->site->paths->data . '/media-sweep-last');
    }

    public function test_failed_bucket_listing_retries_next_run(): void
    {
        $bucket = new FakeBucket();
        $lists = 0;
        $down = true;
        $bucket->failOn = static function (string $method, string $key) use (&$lists, &$down): ?StorageError {
            if ($method === 'list' && $key === 'media/') {
                $lists++;
                return $down ? new StorageError('ServiceUnavailable') : null;
            }
            return null;
        };
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS, storage: $storage), $this->clock, null, $bucket);
        $c = new Cleanup($app, $this->clock);
        $stamp = $this->site->paths->data . '/media-sweep-last';

        self::assertSame(-1, $c->run()['abandoned_media']);
        self::assertFileDoesNotExist($stamp, 'no stamp kept for a sweep that could not list');

        $down = false;
        $this->clock->advance('+1 hour');
        self::assertSame(0, $c->run()['abandoned_media']);
        self::assertSame(2, $lists, 'the next hourly run lists again');
        $good = (string) file_get_contents($stamp);

        // A later failure puts the earlier stamp back.
        $down = true;
        $this->clock->advance('+25 hours');
        self::assertSame(-1, $c->run()['abandoned_media']);
        self::assertSame($good, file_get_contents($stamp));
    }

    public function test_local_driver_with_storage_sweeps_every_run_without_bucket_requests(): void
    {
        $bucket = new FakeBucket();
        $storage = new StorageConfig('local', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS, storage: $storage), $this->clock, null, $bucket);
        $c = new Cleanup($app, $this->clock);
        $c->run();
        $this->clock->advance('+1 hour');
        $c->run();
        self::assertSame(0, $bucket->requests);
        self::assertFileDoesNotExist($this->site->paths->data . '/media-sweep-last');

        $orphan = $this->site->paths->media() . '/m_bbbbbbbbbbbb';
        mkdir($orphan, 0775, true);
        touch($orphan, time() - 8 * 86400);
        $this->clock->advance('+1 hour');
        self::assertSame(1, $c->run()['abandoned_media'], 'swept on the next hourly run');
        self::assertDirectoryDoesNotExist($orphan);
    }
    public function test_the_daily_sweep_removes_old_incoming_objects(): void
    {
        $bucket = new FakeBucket();
        $lists = 0;
        $bucket->failOn = static function (string $method, string $key) use (&$lists): ?StorageError {
            if ($method === 'list' && $key === 'site-a/incoming/') {
                $lists++;
            }
            return null;
        };
        $old = 'site-a/incoming/u_old/' . str_repeat('a', 32);
        $new = 'site-a/incoming/u_new/' . str_repeat('b', 32);
        $bucket->put($old, 'old', 'application/octet-stream');
        $bucket->put($new, 'new', 'application/octet-stream');
        $bucket->objects[$old]['modified'] = time() - 2 * 86400;
        $bucket->objects[$new]['modified'] = time() - 3600;
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret', prefix: 'site-a/');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS, storage: $storage), $this->clock, null, $bucket);
        $c = new Cleanup($app, $this->clock);

        $result = $c->run();
        self::assertSame(1, $result['incoming']);
        self::assertArrayNotHasKey($old, $bucket->objects, 'two days old: swept');
        self::assertArrayHasKey($new, $bucket->objects, 'an hour old: kept');
        self::assertSame(1, $lists);

        $bucket->objects[$new]['modified'] = time() - 2 * 86400;
        $this->clock->advance('+1 hour');
        self::assertSame(0, $c->run()['incoming'], 'not run again within a day');
        self::assertSame(1, $lists);
        self::assertArrayHasKey($new, $bucket->objects);

        $this->clock->advance('+25 hours');
        self::assertSame(1, $c->run()['incoming']);
        self::assertSame(2, $lists);
        self::assertSame([], $bucket->objects);
    }

    public function test_a_failed_incoming_sweep_restores_the_stamp(): void
    {
        $bucket = new FakeBucket();
        $bucket->failOn = static fn (string $method, string $key): ?StorageError => $method === 'list' && $key === 'incoming/' ? new StorageError('ServiceUnavailable') : null;
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS, storage: $storage), $this->clock, null, $bucket);
        $result = (new Cleanup($app, $this->clock))->run();
        self::assertSame(0, $result['abandoned_media']);
        self::assertSame(-1, $result['incoming']);
        self::assertFileDoesNotExist($this->site->paths->data . '/media-sweep-last', 'the next hourly run tries again');
        self::assertStringContainsString('"step":"incoming"', (string) file_get_contents($this->site->paths->data . '/logs/cleanup.log'));
    }

    public function test_no_incoming_sweep_without_the_s3_driver(): void
    {
        self::assertArrayNotHasKey('incoming', $this->cleanup()->run());
        $bucket = new FakeBucket();
        $storage = new StorageConfig('local', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret');
        $app = App::boot($this->site->paths, new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS, storage: $storage), $this->clock, null, $bucket);
        self::assertArrayNotHasKey('incoming', (new Cleanup($app, $this->clock))->run());
        self::assertSame(0, $bucket->requests, 'nothing listed');
    }
}
