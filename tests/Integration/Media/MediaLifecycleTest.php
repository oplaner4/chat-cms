<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Config;
use ChatCms\Error\Forbidden;
use ChatCms\Error\MediaInUse;
use ChatCms\Error\NotFound;
use ChatCms\Media\BothStores;
use ChatCms\Media\LocalStore;
use ChatCms\Media\MediaLibrary;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Media\MediaReferences;
use ChatCms\Media\S3\S3Store;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class MediaLifecycleTest extends TestCase
{
    private TempSite $site;
    private SiteServices $s;
    private MediaLibrary $lib;
    private string $public;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-04T10:00:00Z'));
        $p = $this->site->paths;
        $this->public = $p->public;
        $limits = new MediaLimits(
            new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS),
            static fn (string $n): string => '-1',
            static fn (): array => ['webp' => true],
        );
        $refs = new MediaReferences($p, $this->s->entries, $this->s->manifests);
        $this->lib = new MediaLibrary($p, new \ChatCms\Media\LocalStore($p), new \ChatCms\Media\MediaUrl(), new MediaProcessor($limits), $this->s->draft, $this->s->manifests, $this->s->entries, $refs, $this->s->writeLock, $this->s->audit, $this->s->clock);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function savePage(?string $image, ?int $base = null): int
    {
        $hero = ['type' => 'hero', 'title' => 'Hi'] + ($image === null ? [] : ['image' => $image]);
        return $this->s->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [$hero]], $base);
    }

    private function folder(string $id): string
    {
        return "{$this->public}/media/$id";
    }

    public function test_delete_refuses_when_draft_uses_it(): void
    {
        $id = $this->lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'x')->id;
        $v = $this->savePage($id);
        $this->s->releases()->publish(Actors::publisher(), 'one', $this->s->manifests->draft()->revision);
        try {
            $this->lib->delete(Actors::editor(), $id);
            self::fail('expected MediaInUse');
        } catch (MediaInUse $e) {
            self::assertSame(['page/home'], $e->usedBy);
            self::assertSame($id, $e->mediaId);
            self::assertStringContainsString('page/home', $e->getMessage());
        }
        $this->savePage(null, $v);
        $this->lib->delete(Actors::editor(), $id);
        self::assertFalse($this->s->draft->mediaExists($id));
        self::assertFileExists($this->folder($id) . '/original.png');
        self::assertSame('media.delete', $this->s->audit->read(1)[0]['action']);
        $changes = array_map(static fn ($c): string => "$c->key:$c->kind", $this->s->draft->changes()->changes);
        self::assertContains("media/$id:removed", $changes);
        $this->expectException(NotFound::class);
        $this->lib->delete(Actors::editor(), $id);
    }

    public function test_deleted_media_comes_back_on_reupload(): void
    {
        $b = ImageFixtures::png(10, 10);
        $id = $this->lib->add(Actors::editor(), $b, 'x')->id;
        $this->lib->delete(Actors::editor(), $id);
        $r = $this->lib->add(Actors::editor(), $b, 'x');
        self::assertSame($id, $r->id);
        self::assertTrue($r->deduplicated);
        self::assertTrue($this->s->draft->mediaExists($id));
    }

    public function test_purge_reports_impact_then_deletes(): void
    {
        $b = ImageFixtures::png(10, 10);
        $id = $this->lib->add(Actors::editor(), $b, 'x')->id;
        $v = $this->savePage($id);
        $this->s->releases()->publish(Actors::publisher(), 'one', $this->s->manifests->draft()->revision);
        $this->savePage(null, $v);
        $pub = Actors::publisher();

        $impact = $this->lib->purge($pub, $id, false);
        self::assertSame(['purged' => false, 'live_affected' => true, 'releases' => ['r_0001'], 'versions' => ['page/home@v1'], 'used_in_draft' => []], $impact);
        self::assertDirectoryExists($this->folder($id));
        self::assertTrue($this->s->draft->mediaExists($id));

        try {
            $this->lib->purge(Actors::editor(), $id, true);
            self::fail('expected Forbidden');
        } catch (Forbidden) {
        }
        self::assertDirectoryExists($this->folder($id));

        $done = $this->lib->purge($pub, $id, true);
        self::assertTrue($done['purged']);
        self::assertSame(['r_0001'], $done['releases']);
        self::assertDirectoryDoesNotExist($this->folder($id));
        self::assertFalse($this->s->draft->mediaExists($id));
        $row = $this->s->audit->read(1)[0];
        self::assertSame('media.purge', $row['action']);
        self::assertSame($id, $row['details']['id']);
        self::assertSame(['r_0001'], $row['details']['releases']);

        $again = $this->lib->add(Actors::editor(), $b, 'x');
        self::assertNotSame($id, $again->id);
        self::assertFalse($again->deduplicated);
    }

    public function test_purge_refuses_while_draft_uses_it_and_works_after_delete(): void
    {
        $id = $this->lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'x')->id;
        $v = $this->savePage($id);
        self::assertSame(['page/home'], $this->lib->purge(Actors::publisher(), $id, false)['used_in_draft'], 'the preview says why confirm will fail');
        try {
            $this->lib->purge(Actors::publisher(), $id, true);
            self::fail('expected MediaInUse');
        } catch (MediaInUse $e) {
            self::assertSame(['page/home'], $e->usedBy);
        }
        self::assertDirectoryExists($this->folder($id));
        $this->savePage(null, $v);
        $this->lib->delete(Actors::editor(), $id);
        self::assertTrue($this->lib->purge(Actors::publisher(), $id, true)['purged']);
        self::assertDirectoryDoesNotExist($this->folder($id));
        $this->expectException(NotFound::class);
        $this->lib->purge(Actors::publisher(), $id, true);
    }

    public function test_sweep_keeps_anything_ever_referenced(): void
    {
        $ed = Actors::editor();
        $a = $this->lib->add($ed, ImageFixtures::png(10, 10), 'a')->id;
        $b = $this->lib->add($ed, ImageFixtures::png(11, 11), 'b')->id;
        $v = $this->savePage($b);
        $this->savePage(null, $v);
        $this->s->clock->advance('+6 days');
        $c = $this->lib->add($ed, ImageFixtures::png(12, 12), 'c')->id;
        $this->s->clock->advance('+2 days');

        $stale = "{$this->public}/media/.staging/x";
        $fresh = "{$this->public}/media/.staging/y";
        mkdir($stale, 0775, true);
        mkdir($fresh, 0775, true);
        file_put_contents("$stale/f", 'x');
        touch($stale, time() - 7200);
        touch("$stale/f", time() - 7200);

        self::assertSame([$a], $this->lib->sweepAbandoned());
        self::assertDirectoryDoesNotExist($this->folder($a));
        self::assertFalse($this->s->draft->mediaExists($a));
        self::assertDirectoryExists($this->folder($b));
        self::assertTrue($this->s->draft->mediaExists($b));
        self::assertDirectoryExists($this->folder($c));
        self::assertDirectoryDoesNotExist($stale);
        self::assertDirectoryExists($fresh);
        $row = $this->s->audit->read(1)[0];
        self::assertSame('media.sweep', $row['action']);
        self::assertNull($row['userId']);
    }

    public function test_sweep_never_follows_symlinks_or_odd_names(): void
    {
        $outside = sys_get_temp_dir() . '/chatcms-outside-' . bin2hex(random_bytes(4));
        mkdir($outside);
        file_put_contents("$outside/keep", 'x');
        mkdir("{$this->public}/media", 0775, true);
        symlink($outside, "{$this->public}/media/m_aaaaaaaaaaaa");
        mkdir("{$this->public}/media/not-an-id");
        $this->s->clock->advance('+30 days');
        try {
            self::assertSame([], $this->lib->sweepAbandoned());
            self::assertFileExists("$outside/keep");
            self::assertDirectoryExists("{$this->public}/media/not-an-id");
        } finally {
            @unlink("{$this->public}/media/m_aaaaaaaaaaaa");
            @unlink("$outside/keep");
            @rmdir($outside);
        }
    }

    public function test_sweep_goes_on_when_a_folder_cannot_be_removed(): void
    {
        $p = $this->site->paths;
        $local = new \ChatCms\Media\LocalStore($p);
        $stuck = null;
        $store = new class ($local, $stuck) implements \ChatCms\Media\MediaStore {
            public function __construct(private \ChatCms\Media\MediaStore $inner, public ?string &$stuck)
            {
            }
            public function put(string $id, \ChatCms\Media\MediaTier $tier, string $stagingDir, ?\Closure $onProgress = null): void { $this->inner->put($id, $tier, $stagingDir, $onProgress); }
            public function exists(string $id): bool { return $this->inner->exists($id); }
            public function tierOf(string $id): ?\ChatCms\Media\MediaTier { return $this->inner->tierOf($id); }
            public function stored(): array { return $this->inner->stored(); }
            public function sweepEvery(): int { return $this->inner->sweepEvery(); }
            public function remove(string $id): void
            {
                if ($id === $this->stuck) {
                    throw new \RuntimeException('stuck');
                }
                $this->inner->remove($id);
            }
        };
        $limits = new MediaLimits(
            new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS),
            static fn (string $n): string => '-1',
            static fn (): array => ['webp' => true],
        );
        $lib = new MediaLibrary($p, $store, new \ChatCms\Media\MediaUrl(), new MediaProcessor($limits), $this->s->draft, $this->s->manifests, $this->s->entries,
            new MediaReferences($p, $this->s->entries, $this->s->manifests), $this->s->writeLock, $this->s->audit, $this->s->clock);
        $a = $lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'a')->id;
        $b = $lib->add(Actors::editor(), ImageFixtures::png(11, 11), 'b')->id;
        $this->s->clock->advance('+8 days');
        $stuck = $a;

        self::assertSame([$b], $lib->sweepAbandoned());
        self::assertDirectoryExists($this->folder($a));
        self::assertDirectoryDoesNotExist($this->folder($b));
    }

    public function test_sweep_age_counts_from_the_latest_version(): void
    {
        $b = ImageFixtures::png(10, 10);
        $id = $this->lib->add(Actors::editor(), $b, 'x')->id;
        $this->s->clock->advance('+10 days');
        $this->lib->delete(Actors::editor(), $id);
        $this->lib->add(Actors::editor(), $b, 'x');
        self::assertSame([$id], array_column($this->lib->list(), 'id'));
        self::assertSame([], $this->lib->sweepAbandoned());
        self::assertDirectoryExists($this->folder($id));
    }

    public function test_sweep_skips_malformed_timestamp_and_continues(): void
    {
        $ed = Actors::editor();
        $bad = $this->lib->add($ed, ImageFixtures::png(10, 10), 'a')->id;
        $good = $this->lib->add($ed, ImageFixtures::png(11, 11), 'b')->id;
        $f = $this->site->paths->entries() . "/media/$bad/v1.json";
        $raw = (string) file_get_contents($f);
        file_put_contents($f, preg_replace('/"at": "[^"]*"/', '"at": "not a date"', $raw, 1));
        self::assertStringContainsString('not a date', (string) file_get_contents($f));
        $this->s->clock->advance('+8 days');
        self::assertSame([$good], $this->lib->sweepAbandoned());
        self::assertDirectoryExists($this->folder($bad));
    }

    public function test_sweep_judges_orphan_folders_by_file_mtime(): void
    {
        $old = "{$this->public}/media/m_bbbbbbbbbbbb";
        $new = "{$this->public}/media/m_cccccccccccc";
        mkdir($old, 0775, true);
        mkdir($new, 0775, true);
        touch($old, time() - 8 * 86400);
        self::assertSame(['m_bbbbbbbbbbbb'], $this->lib->sweepAbandoned());
        self::assertDirectoryDoesNotExist($old);
        self::assertDirectoryExists($new);
    }

    /** The library on an in-memory bucket (driver: s3), with the same services. */
    private function s3Library(FakeBucket $bucket): MediaLibrary
    {
        $p = $this->site->paths;
        $limits = new MediaLimits(
            new Config('https://example.com', false, 20, [], [], null, Config::MEDIA_DEFAULTS),
            static fn (string $n): string => '-1',
            static fn (): array => ['webp' => true],
        );
        $refs = new MediaReferences($p, $this->s->entries, $this->s->manifests);
        return new MediaLibrary($p, new BothStores(new S3Store($bucket), new LocalStore($p), true), new \ChatCms\Media\MediaUrl(), new MediaProcessor($limits), $this->s->draft, $this->s->manifests, $this->s->entries, $refs, $this->s->writeLock, $this->s->audit, $this->s->clock);
    }

    public function test_sweep_removes_objects_without_an_entry(): void
    {
        // Left by a crash, or by a failed put whose clean-up failed too: objects, but no entry.
        $bucket = new FakeBucket();
        $bucket->put('media/m_bbbbbbbbbbbb/original.jpg', 'x', 'image/jpeg');
        $bucket->put('media/m_bbbbbbbbbbbb/800.webp', 'x', 'image/webp');
        $bucket->put('files/m_cccccccccccc/model.ifc', 'x', 'application/octet-stream');
        $bucket->objects['media/m_bbbbbbbbbbbb/original.jpg']['modified'] = time() - 8 * 86400;
        $bucket->objects['media/m_bbbbbbbbbbbb/800.webp']['modified'] = time() - 8 * 86400;
        $bucket->objects['files/m_cccccccccccc/model.ifc']['modified'] = time() - 6 * 86400;

        self::assertSame(['m_bbbbbbbbbbbb'], $this->s3Library($bucket)->sweepAbandoned());
        self::assertSame(['files/m_cccccccccccc/model.ifc'], array_keys($bucket->objects));
    }

    public function test_sweep_keeps_referenced_media(): void
    {
        $bucket = new FakeBucket();
        $lib = $this->s3Library($bucket);
        $ed = Actors::editor();
        $a = $lib->add($ed, ImageFixtures::png(10, 10), 'a')->id;
        $b = $lib->add($ed, ImageFixtures::png(11, 11), 'b')->id;
        $v = $this->savePage($b);
        $this->savePage(null, $v);
        $this->s->clock->advance('+8 days');

        self::assertSame([$a], $lib->sweepAbandoned());
        $ids = array_unique(array_map(static fn (string $k): string => explode('/', $k)[1], array_keys($bucket->objects)));
        self::assertSame([$b], array_values($ids));
        self::assertTrue($this->s->draft->mediaExists($b));
        self::assertFalse($this->s->draft->mediaExists($a));
    }
    public function test_sweep_lists_the_bucket_outside_the_write_lock_and_checks_again_under_it(): void
    {
        $bucket = new FakeBucket();
        $lib = $this->s3Library($bucket);
        $a = $lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'a')->id;
        foreach (['m_bbbbbbbbbbbb', 'm_cccccccccccc'] as $orphan) {
            $bucket->put("media/$orphan/original.jpg", 'x', 'image/jpeg');
            $bucket->objects["media/$orphan/original.jpg"]['modified'] = time() - 8 * 86400;
        }
        $this->s->clock->advance('+8 days');
        $lockFile = $this->site->paths->locks() . '/write.lock';
        $probes = [];
        $bucket->failOn = function (string $method, string $prefix) use ($lockFile, &$probes, $a): ?\ChatCms\Media\S3\StorageError {
            if ($method !== 'list' || !in_array($prefix, ['media/', 'files/'], true)) {
                return null;   // the whole-tier listings only: a removal lists one id's folder, under the lock
            }
            // A separate open file description: flock conflicts with a lock this process holds through another.
            $h = fopen($lockFile, 'c');
            $probes[] = flock($h, LOCK_EX | LOCK_NB);
            flock($h, LOCK_UN);
            fclose($h);
            if (count($probes) === 2) {
                // Between the listing and the lock: a page starts using $a, and m_bbbbbbbbbbbb gets an entry.
                $this->savePage($a);
                $this->s->entries->append('media', 'm_bbbbbbbbbbbb', ['alt' => 'b'], new \ChatCms\Store\VersionMeta('u', 'U', $this->s->clock->now()->format(DATE_ATOM), 'test'));
            }
            return null;
        };

        self::assertSame(['m_cccccccccccc'], $lib->sweepAbandoned());
        self::assertNotSame([], $probes);
        self::assertNotContains(false, $probes, 'the write lock is not held while the bucket is listed');
        self::assertArrayHasKey("media/$a/original.png", $bucket->objects);
        self::assertArrayHasKey('media/m_bbbbbbbbbbbb/original.jpg', $bucket->objects);
        self::assertArrayNotHasKey('media/m_cccccccccccc/original.jpg', $bucket->objects);
        self::assertTrue($this->s->draft->mediaExists($a));
    }
}
