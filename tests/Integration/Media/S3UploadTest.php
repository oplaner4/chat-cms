<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Paths;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;

/** Uploads into a site whose media.storage is set, against an in-memory bucket. */
final class S3UploadTest extends TestCase
{
    private const string ACCESS_KEY = 'AKIAEXAMPLEACCESS1';
    private const string SECRET_KEY = 'secretExampleKey/With+Chars0123456789';
    private const array ALICE = ['provider' => 'github', 'uid' => '7', 'client' => 'test'];

    private TempSite $site;
    private FakeBucket $bucket;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->bucket = new FakeBucket();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @param list<string> $downloads */
    private function config(?string $driver, array $downloads = []): Config
    {
        $storage = $driver === null ? null : new StorageConfig($driver, 'https://s3.example.com', 'eu-central-1', 'media-bucket', self::ACCESS_KEY, self::SECRET_KEY);
        return new Config('https://example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, ['download_extensions' => $downloads] + Config::MEDIA_DEFAULTS, storage: $storage);
    }

    private function app(?string $driver = 's3', array $downloads = []): App
    {
        return $this->site->boot($this->config($driver, $downloads), $this->bucket);
    }

    /** @return list<string> the names in the staging folders */
    private function staged(): array
    {
        $p = $this->site->paths;
        $out = [];
        foreach ([$p->mediaStaging(), $p->filesStaging()] as $dir) {
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    $out[] = "$dir/$name";
                }
            }
        }
        return $out;
    }

    /** @return list<string> the media folders on local disk (staging aside) */
    private function localFolders(): array
    {
        $p = $this->site->paths;
        $out = [];
        foreach ([$p->media(), $p->files()] as $dir) {
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
                if ($name[0] !== '.') {
                    $out[] = $name;
                }
            }
        }
        return $out;
    }

    public function test_upload_lands_in_the_bucket(): void
    {
        $app = $this->app();
        $r = $app->media->add(Actors::editor(), ImageFixtures::jpeg(1200, 800), 'A cat');
        self::assertFalse($r->deduplicated);
        self::assertArrayHasKey("media/{$r->id}/original.jpg", $this->bucket->objects);
        self::assertGreaterThan(1, count(array_filter(array_keys($this->bucket->objects), static fn (string $k): bool => str_starts_with($k, "media/{$r->id}/"))), 'the variants too');
        self::assertSame([], $this->localFolders());
        self::assertSame([], $this->staged());
        self::assertSame('A cat', $app->media->get($r->id)['alt']);
    }

    public function test_listed_download_lands_under_files(): void
    {
        $app = $this->app('s3', ['ifc']);
        $r = $app->media->add(Actors::editor(), "ISO-10303-21;\nHEADER;\nENDSEC;\n", '', fileName: 'model.ifc');
        $object = $this->bucket->objects["files/{$r->id}/model.ifc"] ?? null;
        self::assertNotNull($object);
        self::assertSame('application/octet-stream', $object['contentType']);
        self::assertSame('attachment; filename="model.ifc"', $object['disposition']);
        self::assertSame([], $this->localFolders());
        self::assertSame([], $this->staged());
    }

    public function test_bucket_failure_leaves_nothing(): void
    {
        $app = $this->app();
        // Every second put of an upload fails: a large JPEG has several objects, so the first one lands and must go.
        $puts = 0;
        $this->bucket->failOn = static function (string $method) use (&$puts): ?StorageError {
            return $method === 'put' && ++$puts % 2 === 0 ? new StorageError('AccessDenied') : null;
        };
        try {
            $app->media->add(Actors::editor(), ImageFixtures::jpeg(1200, 800), 'A cat');
            self::fail('expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame('AccessDenied', $e->s3Code);
        }
        self::assertSame(2, $puts, 'one object was written before the failure');
        self::assertSame([], $app->media->list());
        self::assertSame([], $this->mediaEntries());
        self::assertSame([], $this->bucket->objects);
        self::assertSame([], $this->staged());

        // Through the upload link: the attempt is given back with its reason, and no key reaches the answer.
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $tickets = new UploadTickets(new AuthStore($this->site->paths, $clock), $clock);
        $config = $this->config('s3');
        $limits = new MediaLimits($config, static fn (string $n): string => '-1', static fn (): array => ['webp' => true]);
        $c = new UploadController($tickets, new ActorResolver($config, $app->users), $app->media, $limits, new Html(new Paths(dirname(__DIR__, 3) . '/app', '/nonexistent', '/nonexistent')));
        $issued = $tickets->issue(self::ALICE, 'A cat', 'hero');
        $f = new Psr17Factory();
        $req = $f->createServerRequest('POST', 'https://example.com/upload?t=' . $issued['url_token'])
            ->withQueryParams(['t' => $issued['url_token']])
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withBody($f->createStream(ImageFixtures::jpeg(1200, 800)));
        $logged = $this->captureErrorLog(fn () => $c->receive($req), $res);
        self::assertSame(502, $res->getStatusCode());
        $raw = (string) $res->getBody();
        $body = json_decode($raw, true);
        self::assertSame('rejected', $body['status']);
        self::assertSame('storage_error', $body['reason']);
        self::assertSame("The media storage refused the file (AccessDenied). Ask the site's developer to run the health check.", $body['message']);
        self::assertSame(2, $body['attempts_left']);
        self::assertSame(['status' => 'rejected', 'reason' => 'storage_error', 'attempts_left' => 2], $tickets->status($issued['upload_id']));
        self::assertStringContainsString('S3: AccessDenied', $logged);
        foreach ([$raw, $logged] as $text) {
            self::assertStringNotContainsString(self::ACCESS_KEY, $text);
            self::assertStringNotContainsString(self::SECRET_KEY, $text);
        }
        self::assertSame([], $this->bucket->objects);
        self::assertSame([], $this->staged());

        // The HTML form gets the same text.
        $html = $tickets->issue(self::ALICE, 'A cat', 'hero');
        $tmp = $this->site->root() . '/cat.jpg';
        file_put_contents($tmp, ImageFixtures::jpeg(1200, 800));
        $req = $f->createServerRequest('POST', 'https://example.com/upload?t=' . $html['url_token'])
            ->withQueryParams(['t' => $html['url_token']])
            ->withHeader('Content-Type', 'multipart/form-data; boundary=----x')
            ->withUploadedFiles(['file' => new \Nyholm\Psr7\UploadedFile($tmp, (int) filesize($tmp), UPLOAD_ERR_OK, 'cat.jpg', 'image/jpeg')]);
        $this->captureErrorLog(fn () => $c->receive($req), $res);
        self::assertSame(502, $res->getStatusCode());
        self::assertStringContainsString('The media storage refused the file (AccessDenied).', html_entity_decode((string) $res->getBody(), ENT_QUOTES));
    }

    /** @return list<string> */
    private function mediaEntries(): array
    {
        $dir = $this->site->paths->entries() . '/media';
        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    /** Runs $fn with error_log going to a temporary file; returns what was logged. */
    private function captureErrorLog(\Closure $fn, mixed &$result): string
    {
        $log = $this->site->root() . '/php-error.log';
        @unlink($log);
        $before = ini_set('error_log', $log);
        try {
            $result = $fn();
        } finally {
            ini_set('error_log', $before === false ? '' : $before);
        }
        return (string) @file_get_contents($log);
    }

    public function test_bucket_work_runs_without_the_write_lock(): void
    {
        $app = $this->app();
        $lockFile = $this->site->paths->locks() . '/write.lock';
        $probes = [];
        $this->bucket->failOn = static function (string $method) use ($lockFile, &$probes): ?StorageError {
            if ($method === 'put') {
                // A separate open file description: flock conflicts with a lock this process holds through another.
                $h = fopen($lockFile, 'c');
                $probes[] = flock($h, LOCK_EX | LOCK_NB);
                flock($h, LOCK_UN);
                fclose($h);
            }
            return null;
        };
        $r = $app->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat');
        self::assertNotSame([], $probes);
        self::assertNotContains(false, $probes, 'the write lock is not held during a put');
        self::assertSame('A cat', $app->media->get($r->id)['alt']);
    }

    public function test_a_lock_failure_after_the_put_removes_what_was_stored(): void
    {
        $app = $this->app();
        $lockFile = $this->site->paths->locks() . '/write.lock';
        $this->bucket->failOn = static function (string $method) use ($lockFile): ?StorageError {
            if ($method === 'put' && !is_dir($lockFile)) {
                // The lock cannot be taken again once the objects are stored: its file is now a folder.
                @unlink($lockFile);
                mkdir($lockFile);
            }
            return null;
        };
        try {
            $app->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat');
            self::fail('expected the lock to fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot open lock file', $e->getMessage());
        } finally {
            rmdir($lockFile);
        }
        self::assertSame([], $this->bucket->objects, 'the stored objects are removed');
        self::assertSame([], $this->localFolders());
        self::assertSame([], $this->staged());
        self::assertSame([], $app->media->list());
    }

    public function test_progress_reaches_the_ticket_during_the_put(): void
    {
        $app = $this->app();
        $inPut = false;
        $staging = $this->site->paths->mediaStaging();
        $this->bucket->failOn = function (string $method) use (&$inPut, $staging): ?StorageError {
            if ($method === 'put') {
                $inPut = true;
                foreach (glob("$staging/*") ?: [] as $dir) {
                    touch($dir, time() - 7200);   // aged: only the tick makes it fresh again
                }
            }
            return null;
        };
        $seen = [];
        $onProgress = function () use (&$inPut, &$seen, $staging): void {
            if ($inPut) {
                clearstatcache();
                foreach (glob("$staging/*") ?: [] as $dir) {
                    $seen[] = filemtime($dir) >= time() - 60;
                }
            }
        };
        $app->media->addStream(Actors::editor(), Stream::create(ImageFixtures::jpeg(40, 20)), null, 'A cat', onProgress: $onProgress);
        self::assertNotSame([], $seen, 'the caller hears of progress during the put');
        self::assertNotContains(false, $seen, 'the staging folder is touched first');
    }

    public function test_duplicate_of_a_local_only_file(): void
    {
        $bytes = ImageFixtures::jpeg(40, 20);
        $first = $this->app(null)->media->add(Actors::editor(), $bytes, 'A cat');
        $this->bucket->requests = 0;
        $r = $this->app()->media->add(Actors::editor(), $bytes, 'A cat');
        self::assertTrue($r->deduplicated);
        self::assertSame($first->id, $r->id);
        self::assertSame([], $this->bucket->objects);
    }

    public function test_purge_removes_both_copies(): void
    {
        $id = $this->app(null)->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat')->id;
        $app = $this->app();
        $app->s3?->put($id, MediaTier::Public, $this->site->paths->media() . "/$id");
        self::assertArrayHasKey("media/$id/original.jpg", $this->bucket->objects);
        $app->media->delete(Actors::editor(), $id);
        self::assertTrue($app->media->purge(Actors::publisher(), $id, true)['purged']);
        self::assertDirectoryDoesNotExist($this->site->paths->media() . "/$id");
        self::assertSame([], $this->bucket->objects);
    }

    public function test_purge_with_driver_local_also_clears_the_bucket(): void
    {
        $app = $this->app('local');
        $id = $app->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat')->id;
        self::assertNotNull($app->s3);
        $app->s3->put($id, MediaTier::Public, $this->site->paths->media() . "/$id");
        $app->media->delete(Actors::editor(), $id);
        self::assertTrue($app->media->purge(Actors::publisher(), $id, true)['purged']);
        self::assertDirectoryDoesNotExist($this->site->paths->media() . "/$id");
        self::assertSame([], $this->bucket->objects);
    }

    public function test_undoing_an_upload_asks_only_the_store_that_took_it(): void
    {
        $app = $this->app('local');
        // The entry cannot be written: entries/media is a file.
        mkdir($this->site->paths->entries(), 0775, true);
        file_put_contents($this->site->paths->entries() . '/media', 'x');
        try {
            $app->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat');
            self::fail('expected the entry to fail');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(StorageError::class, $e);
        }
        self::assertSame([], $this->localFolders(), 'the stored folder is removed');
        self::assertSame([], $this->staged());
        self::assertSame(0, $this->bucket->requests);
    }

    public function test_purge_during_a_bucket_outage_is_audited_and_finished_on_retry(): void
    {
        $app = $this->app('local');
        $id = $app->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat')->id;
        self::assertNotNull($app->s3);
        $app->s3->put($id, MediaTier::Public, $this->site->paths->media() . "/$id");
        $app->media->delete(Actors::editor(), $id);
        $this->bucket->failOn = static fn (string $method): ?StorageError => $method === 'delete' ? new StorageError('ServiceUnavailable') : null;
        try {
            $app->media->purge(Actors::publisher(), $id, true);
            self::fail('expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame('ServiceUnavailable', $e->s3Code);
        }
        self::assertSame($id, $app->audit->read(1, null, 'media.purge')[0]['details']['id'] ?? null);
        self::assertDirectoryDoesNotExist($this->site->paths->media() . "/$id");
        self::assertArrayHasKey("media/$id/original.jpg", $this->bucket->objects);

        $this->bucket->failOn = null;
        self::assertTrue($app->media->purge(Actors::publisher(), $id, true)['purged']);
        self::assertSame([], $this->bucket->objects);
    }

    public function test_no_s3_request_without_need(): void
    {
        $app = $this->app('local');
        $id = $app->media->add(Actors::editor(), ImageFixtures::jpeg(40, 20), 'A cat')->id;
        $app->media->list();
        $app->media->get($id);
        self::assertSame(0, $this->bucket->requests);
        self::assertFileExists($this->site->paths->media() . "/$id/original.jpg");
    }

    public function test_no_storage_means_no_s3_store(): void
    {
        self::assertNull($this->app(null)->s3);
        self::assertNotNull($this->app('local')->s3);
    }
}
