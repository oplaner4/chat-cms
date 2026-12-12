<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Error\SchemaError;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Ops\MediaPush;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** cms media push: a site with three public media ids and one listed download, moved into an in-memory bucket. */
final class MediaPushTest extends TestCase
{
    private const string A = 'm_aaaaaaaaaaaa';
    private const string B = 'm_bbbbbbbbbbbb';
    private const string C = 'm_cccccccccccc';
    private const string D = 'm_dddddddddddd';
    /** Every key of the local media. */
    private const array ALL = [
        'files/m_dddddddddddd/model.ifc',
        'media/m_aaaaaaaaaaaa/480.webp',
        'media/m_aaaaaaaaaaaa/original.jpg',
        'media/m_bbbbbbbbbbbb/report.pdf',
        'media/m_cccccccccccc/logo.png',
    ];

    private TempSite $site;
    private FakeBucket $bucket;
    private App $app;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->bucket = new FakeBucket();
        $this->app = $this->boot('s3');
        $this->write('media/' . self::A . '/original.jpg', 'jpeg-bytes');
        $this->write('media/' . self::A . '/480.webp', 'webp');
        $this->write('media/' . self::B . '/report.pdf', 'pdf-bytes');
        $this->write('media/' . self::C . '/logo.png', 'png');
        $this->write('files/' . self::D . '/model.ifc', 'ifc-bytes');
        foreach ([self::A, self::B, self::C, self::D] as $id) {
            $this->site->addMedia($this->app->manifests, $id);
        }
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function boot(?string $driver, string $prefix = ''): App
    {
        $storage = $driver === null ? null : new StorageConfig($driver, 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789', prefix: $prefix);
        return $this->site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $this->bucket);
    }

