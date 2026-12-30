<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Store;

use ChatCms\Store\Manifest;
use ChatCms\Store\ManifestStore;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class ManifestStoreTest extends TestCase
{
    private TempSite $site;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_draft_defaults_and_persists(): void
    {
        $s = new ManifestStore($this->site->paths);
        self::assertSame(0, $s->draft()->revision);
        self::assertSame([], $s->draft()->entries);
        $d = $s->draft();
        $d->entries['page/home'] = 2;
        $d->redirects['old'] = 'new';
        $d->revision = 5;
        $s->saveDraft($d);
        self::assertSame(2, $s->draft()->version('page', 'home'));
        self::assertSame(5, $s->draft()->revision);
        self::assertSame(['old' => 'new'], $s->draft()->redirects);
    }

    public function test_empty_maps_serialise_as_objects(): void
    {
        (new ManifestStore($this->site->paths))->saveDraft(new Manifest());
        $raw = file_get_contents($this->site->paths->releases() . '/draft.json');
        self::assertStringContainsString('"entries": {}', $raw);
        self::assertStringContainsString('"redirects": {}', $raw);
    }

    public function test_round_trips_every_field(): void
    {
        $m = new Manifest();
        $m->id = 'r_0007';
        $m->revision = 3;
        $m->entries = ['page/home' => 1];
        $m->redirects = ['a' => 'b'];
        $m->note = 'n';
        $m->by = 'u';
        $m->byName = 'U';
        $m->at = '2026-12-03T10:00:00Z';
        $m->status = 'ready';
        $m->codeHash = 'abc';
        self::assertEquals($m, Manifest::fromArray($m->toArray()));
        $e = Manifest::fromArray(['id' => 'x', 'unknown' => 1]);
        self::assertSame('x', $e->id);
        self::assertNull($e->note);
        self::assertSame([], $e->entries);
    }

    public function test_manifest_round_trip(): void
    {
        $m = new Manifest();
        $m->id = 'r_0007';
        $m->mediaBase = 'https://cdn.example.net/site-a';
        $back = Manifest::fromArray(json_decode((string) json_encode($m->toArray()), true));
        self::assertSame('https://cdn.example.net/site-a', $back->mediaBase);
        self::assertSame('https://cdn.example.net/site-a', $m->toArray()['mediaBase']);
        // Releases written before the media base existed read as without one.
        self::assertSame('', Manifest::fromArray(['id' => 'r_0001'])->mediaBase);
        // The draft has no base of its own.
        self::assertArrayNotHasKey('mediaBase', (new Manifest())->toArray());
    }

    public function test_release_ids_and_current(): void
    {
        $s = new ManifestStore($this->site->paths);
        self::assertSame('r_0001', $s->nextReleaseId());
        self::assertNull($s->currentId());
        $m = new Manifest();
        $m->id = 'r_0001';
        $m->status = 'ready';
        $s->saveRelease($m);
        self::assertSame('r_0002', $s->nextReleaseId());
        $s->setCurrentId('r_0001');
        self::assertSame('r_0001', $s->currentId());
        self::assertCount(1, $s->releases());
        self::assertSame('ready', $s->release('r_0001')->status);
        self::assertNull($s->release('r_0002'));
    }

    public function test_releases_sorted_numerically_and_exclude_draft_and_current(): void
    {
        $s = new ManifestStore($this->site->paths);
        foreach (['r_0010', 'r_0002', 'r_10000'] as $id) {
            $m = new Manifest();
            $m->id = $id;
            $s->saveRelease($m);
        }
        $s->saveDraft(new Manifest());
        $s->setCurrentId('r_0002');
        self::assertSame(['r_0002', 'r_0010', 'r_10000'], array_map(fn($m) => $m->id, $s->releases()));
        self::assertSame('r_10001', $s->nextReleaseId());
    }

    public function test_rejects_bad_release_id(): void
    {
        $this->expectException(\ChatCms\Error\InvalidId::class);
        (new ManifestStore($this->site->paths))->release('../draft');
    }

    public function test_corrupt_current_id_throws(): void
    {
        \ChatCms\Store\JsonFile::writeAtomic($this->site->paths->releases() . '/current.json', ['id' => '../x']);
        $this->expectException(\RuntimeException::class);
        (new ManifestStore($this->site->paths))->currentId();
    }

    public function test_changed_at_is_draft_only_and_round_trips(): void
    {
        $m = new Manifest();
        $m->changedAt = ['page/a' => 3];
        self::assertSame(['page/a' => 3], Manifest::fromArray(json_decode(json_encode($m->toArray()), true))->changedAt);
        $m->id = 'r_0001';
        self::assertArrayNotHasKey('changedAt', $m->toArray());
    }

    public function test_automatic_survives_a_round_trip(): void
    {
        $s = new ManifestStore($this->site->paths);
        $m = new Manifest();
        $m->id = 'r_0001';
        $m->automatic = true;
        $s->saveRelease($m);
        self::assertTrue($s->release('r_0001')->automatic);
    }

    public function test_a_release_without_the_flag_is_not_automatic(): void
    {
        $m = new Manifest();
        $m->id = 'r_0001';
        self::assertArrayNotHasKey('automatic', $m->toArray());
        self::assertFalse(Manifest::fromArray($m->toArray())->automatic);
    }

    public function test_delete_release(): void
    {
        $s = new ManifestStore($this->site->paths);
        $m = new Manifest();
        $m->id = 'r_0001';
        $s->saveRelease($m);
        $s->deleteRelease('r_0001');
        self::assertNull($s->release('r_0001'));
        self::assertFileDoesNotExist($this->site->paths->releases() . '/r_0001.json');
        $s->deleteRelease('r_0001');
        self::assertSame([], $s->releases());
    }
}
