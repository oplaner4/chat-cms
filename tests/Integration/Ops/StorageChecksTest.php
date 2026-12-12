<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\S3\StorageError;
use ChatCms\Ops\Health\CheckResult;
use ChatCms\Ops\Health\StorageChecks;
use ChatCms\Store\EntryStore;
use ChatCms\Store\Manifest;
use ChatCms\Store\VersionMeta;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The checks of media.storage: the bucket, the media left on local disk, the media address of the live pages. */
final class StorageChecksTest extends TestCase
{
    private const string ACCESS = 'AKIAEXAMPLEACCESS1';
    private const string SECRET = 'secretExampleKey0123456789';
    private const string CDN = 'https://cdn.example.net/site-a';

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

    private function boot(string $driver = 's3', ?string $publicUrl = null): App
    {
        $storage = new StorageConfig($driver, 'https://s3.example.com', 'eu-central-1', 'media-bucket', self::ACCESS, self::SECRET, $publicUrl);
        return $this->site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $this->bucket);
    }

    /** @return array<string, CheckResult> */
    private function checks(App $app): array
    {
        self::assertNotNull($app->s3);
        $out = [];
        foreach ((new StorageChecks($app->config, $app->s3, $app->paths, $app->manifests))->run() as $r) {
            $out[$r->id] = $r;
        }
        return $out;
    }

    /** Writes a file under public_html/ (media/…) or data/ (files/…). */
    private function write(string $rel, string $body): void
    {
        $p = $this->site->paths;
        $path = str_starts_with($rel, 'files/') ? $p->files() . substr($rel, 5) : $p->media() . substr($rel, 5);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $body);
    }

    private function live(App $app, string $mediaBase): void
    {
        $m = new Manifest();
        $m->id = 'r_0001';
        $m->mediaBase = $mediaBase;
        $app->manifests->saveRelease($m);
        $app->manifests->setCurrentId('r_0001');
    }

    public function test_s3_bucket_ok(): void
    {
        $r = $this->checks($this->boot());
        self::assertSame(['s3_bucket', 'media_leftover', 'media_base'], array_keys($r));
        self::assertSame('ok', $r['s3_bucket']->status);
        self::assertSame('The bucket can be written, read and deleted from', $r['s3_bucket']->message);
        self::assertSame([], $this->bucket->objects, 'the probe object is gone');
    }

    /** @return array<string, array{string, string}> */
    public static function codes(): array
    {
        return [
            'AccessDenied' => ['AccessDenied', 'the keys may not write to this bucket'],
            'NoSuchBucket' => ['NoSuchBucket', 'the bucket does not exist: check bucket, endpoint and region'],
            'SignatureDoesNotMatch' => ['SignatureDoesNotMatch', 'the access key or the secret key is wrong'],
            'InvalidAccessKeyId' => ['InvalidAccessKeyId', 'the access key or the secret key is wrong'],
            'network' => ['network', 'the endpoint does not answer'],
            'other' => ['http_503', 'http_503'],
        ];
    }

    #[DataProvider('codes')]
    public function test_s3_bucket_fail_names_the_code_and_no_key(string $code, string $message): void
    {
        $this->bucket->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError($code) : null;
        $r = $this->checks($this->boot())['s3_bucket'];
        self::assertSame('fail', $r->status);
        self::assertStringContainsString($message, $r->message);
        self::assertStringContainsString($code, $r->message);
        self::assertStringNotContainsString(self::ACCESS, $r->message);
        self::assertStringNotContainsString(self::SECRET, $r->message);
    }

    public function test_media_leftover_ok_without_a_request(): void
    {
        $app = $this->boot();
        // Dot folders and files of the media folder are no media.
        $this->write('media/.staging/x.jpg', 'x');
        $r = $this->checks($app);
        self::assertSame('ok', $r['media_leftover']->status);
        self::assertSame('No media are left on local disk', $r['media_leftover']->message);
        self::assertSame(3, $this->bucket->requests, 'only the probe: put, head and delete');
    }

    public function test_media_leftover_warns(): void
    {
        $app = $this->boot();
        $this->write('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes');
        $this->write('media/m_aaaaaaaaaaaa/480.webp', 'webp');
        $this->write('files/m_dddddddddddd/model.ifc', 'ifc-bytes');
        $this->bucket->put('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes', 'image/jpeg');
        $this->bucket->put('media/m_aaaaaaaaaaaa/480.webp', 'other size', 'image/webp');
        $r = $this->checks($app)['media_leftover'];
        self::assertSame('warn', $r->status);
        self::assertSame('2 local media files are not in the bucket; run cms media push', $r->message);
    }

    public function test_media_leftover_notes_copies(): void
    {
        $app = $this->boot();
        $this->write('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes');
        $this->write('files/m_dddddddddddd/model.ifc', 'ifc-bytes');
        $this->write('media/m_aaaaaaaaaaaa/.htaccess', 'deny');
        $this->bucket->put('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes', 'image/jpeg');
        $this->bucket->put('files/m_dddddddddddd/model.ifc', 'ifc-bytes', 'application/octet-stream');
        $r = $this->checks($app)['media_leftover'];
        self::assertSame('ok', $r->status);
        self::assertSame('2 local media files are also in the bucket; run cms media push --remove-local when ready', $r->message);
    }

    public function test_media_leftover_counts_one_file_in_the_singular(): void
    {
        $app = $this->boot();
        $this->write('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes');
        $r = $this->checks($app)['media_leftover'];
        self::assertSame('warn', $r->status);
        self::assertSame('1 local media file is not in the bucket; run cms media push', $r->message);

        $this->bucket->put('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes', 'image/jpeg');
        $r = $this->checks($app)['media_leftover'];
        self::assertSame('ok', $r->status);
        self::assertSame('1 local media file is also in the bucket; run cms media push --remove-local when ready', $r->message);
    }

    public function test_media_leftover_not_checked_when_the_bucket_cannot_be_listed(): void
    {
        $app = $this->boot();
        $this->write('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes');
        $this->bucket->failOn = static fn (string $method): ?StorageError => $method === 'list' ? new StorageError('AccessDenied') : null;
        $r = $this->checks($app)['media_leftover'];
        self::assertSame('warn', $r->status);
        self::assertSame('Not checked: the bucket cannot be listed (AccessDenied)', $r->message);
    }

    public function test_any_other_error_is_reported_not_thrown(): void
    {
        $app = $this->boot();
        $this->write('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes');
        $root = $this->site->root();
        $this->bucket->failOn = static fn (): never => throw new \RuntimeException("Cannot read $root/secret.txt");
        $r = $this->checks($app);
        self::assertSame('fail', $r['s3_bucket']->status);
        self::assertSame('The bucket cannot be used (error)', $r['s3_bucket']->message);
        self::assertSame('warn', $r['media_leftover']->status);
        self::assertSame('Not checked: the bucket cannot be listed (error)', $r['media_leftover']->message);
        self::assertSame('ok', $r['media_base']->status);
    }

    public function test_media_leftover_only_with_the_s3_driver(): void
    {
        $app = $this->boot('local');
        $this->write('media/m_aaaaaaaaaaaa/original.jpg', 'jpeg-bytes');
        $r = $this->checks($app);
        self::assertSame(['s3_bucket', 'media_base'], array_keys($r));
    }

    public function test_media_base_warns_after_a_change(): void
    {
        $app = $this->boot('s3', self::CDN);
        $this->live($app, '');
        $r = $this->checks($app)['media_base'];
        self::assertSame('warn', $r->status);
        self::assertSame('The live pages were rendered for another media address; run cms render', $r->message);
    }

    public function test_media_base_ok(): void
    {
        $app = $this->boot('s3', self::CDN);
        $this->live($app, self::CDN);
        self::assertSame('ok', $this->checks($app)['media_base']->status);
        // No live release yet: nothing rendered for any address.
        $app = $this->boot('s3', self::CDN);
        @unlink($this->site->paths->releases() . '/current.json');
        self::assertSame('ok', $this->checks($app)['media_base']->status);
    }

    public function test_public_media_probe_takes_the_newest_public_file(): void
    {
        $app = $this->boot('s3', self::CDN);
        self::assertNull(($app->publicMediaProbe())());
        $add = function (string $id, array $data, int $at) use ($app): void {
            $v = (new EntryStore($this->site->paths))->append('media', $id, $data + ['mime' => 'image/png', 'bytes' => 1, 'alt' => ''], new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
            $d = $app->manifests->draft();
            $d->entries["media/$id"] = $v;
            $d->changedAt["media/$id"] = $at;
            $app->manifests->saveDraft($d);
        };
        $add('m_aaaaaaaaaaaa', ['file' => 'm_aaaaaaaaaaaa/old.png'], 1);
        $add('m_bbbbbbbbbbbb', ['file' => 'm_bbbbbbbbbbbb/new.png'], 2);
        $add('m_cccccccccccc', ['file' => 'm_cccccccccccc/model.ifc', 'store' => 'private', 'mime' => 'application/octet-stream'], 3);
        self::assertSame(['url' => self::CDN . '/media/m_bbbbbbbbbbbb/new.png', 'mime' => 'image/png'], ($app->publicMediaProbe())());
    }
    public function test_s3_bucket_covers_the_private_bucket(): void
    {
        $private = new FakeBucket('private-bucket');
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', self::ACCESS, self::SECRET, self::CDN, access: 'direct', privateBucket: 'private-bucket');
        $app = $this->site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $this->bucket, $private);
        $r = $this->checks($app)['s3_bucket'];
        self::assertSame('ok', $r->status, $r->message);
        self::assertSame([], $private->objects, 'the probe object is gone from the private bucket too');

        $private->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('AccessDenied') : null;
        $r = $this->checks($app)['s3_bucket'];
        self::assertSame('fail', $r->status);
        self::assertSame('The private bucket cannot be used (AccessDenied): the keys may not write to this bucket', $r->message);
        self::assertSame([], $private->objects);
        self::assertSame([], $this->bucket->objects);

        // The main bucket keeps its own wording.
        $private->failOn = null;
        $this->bucket->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('NoSuchBucket') : null;
        $r = $this->checks($app)['s3_bucket'];
        self::assertSame('The bucket cannot be used (NoSuchBucket): the bucket does not exist: check bucket, endpoint and region', $r->message);
    }
    public function test_incoming_probe_is_written_and_always_deleted(): void
    {
        $private = new FakeBucket('private-bucket');
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', self::ACCESS, self::SECRET, self::CDN, 'site-a/', access: 'direct', privateBucket: 'private-bucket');
        $app = $this->site->boot(new Config('https://example.com', false, 20, [], storage: $storage), $this->bucket, $private);
        $seen = null;
        $result = ($app->incomingProbe())(function (string $path) use ($private, &$seen): int {
            $seen = $path;
            self::assertSame(['site-a/' . $path], array_keys($private->objects), 'in the incoming bucket, under the prefix');
            self::assertSame('text/plain', $private->objects['site-a/' . $path]['contentType']);
            return 403;
        });
        self::assertSame(403, $result);
        self::assertMatchesRegularExpression('#^incoming/\.probe-[0-9a-f]{16}$#D', (string) $seen);
        self::assertSame([], $private->objects);
        self::assertSame([], $this->bucket->objects);
        self::assertSame([], $app->media->list(10, 0), 'never media');

        // A check that throws still deletes the probe.
        try {
            ($app->incomingProbe())(static fn (): never => throw new \RuntimeException('boom'));
            self::fail('the error is passed on');
        } catch (\RuntimeException) {
        }
        self::assertSame([], $private->objects);

        // Not writable: the code, and the attempted object is deleted too.
        $private->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('AccessDenied') : null;
        self::assertSame('AccessDenied', ($app->incomingProbe())(static fn (): int => 200));
        $private->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('network') : null;
        self::assertSame('network', ($app->incomingProbe())(static fn (): int => 200));
        self::assertSame([], $private->objects);
    }

    public function test_listed_download_probe(): void
    {
        $app = $this->boot('s3', self::CDN);
        self::assertNull(($app->listedDownloadProbe())());
        $v = (new EntryStore($this->site->paths))->append('media', 'm_cccccccccccc', ['file' => 'm_cccccccccccc/model.ifc', 'store' => 'private', 'mime' => 'application/octet-stream', 'bytes' => 1, 'alt' => ''], new VersionMeta('t', 't', '2026-12-03T10:00:00Z', 'test'));
        $d = $app->manifests->draft();
        $d->entries['media/m_cccccccccccc'] = $v;
        $app->manifests->saveDraft($d);
        self::assertSame('files/m_cccccccccccc/model.ifc', ($app->listedDownloadProbe())());
    }
}
