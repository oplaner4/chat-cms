<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Config;
use ChatCms\Error\Conflict;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\NotAllowed;
use ChatCms\Error\NotFound;
use ChatCms\Error\ValidationFailed;
use ChatCms\Media\MediaLibrary;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\MediaProcessor;
use ChatCms\Media\MediaReferences;
use ChatCms\Media\MediaUrl;
use ChatCms\Render\ContentSnapshot;
use ChatCms\Schema\FieldError;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\SiteServices;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Stream;
use PHPUnit\Framework\TestCase;

final class MediaLibraryTest extends TestCase
{
    private TempSite $site;
    private SiteServices $s;
    private MediaLibrary $lib;
    private string $public;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->s = new SiteServices($this->site, new FixedClock('2026-12-04T10:00:00Z'));
        $this->public = $this->site->paths->public;
        $this->lib = $this->library();
    }

    /**
     * @param list<string> $downloads media.download_extensions of the site
     * @param (\Closure(): string)|null $idSource candidate ids, instead of random ones
     * @param array<string,mixed> $media further media.* settings
     */
    private function library(array $downloads = [], ?\Closure $idSource = null, array $media = [], MediaUrl $urls = new MediaUrl()): MediaLibrary
    {
        $p = $this->site->paths;
        $limits = new MediaLimits(
            new Config('https://example.com', false, 20, [], [], null, ['download_extensions' => $downloads] + $media + Config::MEDIA_DEFAULTS),
            static fn (string $n): string => '-1',
            static fn (): array => ['webp' => true],
        );
        $refs = new MediaReferences($p, $this->s->entries, $this->s->manifests);
        return new MediaLibrary($p, new \ChatCms\Media\LocalStore($p), $urls, new MediaProcessor($limits), $this->s->draft, $this->s->manifests, $this->s->entries, $refs, $this->s->writeLock, $this->s->audit, $this->s->clock, $idSource);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @return list<string> entries of public_html/media other than .staging */
    private function mediaFolders(): array
    {
        $dir = $this->public . '/media';
        return is_dir($dir) ? array_values(array_diff(scandir($dir), ['.', '..', '.staging'])) : [];
    }

    private function stagingEmpty(): bool
    {
        $dir = $this->public . '/media/.staging';
        return !is_dir($dir) || scandir($dir) === ['.', '..'];
    }

    /** @param callable(): mixed $fn @return list<string> */
    private function errorPaths(callable $fn): array
    {
        try {
            $fn();
        } catch (ValidationFailed $e) {
            return array_map(static fn (FieldError $f): string => $f->path, $e->errors);
        }
        self::fail('expected ValidationFailed');
    }

    private function savePage(?string $image, ?int $base = null): int
    {
        $hero = ['type' => 'hero', 'title' => 'Hi'] + ($image === null ? [] : ['image' => $image]);
        return $this->s->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [$hero]], $base);
    }

    public function test_add_creates_files_and_draft_entry(): void
    {
        $rev = $this->s->manifests->draft()->revision;
        $r = $this->lib->add(Actors::editor(), ImageFixtures::jpeg(1000, 500), 'A red square');

        self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/', $r->id);
        self::assertFalse($r->deduplicated);
        self::assertFileExists("{$this->public}/media/{$r->id}/original.jpg");
        self::assertFileExists("{$this->public}/media/{$r->id}/w800.webp");
        $e = $this->s->draft->get('media', $r->id);
        self::assertSame(
            ['file' => "{$r->id}/original.jpg", 'variants' => ['800' => "{$r->id}/w800.webp"]],
            array_intersect_key($e->data, ['file' => 1, 'variants' => 1]),
        );
        self::assertSame('image/jpeg', $e->data['mime']);
        self::assertSame(1000, $e->data['width']);
        self::assertSame(500, $e->data['height']);
        self::assertSame('A red square', $e->data['alt']);
        self::assertArrayNotHasKey('caption', $e->data);
        self::assertSame(64, strlen($e->data['sha256']));
        self::assertSame(filesize("{$this->public}/media/{$r->id}/original.jpg"), $e->data['bytes']);
        $raw = (string) file_get_contents("{$this->site->paths->entries()}/media/{$r->id}/v1.json");
        self::assertStringContainsString('"variants": {', $raw, 'variants serialise as an object');
        self::assertTrue($this->s->draft->mediaExists($r->id));
        self::assertSame($rev + 1, $this->s->manifests->draft()->revision);
        $row = $this->s->audit->read(1)[0];
        self::assertSame('media.add', $row['action']);
        self::assertSame("media/{$r->id}", $row['details']['key']);
        self::assertTrue($this->stagingEmpty());
    }

    public function test_entry_records_md5(): void
    {
        $b = ImageFixtures::png(10, 10);
        $r = $this->lib->add(Actors::editor(), $b, 'x');
        $d = $this->s->draft->get('media', $r->id)->data;
        self::assertSame(hash('md5', $b), $d['md5']);
        self::assertSame(hash('sha256', $b), $d['sha256']);
    }

    public function test_dedupe_by_md5_when_entry_has_no_sha256(): void
    {
        $b = ImageFixtures::png(10, 10);
        $first = $this->lib->add(Actors::editor(), $b, 'x');
        $v = $this->s->entries->versions('media', $first->id);
        $data = $this->s->entries->get('media', $first->id, $v[count($v) - 1])->data;
        unset($data['sha256']);
        $this->s->draft->putMedia(Actors::editor(), $first->id, $data, $v[count($v) - 1], 'media.update', true);
        $again = $this->lib->add(Actors::editor(), $b, 'y');
        self::assertTrue($again->deduplicated);
        self::assertSame($first->id, $again->id);
    }

    public function test_duplicates_by_md5_when_a_sha256_is_missing(): void
    {
        $both = ['sha256' => 'aaa', 'md5' => 'mmm'];
        self::assertTrue(MediaLibrary::matches($both, null, 'mmm'), 'entry with both, upload with md5 only');
        self::assertFalse(MediaLibrary::matches(['sha256' => 'aaa'], null, 'mmm'), 'entry with sha256 only, upload with md5 only');
        self::assertTrue(MediaLibrary::matches(['md5' => 'mmm'], 'aaa', 'mmm'), 'entry with md5 only, upload with both');
        self::assertFalse(MediaLibrary::matches($both, 'bbb', 'mmm'), 'both have a sha256 and they differ');
        self::assertTrue(MediaLibrary::matches($both, 'aaa', 'other'), 'both have a sha256 and they match');
    }

    public function test_sha256_decides_when_the_entry_has_one(): void
    {
        $b = ImageFixtures::png(10, 10);
        $first = $this->lib->add(Actors::editor(), $b, 'x');
        $v = $this->s->entries->versions('media', $first->id);
        $data = $this->s->entries->get('media', $first->id, $v[count($v) - 1])->data;
        $data['sha256'] = hash('sha256', 'something else');
        $this->s->draft->putMedia(Actors::editor(), $first->id, $data, $v[count($v) - 1], 'media.update', true);
        self::assertSame(hash('md5', $b), $data['md5']);
        $again = $this->lib->add(Actors::editor(), $b, 'y');
        self::assertFalse($again->deduplicated);
        self::assertNotSame($first->id, $again->id);
    }

    public function test_add_stream_large_attachment(): void
    {
        $lib = $this->library([], null, ['max_bytes' => 60_000_000]);
        $path = $this->public . "/../big-upload.pdf";
        file_put_contents($path, "%PDF-1.4\n");
        $h = fopen($path, 'ab');
        ftruncate($h, 50_000_000);
        fclose($h);
        $body = Stream::create(fopen($path, 'rb'));
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $r = $lib->addStream(Actors::editor(), $body, 'big.pdf', 'A big file');
        $growth = memory_get_peak_usage() - $before;
        self::assertFalse($r->deduplicated);
        self::assertSame(50_000_000, $this->s->draft->get('media', $r->id)->data['bytes']);
        self::assertLessThan(16 * 1048576, $growth);
        self::assertTrue($this->stagingEmpty());
    }

    public function test_image_folder_holds_only_its_files(): void
    {
        $r = $this->lib->add(Actors::editor(), ImageFixtures::jpeg(1000, 500), 'x');
        $files = array_values(array_diff(scandir("{$this->public}/media/{$r->id}"), ['.', '..']));
        self::assertSame(['original.jpg', 'w800.webp'], $files);
    }

    public function test_a_failing_write_leaves_no_staging_folder_and_propagates(): void
    {
        $dir = fopen($this->public, "rb");   // reading a directory fails
        try {
            $this->lib->addStream(Actors::editor(), Stream::create($dir), 'a.pdf', 'x');
            self::fail('expected RuntimeException');
        } catch (\RuntimeException $e) {
            self::assertNotInstanceOf(MediaRejected::class, $e);
        }
        self::assertTrue($this->stagingEmpty());
        self::assertSame([], $this->mediaFolders());
    }

    public function test_same_bytes_deduplicate(): void
    {
        $ed = Actors::editor();
        $b = ImageFixtures::png(10, 10);
        $a = $this->lib->add($ed, $b, 'x');
        $rev = $this->s->manifests->draft()->revision;
        $c = $this->lib->add($ed, $b, 'y');

        self::assertSame($a->id, $c->id);
        self::assertTrue($c->deduplicated);
        self::assertSame([$a->id], $this->mediaFolders());
        self::assertTrue($this->stagingEmpty());
        self::assertSame($rev, $this->s->manifests->draft()->revision, 'nothing written');
        self::assertSame('x', $this->s->draft->get('media', $a->id)->data['alt']);
    }

    public function test_dedupe_restores_an_entry_removed_from_the_draft(): void
    {
        $ed = Actors::editor();
        $b = ImageFixtures::png(10, 10);
        $a = $this->lib->add($ed, $b, 'kept alt', 'cap');
        $this->s->draft->removeMedia($ed, $a->id, 'media.delete');

        $c = $this->lib->add($ed, $b, 'other alt');
        self::assertSame($a->id, $c->id);
        self::assertTrue($c->deduplicated);
        self::assertTrue($this->s->draft->mediaExists($a->id));
        $e = $this->s->draft->get('media', $a->id);
        self::assertSame(2, $e->version);
        self::assertSame('kept alt', $e->data['alt']);
        self::assertSame('cap', $e->data['caption']);
        self::assertSame('media.restore', $this->s->audit->read(1)[0]['action']);
        self::assertSame([$a->id], $this->mediaFolders());
    }

    public function test_dedupe_skips_ids_whose_folder_is_gone(): void
    {
        $ed = Actors::editor();
        $b = ImageFixtures::png(10, 10);
        $a = $this->lib->add($ed, $b, 'x');
        foreach (glob("{$this->public}/media/{$a->id}/*") ?: [] as $f) {
            unlink($f);
        }
        rmdir("{$this->public}/media/{$a->id}");

        $c = $this->lib->add($ed, $b, 'x');
        self::assertNotSame($a->id, $c->id);
        self::assertFalse($c->deduplicated);
    }

    public function test_rejected_upload_leaves_no_files(): void
    {
        $rev = $this->s->manifests->draft()->revision;
        try {
            $this->lib->add(Actors::editor(), '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x');
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('unsupported_type', $e->reason);
        }
        self::assertSame([], $this->mediaFolders());
        self::assertTrue($this->stagingEmpty());
        self::assertSame($rev, $this->s->manifests->draft()->revision);
        self::assertSame([], $this->s->audit->read());
    }

    public function test_alt_rules(): void
    {
        $ed = Actors::editor();
        self::assertSame(['/alt'], $this->errorPaths(fn () => $this->lib->add($ed, ImageFixtures::jpeg(20, 20), '  ')));
        self::assertSame(['/alt'], $this->errorPaths(fn () => $this->lib->add($ed, ImageFixtures::jpeg(20, 20), str_repeat('é', 501))));
        self::assertSame([], $this->mediaFolders());
        self::assertTrue($this->stagingEmpty());

        $pdf = $this->lib->add($ed, ImageFixtures::pdf(), '');
        $e = $this->s->draft->get('media', $pdf->id);
        self::assertSame('', $e->data['alt']);
        self::assertSame([], $e->data['variants']);
        self::assertArrayNotHasKey('width', $e->data);
        self::assertFileExists("{$this->public}/media/{$pdf->id}/file.pdf");

        self::assertSame(['/caption'], $this->errorPaths(fn () => $this->lib->add($ed, ImageFixtures::png(12, 12), 'ok', str_repeat('c', 1001))));
        $trimmed = $this->lib->add($ed, ImageFixtures::png(13, 13), '  Alt  ', '  Cap ');
        $d = $this->s->draft->get('media', $trimmed->id)->data;
        self::assertSame(['Alt', 'Cap'], [$d['alt'], $d['caption']]);
        self::assertTrue($this->stagingEmpty());
    }

    public function test_attachment_url_uses_its_name(): void
    {
        $r = $this->lib->add(Actors::editor(), ImageFixtures::pdf(), '', null, 'upload', null, 'Price List.pdf');
        self::assertSame("/media/{$r->id}/price-list.pdf", $this->lib->get($r->id)['url']);
        self::assertSame("{$r->id}/price-list.pdf", $this->s->draft->get('media', $r->id)->data['file']);
    }

    public function test_existing_original_pdf_entry_still_works(): void
    {
        $id = 'm_0123456789ab';
        $bytes = ImageFixtures::pdf();
        mkdir("{$this->public}/media/$id", 0775, true);
        file_put_contents("{$this->public}/media/$id/original.pdf", $bytes);
        $data = ['file' => "$id/original.pdf", 'variants' => [], 'mime' => 'application/pdf', 'bytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes), 'alt' => ''];
        $this->s->draft->putMedia(null, $id, $data, null, 'media.add');

        self::assertSame("/media/$id/original.pdf", $this->lib->list()[0]['url']);
        self::assertSame("/media/$id/original.pdf", $this->lib->get($id)['url']);
        $snapshot = ContentSnapshot::load($this->s->manifests->draft(), $this->s->entries, $this->s->schema, $this->s->validator, new \ChatCms\Media\MediaUrl());
        self::assertSame("/media/$id/original.pdf", $snapshot->media($id)['url']);
        $again = $this->lib->add(Actors::editor(), $bytes, '', null, 'upload', null, 'Other.pdf');
        self::assertSame([$id, true], [$again->id, $again->deduplicated], 'the same bytes keep the first file');
        self::assertTrue($this->lib->purge(Actors::publisher(), $id, true)['purged']);
        self::assertDirectoryDoesNotExist("{$this->public}/media/$id");
    }

    public function test_urls_carry_the_base(): void
    {
        $base = 'https://cdn.example.net/site-a';
        $this->lib = $this->library(urls: new MediaUrl($base));
        $id = $this->lib->add(Actors::editor(), ImageFixtures::jpeg(1200, 800), 'A photo')->id;

        self::assertSame("$base/media/$id/original.jpg", $this->lib->list()[0]['url']);
        $got = $this->lib->get($id);
        self::assertSame("$base/media/$id/original.jpg", $got['url']);
        self::assertNotSame([], $got['variants']);
        foreach ($got['variants'] as $w => $u) {
            self::assertMatchesRegularExpression('#^' . preg_quote("$base/media/$id/w$w.", '#') . '[a-z]+$#D', $u);
        }
    }

    public function test_template_media_gives_type_and_size(): void
    {
        $r = $this->lib->add(Actors::editor(), ImageFixtures::pdf(), 'Prices', null, 'upload', null, 'prices.pdf');
        $snapshot = ContentSnapshot::load($this->s->manifests->draft(), $this->s->entries, $this->s->schema, $this->s->validator, new \ChatCms\Media\MediaUrl());
        $m = $snapshot->media($r->id);
        self::assertSame(['application/pdf', strlen(ImageFixtures::pdf()), "/media/{$r->id}/prices.pdf"], [$m['mime'], $m['bytes'], $m['url']]);
    }

    public function test_listed_download_goes_to_data_files(): void
    {
        $this->lib = $this->library(['ifc']);
        $p = $this->site->paths;
        $id = $this->lib->add(Actors::editor(), 'IFC data', '', null, 'upload', null, 'Model.ifc')->id;

        self::assertFileExists($p->files() . "/$id/model.ifc");
        self::assertDirectoryDoesNotExist($p->media() . "/$id");
        self::assertSame("/_files/$id/model.ifc", $this->lib->get($id)['url']);
        $data = $this->s->draft->get('media', $id)->data;
        self::assertSame(['private', "$id/model.ifc", 'application/octet-stream'], [$data['store'], $data['file'], $data['mime']]);
        self::assertSame([], array_values(array_diff(scandir($p->filesStaging()), ['.', '..'])));
    }

    public function test_checked_upload_never_dedupes_onto_a_listed_download(): void
    {
        $this->lib = $this->library(['ifc']);
        $bytes = ImageFixtures::pdf();
        $listed = $this->lib->add(Actors::editor(), $bytes, '', null, 'upload', null, 'photo.ifc');
        $checked = $this->lib->add(Actors::editor(), $bytes, '', null, 'upload', null, 'photo.pdf');

        self::assertFalse($checked->deduplicated);
        self::assertNotSame($listed->id, $checked->id);
        self::assertDirectoryExists($this->site->paths->files() . '/' . $listed->id);
        self::assertDirectoryExists($this->site->paths->media() . '/' . $checked->id);
    }

    public function test_listed_download_never_dedupes_onto_a_checked_file(): void
    {
        $this->lib = $this->library(['ifc']);
        $bytes = ImageFixtures::pdf();
        $checked = $this->lib->add(Actors::editor(), $bytes, '', null, 'upload', null, 'photo.pdf');
        $listed = $this->lib->add(Actors::editor(), $bytes, '', null, 'upload', null, 'photo.ifc');

        self::assertFalse($listed->deduplicated);
        self::assertNotSame($checked->id, $listed->id);
        self::assertDirectoryExists($this->site->paths->files() . '/' . $listed->id);
        self::assertSame('private', $this->s->draft->get('media', $listed->id)->data['store']);
        self::assertArrayNotHasKey('store', $this->s->draft->get('media', $checked->id)->data);
    }

    public function test_same_tier_still_dedupes(): void
    {
        $this->lib = $this->library(['ifc']);
        $first = $this->lib->add(Actors::editor(), 'IFC data', '', null, 'upload', null, 'a.ifc');
        $again = $this->lib->add(Actors::editor(), 'IFC data', '', null, 'upload', null, 'b.ifc');

        self::assertTrue($again->deduplicated);
        self::assertSame($first->id, $again->id);
    }

    public function test_new_ids_skip_ids_taken_in_either_location_or_by_an_entry(): void
    {
        $p = $this->site->paths;
        mkdir($p->media() . '/m_000000000001', 0775, true);
        mkdir($p->files() . '/m_000000000002', 0770, true);
        mkdir($p->entries() . '/media/m_000000000003', 0775, true);
        $candidates = ['m_000000000001', 'm_000000000002', 'm_000000000003', 'm_000000000004'];
        $lib = $this->library([], static function () use (&$candidates): string {
            return array_shift($candidates);
        });

        $id = $lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'x')->id;

        self::assertSame('m_000000000004', $id);
        self::assertSame([], $candidates);
    }

    public function test_new_ids_skip_ids_reserved_by_an_upload_in_progress(): void
    {
        // Another upload picked these ids under the lock and is storing them now, outside it.
        $p = $this->site->paths;
        mkdir($p->mediaStaging() . '/m_000000000001', 0775, true);
        mkdir($p->filesStaging() . '/m_000000000002', 0770, true);
        $candidates = ['m_000000000001', 'm_000000000002', 'm_000000000003'];
        $lib = $this->library([], static function () use (&$candidates): string {
            return array_shift($candidates);
        });

        $id = $lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'x')->id;

        self::assertSame('m_000000000003', $id);
        self::assertDirectoryExists($p->mediaStaging() . '/m_000000000001', 'another upload\'s folder is left alone');
        self::assertDirectoryDoesNotExist($p->mediaStaging() . '/m_000000000003');
    }

    public function test_clear_stale_staging_and_sweep_every(): void
    {
        $p = $this->site->paths;
        mkdir($p->mediaStaging() . '/old', 0775, true);
        mkdir($p->mediaStaging() . '/new', 0775, true);
        touch($p->mediaStaging() . '/old', time() - 7200);
        $this->lib->clearStaleStaging();
        self::assertDirectoryDoesNotExist($p->mediaStaging() . '/old');
        self::assertDirectoryExists($p->mediaStaging() . '/new');
        self::assertSame(0, $this->lib->sweepEvery());
    }

    public function test_purge_and_sweep_cover_data_files(): void
    {
        $this->lib = $this->library(['ifc']);
        $p = $this->site->paths;
        $purged = $this->lib->add(Actors::editor(), 'one', '', null, 'upload', null, 'one.ifc')->id;
        self::assertTrue($this->lib->purge(Actors::publisher(), $purged, true)['purged']);
        self::assertDirectoryDoesNotExist($p->files() . "/$purged");

        $abandoned = $this->lib->add(Actors::editor(), 'two', '', null, 'upload', null, 'two.ifc')->id;
        $stale = $p->filesStaging() . '/x';
        mkdir($stale, 0770, true);
        touch($stale, time() - 7200);
        $this->s->clock->advance('+8 days');
        self::assertSame([$abandoned], $this->lib->sweepAbandoned());
        self::assertDirectoryDoesNotExist($p->files() . "/$abandoned");
        self::assertDirectoryDoesNotExist($stale);
    }

    public function test_template_media_gives_files_url(): void
    {
        $this->lib = $this->library(['ifc']);
        $r = $this->lib->add(Actors::editor(), 'IFC data', '', null, 'upload', null, 'Model.ifc');
        $snapshot = ContentSnapshot::load($this->s->manifests->draft(), $this->s->entries, $this->s->schema, $this->s->validator, new \ChatCms\Media\MediaUrl());
        self::assertSame("/_files/{$r->id}/model.ifc", $snapshot->media($r->id)['url']);
        self::assertArrayHasKey("/_files/{$r->id}/model.ifc", $snapshot->mediaUrls());
    }

    public function test_entry_tools_still_refuse_media(): void
    {
        $id = $this->lib->add(Actors::editor(), ImageFixtures::png(10, 10), 'x')->id;
        $this->expectException(NotAllowed::class);
        $this->s->draft->save(Actors::publisher(), 'media', $id, $this->s->draft->get('media', $id)->data, 1);
    }

    public function test_update_alt_with_base_version(): void
    {
        $ed = Actors::editor();
        $id = $this->lib->add($ed, ImageFixtures::png(10, 10), 'Old', 'Cap')->id;
        self::assertSame(2, $this->lib->update($ed, $id, 1, 'New', null));
        $d = $this->s->draft->get('media', $id)->data;
        self::assertSame(['New', 'Cap'], [$d['alt'], $d['caption']]);
        self::assertSame('media.update', $this->s->audit->read(1)[0]['action']);

        self::assertSame(3, $this->lib->update($ed, $id, 2, null, ''));
        $d = $this->s->draft->get('media', $id)->data;
        self::assertSame('New', $d['alt']);
        self::assertArrayNotHasKey('caption', $d, 'an empty caption removes it');

        self::assertSame(['/alt'], $this->errorPaths(fn () => $this->lib->update($ed, $id, 3, ' ', null)));
        try {
            $this->lib->update($ed, $id, 1, 'Again', null);
            self::fail('expected Conflict');
        } catch (Conflict $e) {
            self::assertSame(3, $e->currentVersion);
        }
        $this->expectException(NotFound::class);
        $this->lib->update($ed, 'm_000000000000', 1, 'x', null);
    }

    public function test_list_and_get_with_usage(): void
    {
        $ed = Actors::editor();
        $id = $this->lib->add($ed, ImageFixtures::jpeg(1000, 500), 'Hero', 'Caption')->id;
        $this->s->clock->advance('+1 minute');
        $pdf = $this->lib->add($ed, ImageFixtures::pdf(), '')->id;
        $this->savePage($id);
        $this->s->draft->save($ed, 'settings', 'settings', ['siteName' => 'Acme'], null);

        $g = $this->lib->get($id);
        self::assertSame($id, $g['id']);
        self::assertSame("/media/$id/original.jpg", $g['url']);
        self::assertSame([800 => "/media/$id/w800.webp"], $g['variants']);
        self::assertSame(['image/jpeg', 1000, 500, 'Hero', 'Caption', 1], [$g['mime'], $g['width'], $g['height'], $g['alt'], $g['caption'], $g['version']]);
        self::assertSame(['page/home'], $g['used_in_draft']);
        self::assertSame([], $g['used_live']);

        $this->s->releases()->publish(Actors::publisher(), 'first', $this->s->manifests->draft()->revision);
        self::assertSame(['page/home'], $this->lib->get($id)['used_live']);

        $list = $this->lib->list();
        self::assertSame([$pdf, $id], array_column($list, 'id'), 'newest first');
        self::assertSame("/media/$id/original.jpg", $list[1]['url']);
        self::assertSame("/media/$pdf/file.pdf", $list[0]['url']);
        self::assertNull($list[0]['width']);
        self::assertNull($list[0]['caption']);
        self::assertSame('2026-12-04T10:01:00Z', $list[0]['at']);
        self::assertSame(['id', 'url', 'mime', 'width', 'height', 'bytes', 'alt', 'caption', 'version', 'at'], array_keys($list[1]));
        self::assertSame([$id], array_column($this->lib->list(1, 1), 'id'));

        $this->expectException(NotFound::class);
        $this->lib->get('m_000000000000');
    }
}
