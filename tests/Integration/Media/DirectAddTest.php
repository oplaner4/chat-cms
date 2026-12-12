<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Error\MediaRejected;
use ChatCms\Error\ValidationFailed;
use ChatCms\Media\FileNames;
use ChatCms\Media\S3\IncomingObject;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** MediaLibrary::addObject: a file the browser put under incoming/ becomes media, in `direct` mode on FakeBuckets. */
final class DirectAddTest extends TestCase
{
    private TempSite $site;
    private FakeBucket $public;
    private FakeBucket $private;
    private App $app;
    private int $uploads = 0;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->public = new FakeBucket('media-bucket');
        $this->private = new FakeBucket('media-private');
        $this->public->peers = ['media-private' => $this->private];
        $this->private->peers = ['media-bucket' => $this->public];
        $this->app = $this->boot();
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    /** @param list<string> $downloads */
    private function boot(string $access = 'direct', array $downloads = []): App
    {
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789',
            publicUrl: 'https://cdn.example.com', access: $access, privateBucket: $access === 'direct' ? 'media-private' : null);
        $media = ['max_bytes' => 100_000_000, 'download_extensions' => $downloads] + Config::MEDIA_DEFAULTS;
        $config = new Config('https://example.com', false, 20, [], [], null, $media, storage: $storage);
        return $this->site->boot($config, $this->public, $access === 'direct' ? $this->private : null);
    }

    /** The client's PUT to a fresh incoming key, and the HEAD that describes it. */
    private function upload(string $bytes, ?string $name = 'photo.jpg', ?App $app = null): IncomingObject
    {
        $app ??= $this->app;
        $key = $app->s3->incomingKey('u' . ++$this->uploads);
        ($app === $this->app ? $this->private : $this->public)->put($key, $bytes, 'application/octet-stream');
        return $app->s3->incoming($key, $name, strlen($bytes));
    }

    /** @return list<string> the keys of $bucket under $prefix */
    private static function keys(FakeBucket $bucket, string $prefix): array
    {
        return array_values(array_filter(array_keys($bucket->objects), static fn (string $k): bool => str_starts_with($k, $prefix)));
    }

    /** @return list<string> */
    private function incoming(): array
    {
        return [...self::keys($this->private, 'incoming/'), ...self::keys($this->public, 'incoming/')];
    }

    /** @return list<string> the folders in both staging locations */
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

    /** @return list<string> */
    private function mediaEntries(): array
    {
        $dir = $this->site->paths->entries() . '/media';
        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    /** @return array<string,mixed> */
    private function entry(string $id): array
    {
        $v = $this->app->entries->versions('media', $id);
        return $this->app->entries->get('media', $id, $v[count($v) - 1])->data;
    }

    /** Asserts that a failed upload left no object, no entry, no reserved folder and no incoming object. */
    private function assertNothingLeft(): void
    {
        self::assertSame([], self::keys($this->public, 'media/'), 'no public object');
        self::assertSame([], self::keys($this->private, 'files/'), 'no private object');
        self::assertSame([], $this->mediaEntries(), 'no entry');
        self::assertSame([], $this->staged(), 'the id is free again');
        self::assertSame([], $this->incoming(), 'the incoming object is gone');
    }

    private static function bigPdf(int $bytes): string
    {
        $pdf = ImageFixtures::pdf();
        $head = "%PDF-1.4\n";
        return $head . str_repeat("% padding padding padding\n", intdiv($bytes - strlen($pdf), 26)) . substr($pdf, strlen($head));
    }

    public function test_an_image_is_stored_with_its_variants(): void
    {
        $bytes = ImageFixtures::jpeg(1200, 800);
        $r = $this->app->media->addObject(Actors::editor(), $this->upload($bytes), 'A cat');

        self::assertFalse($r->deduplicated);
        $objects = self::keys($this->public, "media/{$r->id}/");
        self::assertContains("media/{$r->id}/original.jpg", $objects);
        self::assertGreaterThan(1, count($objects), 'the variants too');
        foreach ($objects as $key) {
            self::assertStringStartsWith('image/', $this->public->objects[$key]['contentType'], $key);
        }
        $data = $this->entry($r->id);
        self::assertSame(md5($bytes), $data['md5']);
        self::assertArrayNotHasKey('sha256', $data);
        self::assertSame([1200, 800], [$data['width'], $data['height']]);
        self::assertSame('A cat', $this->app->media->get($r->id)['alt']);
        self::assertSame([], $this->incoming());
        self::assertSame([], $this->staged());
        $audit = (string) file_get_contents(glob($this->site->paths->data . '/audit-*.log')[0]);
        self::assertStringContainsString('"direct":true', $audit);
    }

    public function test_a_pdf_is_copied_not_downloaded(): void
    {
        $bytes = self::bigPdf(40_000_000);
        $in = $this->upload($bytes, 'Annual Report.pdf');
        $this->private->bytesSent = 0;
        $r = $this->app->media->addObject(Actors::editor(), $in, '');

        self::assertLessThan(9 * 1_048_576, $this->private->bytesSent, 'only the opening bytes are read');
        $key = "media/{$r->id}/annual-report.pdf";
        self::assertSame([$key], self::keys($this->public, "media/{$r->id}/"));
        self::assertSame($bytes, $this->public->objects[$key]['body']);
        self::assertSame('application/pdf', $this->public->objects[$key]['contentType']);
        self::assertSame([], $this->incoming());
    }

    public function test_a_pdf_named_docx_is_stored_as_pdf(): void
    {
        $r = $this->app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::pdf(), 'report.docx'), '');

        self::assertSame(["media/{$r->id}/" . FileNames::slug('report.docx') . '.pdf'], self::keys($this->public, "media/{$r->id}/"));
        self::assertSame('application/pdf', $this->entry($r->id)['mime']);
    }

    public function test_a_file_without_a_name_is_accepted_by_content(): void
    {
        $r = $this->app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::pdf(), null), '');

        self::assertSame(["media/{$r->id}/file.pdf"], self::keys($this->public, "media/{$r->id}/"));
    }

    public function test_a_listed_download_goes_to_the_private_tier(): void
    {
        $app = $this->app = $this->boot(downloads: ['ifc']);
        $r = $app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::jpeg(40, 20), 'model.ifc'), '');

        $object = $this->private->objects["files/{$r->id}/model.ifc"] ?? null;
        self::assertNotNull($object);
        self::assertSame('application/octet-stream', $object['contentType']);
        self::assertSame('attachment; filename="model.ifc"', $object['disposition']);
        self::assertSame([], self::keys($this->public, 'media/'));
        self::assertSame([], self::keys($this->private, 'media/'));
        self::assertSame('private', $this->entry($r->id)['store']);
        self::assertSame([], $this->incoming());
    }

    public function test_a_duplicate_answers_the_existing_id(): void
    {
        $bytes = ImageFixtures::jpeg(1200, 800);
        $first = $this->app->media->addObject(Actors::editor(), $this->upload($bytes), 'A cat');
        $objects = $this->public->objects;
        $again = $this->app->media->addObject(Actors::editor(), $this->upload($bytes), 'Another cat');

        self::assertTrue($again->deduplicated);
        self::assertSame($first->id, $again->id);
        self::assertSame(array_keys($objects), array_keys($this->public->objects), 'no second set of objects');
        self::assertSame([$first->id], $this->mediaEntries());
        self::assertSame([], $this->incoming());
        self::assertSame([], $this->staged());
    }

    public function test_the_same_file_through_php_and_direct_is_stored_once(): void
    {
        $jpeg = ImageFixtures::jpeg(40, 20);
        $php = $this->app->media->add(Actors::editor(), $jpeg, 'PHP first');
        $direct = $this->app->media->addObject(Actors::editor(), $this->upload($jpeg), 'then direct');
        self::assertTrue($direct->deduplicated, 'an entry with both hashes, an upload with its md5');
        self::assertSame($php->id, $direct->id);

        $png = ImageFixtures::png(30, 30);
        $direct = $this->app->media->addObject(Actors::editor(), $this->upload($png, 'a.png'), 'direct first');
        $php = $this->app->media->add(Actors::editor(), $png, 'then PHP');
        self::assertTrue($php->deduplicated, 'an entry with its md5, an upload with both hashes');
        self::assertSame($direct->id, $php->id);
        self::assertCount(2, $this->mediaEntries());
    }

    public function test_an_entry_without_an_md5_is_no_duplicate_of_a_direct_upload(): void
    {
        $jpeg = ImageFixtures::jpeg(40, 20);
        $first = $this->app->media->add(Actors::editor(), $jpeg, 'x');
        $v = $this->app->entries->versions('media', $first->id);
        $data = $this->entry($first->id);
        unset($data['md5']);
        $this->app->draft->putMedia(Actors::editor(), $first->id, $data, $v[count($v) - 1], 'media.update', true);

        $direct = $this->app->media->addObject(Actors::editor(), $this->upload($jpeg), 'y');
        self::assertFalse($direct->deduplicated, 'only a sha256 on one side and only an md5 on the other: no match');
        self::assertNotSame($first->id, $direct->id);
    }

    public function test_a_refused_file_leaves_nothing(): void
    {
        try {
            $this->app->media->addObject(Actors::editor(), $this->upload("just some text\n", 'notes.txt'), '');
            self::fail('expected MediaRejected');
        } catch (MediaRejected $e) {
            self::assertSame('unsupported_type', $e->reason);
        }
        $this->assertNothingLeft();
    }

    public function test_the_incoming_object_is_deleted_in_every_outcome(): void
    {
        $pdf = ImageFixtures::pdf();
        $this->app->media->addObject(Actors::editor(), $this->upload($pdf), '');
        self::assertSame([], $this->incoming(), 'stored');

        $this->app->media->addObject(Actors::editor(), $this->upload($pdf), '');
        self::assertSame([], $this->incoming(), 'duplicate');

        try {
            $this->app->media->addObject(Actors::editor(), $this->upload("text\n", 'a.txt'), '');
        } catch (MediaRejected) {
        }
        self::assertSame([], $this->incoming(), 'refused');

        $in = $this->upload(ImageFixtures::pdf() . "% other\n");
        $this->public->failOn = static fn (string $method): ?StorageError => $method === 'copy' ? new StorageError('AccessDenied') : null;
        try {
            $this->app->media->addObject(Actors::editor(), $in, '');
            self::fail('expected a StorageError');
        } catch (StorageError) {
        }
        self::assertSame([], $this->incoming(), 'storage error');
    }

    public function test_a_failed_drop_of_the_incoming_object_is_swallowed(): void
    {
        $in = $this->upload(ImageFixtures::pdf());
        $this->private->failOn = static fn (string $method): ?StorageError => $method === 'delete' ? new StorageError('AccessDenied') : null;
        $r = $this->app->media->addObject(Actors::editor(), $in, '');

        self::assertFalse($r->deduplicated);
        self::assertSame([$in->key], $this->incoming(), 'the sweep takes it');
    }

    public function test_a_failing_copy_leaves_no_object_and_no_entry(): void
    {
        $in = $this->upload(ImageFixtures::pdf());
        $this->public->failOn = static fn (string $method): ?StorageError => $method === 'copy' ? new StorageError('AccessDenied') : null;
        try {
            $this->app->media->addObject(Actors::editor(), $in, '');
            self::fail('expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame('AccessDenied', $e->s3Code);
        }
        $this->assertNothingLeft();
    }

    public function test_a_failing_variant_removes_the_files_already_written(): void
    {
        $in = $this->upload(ImageFixtures::jpeg(1200, 800));
        $puts = 0;
        $this->public->failOn = static function (string $method) use (&$puts): ?StorageError {
            return $method === 'put' && ++$puts === 2 ? new StorageError('AccessDenied') : null;
        };
        try {
            $this->app->media->addObject(Actors::editor(), $in, 'A cat');
            self::fail('expected a StorageError');
        } catch (StorageError) {
        }
        self::assertSame(2, $puts, 'one object was written before the failure');
        $this->assertNothingLeft();
    }

    public function test_a_failing_entry_removes_the_objects(): void
    {
        $in = $this->upload(ImageFixtures::pdf());
        $lockFile = $this->site->paths->locks() . '/write.lock';
        $this->public->failOn = static function (string $method) use ($lockFile): ?StorageError {
            if ($method === 'copy' && !is_dir($lockFile)) {
                // The lock cannot be taken again once the object is copied: its file is now a folder.
                @unlink($lockFile);
                mkdir($lockFile);
            }
            return null;
        };
        try {
            $this->app->media->addObject(Actors::editor(), $in, '');
            self::fail('expected the lock to fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Cannot open lock file', $e->getMessage());
        } finally {
            if (is_dir($lockFile)) {
                rmdir($lockFile);
            }
        }
        $this->assertNothingLeft();
    }

    public function test_the_write_lock_is_free_while_the_file_is_stored(): void
    {
        $lockFile = $this->site->paths->locks() . '/write.lock';
        $probes = [];
        $this->public->failOn = static function (string $method) use ($lockFile, &$probes): ?StorageError {
            if ($method === 'put' || $method === 'copy') {
                // A separate open file description: flock conflicts with a lock this process holds through another.
                $h = fopen($lockFile, 'c');
                $probes[] = flock($h, LOCK_EX | LOCK_NB);
                flock($h, LOCK_UN);
                fclose($h);
            }
            return null;
        };
        $this->app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::jpeg(1200, 800)), 'A cat');
        $this->app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::pdf()), '');

        self::assertGreaterThan(2, count($probes));
        self::assertNotContains(false, $probes, 'the write lock is not held during a put or a copy');
    }

    public function test_progress_is_reported_while_the_file_is_stored(): void
    {
        $calls = 0;
        $this->app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::pdf()), '', null, static function () use (&$calls): void {
            $calls++;
        });
        self::assertGreaterThan(0, $calls);
    }

    public function test_an_etag_that_is_no_md5_records_both_hashes(): void
    {
        $bytes = ImageFixtures::pdf();
        $this->private->etagOverride = '"0123456789abcdef-2"';
        $this->public->etagOverride = '"0123456789abcdef-2"';
        $r = $this->app->media->addObject(Actors::editor(), $this->upload($bytes), '');

        $data = $this->entry($r->id);
        self::assertSame(md5($bytes), $data['md5']);
        self::assertSame(hash('sha256', $bytes), $data['sha256']);
    }

    public function test_a_matching_sha256_decides_over_the_md5(): void
    {
        $bytes = ImageFixtures::pdf();
        $first = $this->app->media->add(Actors::editor(), $bytes, '');
        $v = $this->app->entries->versions('media', $first->id);
        $data = $this->entry($first->id);
        $data['md5'] = md5('something else');
        $this->app->draft->putMedia(Actors::editor(), $first->id, $data, $v[count($v) - 1], 'media.update', true);
        $this->private->etagOverride = '"0123456789abcdef-2"';

        $direct = $this->app->media->addObject(Actors::editor(), $this->upload($bytes), '');
        self::assertTrue($direct->deduplicated, 'both sides have a sha256, and those match');
        self::assertSame($first->id, $direct->id);
    }

    public function test_alt_text_is_checked_before_anything_is_stored(): void
    {
        try {
            $this->app->media->addObject(Actors::editor(), $this->upload(ImageFixtures::jpeg(40, 20)), '   ');
            self::fail('expected ValidationFailed');
        } catch (ValidationFailed) {
        }
        $this->assertNothingLeft();
    }

    public function test_without_direct_mode_it_is_refused(): void
    {
        $app = $this->boot('server');
        $in = $this->upload(ImageFixtures::pdf(), 'a.pdf', $app);
        $this->expectException(\LogicException::class);
        $app->media->addObject(Actors::editor(), $in, '');
    }
}
