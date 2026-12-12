<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Media\LocalStore;
use ChatCms\Media\MediaStore;
use ChatCms\Media\MediaTier;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/**
 * The MediaStore contract; a store for another backend extends this, overrides store(), staged(), storedBody() and
 * keepsStaging(), and gives the tests about folders (a stray file at an id, links) their form for that backend.
 */
class LocalStoreTest extends TestCase
{
    protected TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    protected function store(): MediaStore
    {
        return new LocalStore($this->site->paths);
    }

    /** A staging folder holding one file, as MediaLibrary hands it over. */
    protected function staged(MediaTier $tier = MediaTier::Public): string
    {
        $p = $this->site->paths;
        $dir = ($tier === MediaTier::Private ? $p->filesStaging() : $p->mediaStaging()) . '/' . bin2hex(random_bytes(4));
        mkdir($dir, 0775, true);
        file_put_contents("$dir/a.txt", 'hello');
        return $dir;
    }

    /** The content of a stored file, null when there is none. */
    protected function storedBody(MediaTier $tier, string $id, string $name): ?string
    {
        $path = ($tier === MediaTier::Private ? $this->site->paths->files() : $this->site->paths->media()) . "/$id/$name";
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /** Whether put() leaves the staging folder to the caller (a copy) rather than moving it into place. */
    protected function keepsStaging(): bool
    {
        return false;
    }

    public function test_put_then_tier(): void
    {
        $store = $this->store();
        $staging = $this->staged();
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $staging);
        self::assertSame(MediaTier::Public, $store->tierOf('m_aaaaaaaaaaaa'));
        self::assertTrue($store->exists('m_aaaaaaaaaaaa'));
        self::assertSame('hello', $this->storedBody(MediaTier::Public, 'm_aaaaaaaaaaaa', 'a.txt'));
        if ($this->keepsStaging()) {
            self::assertFileExists("$staging/a.txt");
        } else {
            self::assertDirectoryDoesNotExist($staging);
        }
    }

    public function test_put_private(): void
    {
        $store = $this->store();
        $store->put('m_bbbbbbbbbbbb', MediaTier::Private, $this->staged(MediaTier::Private));
        self::assertSame(MediaTier::Private, $store->tierOf('m_bbbbbbbbbbbb'));
        self::assertSame('hello', $this->storedBody(MediaTier::Private, 'm_bbbbbbbbbbbb', 'a.txt'));
        self::assertNull($this->storedBody(MediaTier::Public, 'm_bbbbbbbbbbbb', 'a.txt'));
    }

    public function test_put_reports_nothing_for_local_and_sweeps_every_run(): void
    {
        $calls = 0;
        $this->store()->put('m_abababababab', MediaTier::Public, $this->staged(), function () use (&$calls): void {
            $calls++;
        });
        self::assertSame(0, $calls);
        self::assertSame(0, $this->store()->sweepEvery());
    }

    public function test_unknown_id_is_nowhere(): void
    {
        self::assertNull($this->store()->tierOf('m_cccccccccccc'));
        self::assertFalse($this->store()->exists('m_cccccccccccc'));
    }

    public function test_exists_for_a_stray_file_at_an_id(): void
    {
        $store = $this->store();
        mkdir($this->site->paths->media(), 0775, true);
        file_put_contents($this->site->paths->media() . '/m_dddddddddddd', 'x');
        self::assertTrue($store->exists('m_dddddddddddd'));
        self::assertNull($store->tierOf('m_dddddddddddd'));
    }

    public function test_remove_both_tiers(): void
    {
        $store = $this->store();
        $store->put('m_eeeeeeeeeeee', MediaTier::Public, $this->staged());
        $store->put('m_ffffffffffff', MediaTier::Private, $this->staged(MediaTier::Private));
        $store->remove('m_eeeeeeeeeeee');
        $store->remove('m_ffffffffffff');
        self::assertFalse($store->exists('m_eeeeeeeeeeee'));
        self::assertFalse($store->exists('m_ffffffffffff'));
        self::assertNull($store->tierOf('m_ffffffffffff'));
    }

    public function test_remove_unknown_is_a_no_op(): void
    {
        $this->store()->remove('m_111111111111');
        self::assertFalse($this->store()->exists('m_111111111111'));
    }

    public function test_stored_lists_ids_of_both_tiers_with_times_and_skips_staging_and_links(): void
    {
        $store = $this->store();
        $p = $this->site->paths;
        $store->put('m_222222222222', MediaTier::Public, $this->staged());
        $store->put('m_333333333333', MediaTier::Private, $this->staged(MediaTier::Private));
        $this->staged();   // left in .staging
        touch($p->media() . '/m_222222222222', 1_700_000_000);
        symlink($p->media() . '/m_222222222222', $p->media() . '/m_444444444444');
        mkdir($p->media() . '/not-an-id');

        $stored = $store->stored();
        ksort($stored);
        self::assertSame(['m_222222222222', 'm_333333333333'], array_keys($stored));
        self::assertSame(1_700_000_000, $stored['m_222222222222']);
        self::assertEqualsWithDelta(time(), $stored['m_333333333333'], 5);
    }

    public function test_put_failure_leaves_nothing(): void
    {
        $store = $this->store();
        $p = $this->site->paths;
        mkdir($p->media(), 0775, true);
        file_put_contents($p->media() . '/m_555555555555', 'in the way');
        $staging = $this->staged();
        try {
            $store->put('m_555555555555', MediaTier::Public, $staging);
            self::fail('Expected a RuntimeException');
        } catch (\RuntimeException) {
        }
        self::assertFileExists("$staging/a.txt");
        self::assertSame('in the way', file_get_contents($p->media() . '/m_555555555555'));
    }
}