    /** Writes a file under public_html/ (media/…) or data/ (files/…). */
    private function write(string $rel, string $body): string
    {
        $path = $this->local($rel);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $body);
        return $path;
    }

    private function local(string $rel): string
    {
        $p = $this->site->paths;
        return str_starts_with($rel, 'files/') ? $p->files() . substr($rel, 5) : $p->media() . substr($rel, 5);
    }

    /** @return list<string> */
    private function keys(): array
    {
        $keys = array_keys($this->bucket->objects);
        sort($keys);
        return $keys;
    }

    public function test_push_uploads_everything_with_headers(): void
    {
        $lines = [];
        $result = $this->app->mediaPush()->push(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(['uploaded' => 5, 'skipped' => 0, 'failed' => []], $result);
        self::assertSame(self::ALL, $this->keys());
        $headers = array_map(static fn (array $o): array => [$o['contentType'], $o['disposition']], $this->bucket->objects);
        ksort($headers);
        self::assertSame([
            'files/m_dddddddddddd/model.ifc' => ['application/octet-stream', 'attachment; filename="model.ifc"'],
            'media/m_aaaaaaaaaaaa/480.webp' => ['image/webp', null],
            'media/m_aaaaaaaaaaaa/original.jpg' => ['image/jpeg', null],
            'media/m_bbbbbbbbbbbb/report.pdf' => ['application/pdf', 'attachment'],
            'media/m_cccccccccccc/logo.png' => ['image/png', null],
        ], $headers);
        self::assertSame('jpeg-bytes', $this->bucket->objects['media/m_aaaaaaaaaaaa/original.jpg']['body']);
        self::assertCount(5, $lines);
        self::assertContains('Uploaded media/m_aaaaaaaaaaaa/original.jpg', $lines);
        self::assertContains('Uploaded files/m_dddddddddddd/model.ifc', $lines);
        foreach ($lines as $line) {
            self::assertStringNotContainsString($this->site->root(), $line);
        }
    }

    public function test_push_skips_what_is_there_and_resumes(): void
    {
        $push = $this->app->mediaPush();
        $push->push();
        $lines = [];
        self::assertSame(['uploaded' => 0, 'skipped' => 5, 'failed' => []], $push->push(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        }));
        self::assertContains('Already there media/m_bbbbbbbbbbbb/report.pdf', $lines);

        unset($this->bucket->objects['media/m_bbbbbbbbbbbb/report.pdf']);
        $this->bucket->objects['files/m_dddddddddddd/model.ifc']['body'] = 'short';
        self::assertSame(['uploaded' => 2, 'skipped' => 3, 'failed' => []], $push->push());
        self::assertSame(self::ALL, $this->keys());
        self::assertSame('ifc-bytes', $this->bucket->objects['files/m_dddddddddddd/model.ifc']['body']);
    }

    public function test_push_and_remove_local_work_under_a_prefix(): void
    {
        $push = $this->boot('s3', 'site-a/')->mediaPush();
        self::assertSame(['uploaded' => 5, 'skipped' => 0, 'failed' => []], $push->push());
        self::assertSame(array_map(static fn (string $k): string => "site-a/$k", self::ALL), $this->keys());
        self::assertSame(['uploaded' => 0, 'skipped' => 5, 'failed' => []], $push->push());
        self::assertSame(['removed' => 5, 'kept' => 0, 'folders' => 4], $push->removeLocal());
    }

    public function test_push_goes_on_after_a_failure(): void
    {
        $this->bucket->failOn = static fn (string $method, string $key): ?StorageError => $method === 'put' && $key === 'media/m_bbbbbbbbbbbb/report.pdf'
            ? new StorageError('AccessDenied', 'S3: denied') : null;
        $lines = [];
        $result = $this->app->mediaPush()->push(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(['uploaded' => 4, 'skipped' => 0, 'failed' => ['media/m_bbbbbbbbbbbb/report.pdf: AccessDenied']], $result);
        self::assertNotContains('media/m_bbbbbbbbbbbb/report.pdf', $this->keys());
        self::assertCount(4, $this->keys());
        self::assertContains('Failed media/m_bbbbbbbbbbbb/report.pdf: AccessDenied', $lines);
    }

    public function test_push_goes_on_after_an_unexpected_error(): void
    {
        $this->bucket->failOn = static function (string $method, string $key): ?StorageError {
            if ($method === 'put' && $key === 'files/m_dddddddddddd/model.ifc') {
                throw new \LogicException('boom');
            }
            return null;
        };
        $lines = [];
        $result = $this->app->mediaPush()->push(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(['uploaded' => 4, 'skipped' => 0, 'failed' => ['files/m_dddddddddddd/model.ifc: error']], $result);
        self::assertCount(4, $this->keys());
        self::assertContains('Failed files/m_dddddddddddd/model.ifc: error', $lines);
    }

    public function test_push_ignores_staging_and_links(): void
    {
        $outside = $this->site->root() . '/outside';
        mkdir($outside);
        file_put_contents("$outside/secret.txt", 'secret');
        $this->write('media/.staging/m_eeeeeeeeeeee/half.jpg', 'h');
        $this->write('files/.staging/m_eeeeeeeeeeee/half.ifc', 'h');
        $this->write('media/.htaccess', 'Options -Indexes');
        $this->write('media/m_aaaaaaaaaaaa/.hidden', 'x');
        $this->write('media/other/stray.jpg', 's');
        symlink("$outside/secret.txt", $this->local('media/m_aaaaaaaaaaaa/link.jpg'));
        symlink($outside, $this->local('media/m_ffffffffffff'));
        symlink($outside, $this->local('files/m_ffffffffffff'));

        self::assertSame(['uploaded' => 5, 'skipped' => 0, 'failed' => []], $this->app->mediaPush()->push());
        self::assertSame(self::ALL, $this->keys());
    }

    public function test_media_push_needs_storage(): void
    {
        $this->expectException(SchemaError::class);
        $this->expectExceptionMessage('Config: media.storage is not set');
        $this->boot(null)->mediaPush();
    }

    public function test_probe_names_the_bucket_error(): void
    {
        $this->bucket->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('NoSuchBucket', 'S3: no bucket') : null;
        $this->expectExceptionMessage('the bucket cannot be used (NoSuchBucket)');
        $this->app->mediaPush()->probe();
    }

    public function test_remove_local_keeps_a_file_whose_object_is_missing_or_differs(): void
    {
        $push = $this->app->mediaPush();
        $push->push();
        unset($this->bucket->objects['media/m_bbbbbbbbbbbb/report.pdf']);
        $this->bucket->objects['files/m_dddddddddddd/model.ifc']['body'] = 'other size';
        $lines = [];

        $result = $push->removeLocal(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(['removed' => 3, 'kept' => 2, 'folders' => 2], $result);
        self::assertFileExists($this->local('media/m_bbbbbbbbbbbb/report.pdf'));
        self::assertFileExists($this->local('files/m_dddddddddddd/model.ifc'));
        self::assertDirectoryDoesNotExist($this->local('media/m_aaaaaaaaaaaa'));
        self::assertDirectoryDoesNotExist($this->local('media/m_cccccccccccc'));
        self::assertContains('Kept media/m_bbbbbbbbbbbb/report.pdf: not in the bucket', $lines);
        self::assertContains('Kept files/m_dddddddddddd/model.ifc: another size in the bucket', $lines);
    }

    public function test_remove_local_removes_matched_files_and_empty_folders(): void
    {
        $push = $this->app->mediaPush();
        $push->push();
        mkdir($this->local('media/m_999999999999'));   // an empty folder of an id with an entry
        $this->site->addMedia($this->app->manifests, 'm_999999999999');
        $lines = [];

        $result = $push->removeLocal(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(['removed' => 5, 'kept' => 0, 'folders' => 5], $result);
        foreach ([self::A, self::B, self::C, 'm_999999999999'] as $id) {
            self::assertDirectoryDoesNotExist($this->local("media/$id"));
        }
        self::assertDirectoryDoesNotExist($this->local('files/' . self::D));
        self::assertDirectoryExists($this->site->paths->media());
        self::assertDirectoryExists($this->site->paths->files());
        self::assertSame(self::ALL, $this->keys());
        self::assertContains('Removed media/m_aaaaaaaaaaaa/original.jpg', $lines);
        self::assertContains('Removed folder media/m_aaaaaaaaaaaa/', $lines);
    }

    public function test_remove_local_removes_a_folder_without_an_entry(): void
    {
        $push = $this->app->mediaPush();
        $push->push();
        // Never uploaded, no entry uses them, older than the sweep's 7 days: leftovers of a failed upload.
        $old = time() - 8 * 86400;
        touch($this->write('media/m_eeeeeeeeeeee/orphan.jpg', 'o'), $old);
        touch($this->write('media/m_eeeeeeeeeeee/orphan-480.webp', 'o'), $old);
        touch($this->write('files/m_eeeeeeeeeeee/orphan.ifc', 'o'), $old);
        $lines = [];

        $result = $push->removeLocal(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(['removed' => 8, 'kept' => 0, 'folders' => 6], $result);
        self::assertDirectoryDoesNotExist($this->local('media/m_eeeeeeeeeeee'));
        self::assertDirectoryDoesNotExist($this->local('files/m_eeeeeeeeeeee'));
        self::assertSame(self::ALL, $this->keys());
        self::assertContains('Removed media/m_eeeeeeeeeeee/orphan.jpg (no media entry uses it)', $lines);
    }

    public function test_remove_local_keeps_a_new_file_without_an_entry_unless_the_bucket_holds_it(): void
    {
        // A folder no entry uses yet, written just now (an upload could be on its way to its entry).
        $this->write('media/m_eeeeeeeeeeee/new.jpg', 'new');
        $this->write('media/m_eeeeeeeeeeee/pushed.jpg', 'pushed');
        $push = $this->app->mediaPush();
        $push->push();
        unset($this->bucket->objects['media/m_eeeeeeeeeeee/new.jpg']);
        touch($this->write('media/m_eeeeeeeeeeee/other-size.jpg', 'local'), time() - 86400);
        $this->bucket->objects['media/m_eeeeeeeeeeee/other-size.jpg'] = $this->bucket->objects['media/m_eeeeeeeeeeee/pushed.jpg'];
        $lines = [];

        $result = $push->removeLocal(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        });

        self::assertSame(['removed' => 6, 'kept' => 2, 'folders' => 4], $result);
        self::assertFileExists($this->local('media/m_eeeeeeeeeeee/new.jpg'));
        self::assertFileExists($this->local('media/m_eeeeeeeeeeee/other-size.jpg'));
        self::assertFileDoesNotExist($this->local('media/m_eeeeeeeeeeee/pushed.jpg'));
        self::assertContains('Kept media/m_eeeeeeeeeeee/new.jpg: not in the bucket; no media entry uses it, but it is newer than 7 days', $lines);
        self::assertContains('Kept media/m_eeeeeeeeeeee/other-size.jpg: another size in the bucket; no media entry uses it, but it is newer than 7 days', $lines);
        self::assertContains('Removed media/m_eeeeeeeeeeee/pushed.jpg (no media entry uses it)', $lines);
    }

    public function test_remove_local_says_when_kept_media_is_no_longer_in_the_draft(): void
    {
        $push = $this->app->mediaPush();
        $push->push();
        unset($this->bucket->objects['media/m_bbbbbbbbbbbb/report.pdf']);
        $draft = $this->app->manifests->draft();
        unset($draft->entries['media/' . self::B]);
        $this->app->manifests->saveDraft($draft);
        $lines = [];

        self::assertSame(['removed' => 4, 'kept' => 1, 'folders' => 3], $push->removeLocal(static function (string $l) use (&$lines): void {
            $lines[] = $l;
        }));
        self::assertContains('Kept media/m_bbbbbbbbbbbb/report.pdf: not in the bucket (media removed from the draft)', $lines);
    }

    public function test_remove_local_refuses_with_driver_local(): void
    {
        $push = $this->boot('local')->mediaPush();
        $push->push();
        $requests = $this->bucket->requests;
        try {
            $push->removeLocal();
            self::fail('removeLocal ran with driver local');
        } catch (\RuntimeException $e) {
            self::assertSame(MediaPush::REMOVE_NEEDS_S3, $e->getMessage());
        }
        self::assertSame($requests, $this->bucket->requests);
        self::assertFileExists($this->local('media/m_aaaaaaaaaaaa/original.jpg'));
    }

    public function test_remove_local_never_touches_staging_links_or_other_folders(): void
    {
        $outside = $this->site->root() . '/outside';
        mkdir($outside);
        file_put_contents("$outside/secret.txt", 'secret');
        file_put_contents("$outside/report.pdf", 'pdf-bytes');   // same name and size as an object
        $push = $this->app->mediaPush();
        $push->push();
        $staged = [
            $this->write('media/.staging/m_eeeeeeeeeeee/half.jpg', 'h'),
            $this->write('files/.staging/m_eeeeeeeeeeee/half.ifc', 'h'),
            $this->write('media/.htaccess', 'Options -Indexes'),
            $this->write('files/.htaccess', 'Require all denied'),
            $this->write('media/other/stray.jpg', 's'),
            $this->write('media/m_cccccccccccc/.hidden', 'x'),
        ];
        symlink("$outside/secret.txt", $this->local('media/m_aaaaaaaaaaaa/link.jpg'));
        symlink($outside, $this->local('media/m_ffffffffffff'));   // no entry, and a link
        symlink($outside, $this->local('media/m_bbbbbbbbbbbb/sub'));

        $result = $push->removeLocal();

        self::assertSame(['removed' => 5, 'kept' => 0, 'folders' => 1], $result);   // only m_dddddddddddd is left empty
        foreach ($staged as $path) {
            self::assertFileExists($path);
        }
        self::assertTrue(is_link($this->local('media/m_aaaaaaaaaaaa/link.jpg')));
        self::assertTrue(is_link($this->local('media/m_ffffffffffff')));
        self::assertTrue(is_link($this->local('media/m_bbbbbbbbbbbb/sub')));
        self::assertFileExists("$outside/secret.txt");
        self::assertFileExists("$outside/report.pdf");
        self::assertFileDoesNotExist($this->local('media/m_bbbbbbbbbbbb/report.pdf'));
    }

    public function test_a_file_uploaded_between_the_pushes_arrives_with_the_second(): void
    {
        $this->boot('local')->mediaPush()->push();
        // Uploaded locally before the switch to driver: s3.
        $this->write('media/m_eeeeeeeeeeee/late.jpg', 'late');
        $this->site->addMedia($this->app->manifests, 'm_eeeeeeeeeeee');

        $push = $this->boot('s3')->mediaPush();
        self::assertSame(['uploaded' => 1, 'skipped' => 5, 'failed' => []], $push->push());
        self::assertSame('late', $this->bucket->objects['media/m_eeeeeeeeeeee/late.jpg']['body']);
        self::assertSame(['removed' => 6, 'kept' => 0, 'folders' => 5], $push->removeLocal());
    }

    public function test_push_and_restore_follow_the_tier(): void
    {
        $private = new FakeBucket('media-private');
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLEACCESS1', 'secretExampleKey0123456789', privateBucket: 'media-private');
        $push = $this->site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $this->bucket, $private)->mediaPush();

        self::assertSame(['uploaded' => 5, 'skipped' => 0, 'failed' => []], $push->push());
        self::assertSame(array_values(array_filter(self::ALL, static fn (string $k): bool => str_starts_with($k, 'media/'))), $this->keys());
        self::assertSame(['files/m_dddddddddddd/model.ifc'], array_keys($private->objects));
        self::assertSame('attachment; filename="model.ifc"', $private->objects['files/m_dddddddddddd/model.ifc']['disposition']);
        self::assertSame(['uploaded' => 0, 'skipped' => 5, 'failed' => []], $push->push());
        self::assertSame(['removed' => 5, 'kept' => 0, 'folders' => 4], $push->removeLocal());
    }
}
