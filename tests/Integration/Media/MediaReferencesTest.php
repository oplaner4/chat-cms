<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Media\MediaReferences;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

final class MediaReferencesTest extends TestCase
{
    private const A = 'm_aaaaaaaaaaaa';
    private const B = 'm_bbbbbbbbbbbb';

    private TempSite $site;
    private SiteServices $s;
    private MediaReferences $refs;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-04T10:00:00Z'));
        $this->refs = new MediaReferences($this->site->paths, $this->s->entries, $this->s->manifests);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function media(string $id, string $alt): void
    {
        // the alt of B mentions A: media entries never count as references
        $this->s->draft->putMedia(Actors::editor(), $id, [
            'file' => "$id/original.png", 'variants' => [], 'mime' => 'image/png', 'width' => 10, 'height' => 10,
            'bytes' => 100, 'sha256' => str_repeat('0', 64), 'alt' => $alt,
        ], null, 'media.add');
    }

    private function home(?string $image, ?int $base): int
    {
        $hero = ['type' => 'hero', 'title' => 'Hi'] + ($image === null ? [] : ['image' => $image]);
        return $this->s->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [$hero]], $base);
    }

    public function test_references_across_versions_and_releases(): void
    {
        $this->media(self::A, 'a');
        $this->media(self::B, 'see ' . self::A);
        $this->s->draft->save(Actors::editor(), 'settings', 'settings', ['siteName' => 'Acme'], null);
        $this->home(self::A, null);
        self::assertSame(['page/home'], $this->refs->inDraft(self::A));
        $this->s->releases()->publish(Actors::publisher(), 'one', $this->s->manifests->draft()->revision);
        self::assertSame(['page/home'], $this->refs->inLive(self::A));

        $this->home(self::B, 1);
        self::assertSame([], $this->refs->inDraft(self::A));
        self::assertSame(['page/home'], $this->refs->inDraft(self::B));
        self::assertSame(['page/home'], $this->refs->inLive(self::A), 'live is still r_0001');
        self::assertSame(['page/home@v1'], $this->refs->inVersions(self::A));
        self::assertSame(['page/home@v2'], $this->refs->inVersions(self::B));
        self::assertSame(['r_0001'], $this->refs->inReleases(self::A));
        self::assertSame([], $this->refs->inReleases(self::B));

        $this->s->releases()->publish(Actors::publisher(), 'two', $this->s->manifests->draft()->revision);
        self::assertSame([], $this->refs->inLive(self::A));
        self::assertSame(['page/home'], $this->refs->inLive(self::B));
        self::assertSame(['r_0001'], $this->refs->inReleases(self::A));
        self::assertSame(['r_0002'], $this->refs->inReleases(self::B));

        $ever = $this->refs->everReferenced();
        ksort($ever);
        self::assertSame([self::A => true, self::B => true], $ever);
        self::assertSame([], $this->refs->inVersions('m_cccccccccccc'));
        self::assertSame([], $this->refs->inDraft('m_cccccccccccc'));
    }

    public function test_empty_site_has_no_references(): void
    {
        self::assertSame([], $this->refs->everReferenced());
        self::assertSame([], $this->refs->inLive(self::A));
        self::assertSame([], $this->refs->inReleases(self::A));
        self::assertSame([], $this->refs->inVersions(self::A));
    }
}
