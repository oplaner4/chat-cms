<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use ChatCms\Tests\Support\FakeBucket;

/**
 * S3Store on the MediaStore contract, against an in-memory bucket. tests/S3/S3StoreTest runs the same tests against a
 * real S3 server, under a random key root; the tests that need FakeBucket (failures, headers, object times) skip there.
 * The contract's tests about folders (a stray file at an id, links and staging folders, a file in the way of a put)
 * have their S3 form here.
 */
class S3StoreTest extends LocalStoreTest
{
    protected Bucket $bucket;
    /** Where this test's keys live in the bucket. */
    protected string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bucket = $this->bucket();
    }

    protected function bucket(): Bucket
    {
        return new FakeBucket();
    }

    protected function store(string $prefix = ''): S3Store
    {
        return new S3Store($this->bucket, $this->root . $prefix);
    }

    protected function storedBody(MediaTier $tier, string $id, string $name): ?string
    {
        $fetched = $this->bucket->get($this->root . ($tier === MediaTier::Private ? 'files' : 'media') . "/$id/$name");
        if ($fetched->status !== 200) {
            return null;
        }
        $body = '';
        foreach ($fetched->chunks as $chunk) {
            $body .= $chunk;
        }
        return $body;
    }

    protected function keepsStaging(): bool
    {
        return true;
    }

    /** @param array<string, string> $files name => content */
    protected function stagedWith(array $files, MediaTier $tier = MediaTier::Public): string
    {
        $dir = $this->staged($tier);
        unlink("$dir/a.txt");
        foreach ($files as $name => $body) {
            file_put_contents("$dir/$name", $body);
        }
        return $dir;
    }

    private function fake(): FakeBucket
    {
        if (!$this->bucket instanceof FakeBucket) {
            self::markTestSkipped('needs the in-memory bucket');
        }
        return $this->bucket;
    }

    /** Writes an object that S3Store did not, at $key under the test's root. */
    private function seed(string $key): void
    {
        $this->bucket->put($this->root . $key, 'x', 'text/plain');
    }

    /** @return list<string> every key under the test's root, without the root */
    private function keys(): array
    {
        $out = [];
        foreach ($this->bucket->list($this->root) as $info) {
            $out[] = substr($info->key, strlen($this->root));
        }
        sort($out);
        return $out;
    }

    /** S3 form: a put hands its progress hook to the bucket (FakeBucket calls it once a file); the sweep interval is test_sweeps_once_a_day. */
    public function test_put_reports_nothing_for_local_and_sweeps_every_run(): void
    {
        $this->fake();
        $calls = 0;
        $this->store()->put('m_abababababab', MediaTier::Public, $this->stagedWith(['a.jpg' => '1', 'b.webp' => '2']), function () use (&$calls): void {
            $calls++;
        });
        self::assertSame(2, $calls);
    }

    /** S3 form: there are no folders; a stray key at the id, or at a longer name starting with it, is not the id's. */
    public function test_exists_for_a_stray_file_at_an_id(): void
    {
        $this->seed('media/m_dddddddddddd');
        $this->seed('media/m_dddddddddddd0/x.jpg');
        $this->seed('files/m_dddddddddddd.bak');
        self::assertFalse($this->store()->exists('m_dddddddddddd'));
        self::assertNull($this->store()->tierOf('m_dddddddddddd'));
    }

    /** S3 form: no links; keys that are not `<tier>/<media id>/<name>` (staging, other names) are left out. */
    public function test_stored_lists_ids_of_both_tiers_with_times_and_skips_staging_and_links(): void
    {
        $store = $this->store();
        $store->put('m_222222222222', MediaTier::Public, $this->staged());
        $store->put('m_333333333333', MediaTier::Private, $this->staged(MediaTier::Private));
        $this->seed('media/.staging/abc/a.txt');
        $this->seed('media/not-an-id/a.txt');
        $this->seed('files/m_444444444444');
        $this->seed('media/m_555555555555/deeper/a.txt');

        $stored = $store->stored();
        ksort($stored);
        self::assertSame(['m_222222222222', 'm_333333333333'], array_keys($stored));
        self::assertEqualsWithDelta(time(), $stored['m_222222222222'], 5);
        self::assertEqualsWithDelta(time(), $stored['m_333333333333'], 5);
    }

    /** S3 form: the bucket refuses the put. */
    public function test_put_failure_leaves_nothing(): void
    {
        $this->fake()->failOn = static fn (string $method): ?StorageError => $method === 'put' ? new StorageError('AccessDenied') : null;
        $staging = $this->staged();
        try {
            $this->store()->put('m_555555555555', MediaTier::Public, $staging);
            self::fail('Expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame('AccessDenied', $e->s3Code);
        }
        self::assertFileExists("$staging/a.txt");
        self::assertSame([], $this->keys());
    }

    public function test_objects_carry_their_headers(): void
    {
        $bucket = $this->fake();
        $store = $this->store();
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->stagedWith(['original.jpg' => 'j', '800.webp' => 'w']));
        $store->put('m_bbbbbbbbbbbb', MediaTier::Public, $this->stagedWith(['report.pdf' => 'p']));
        $store->put('m_cccccccccccc', MediaTier::Private, $this->stagedWith(['model.ifc' => 'i'], MediaTier::Private));

        $headers = array_map(static fn (array $o): array => [$o['contentType'], $o['disposition']], $bucket->objects);
        ksort($headers);
        self::assertSame([
            'files/m_cccccccccccc/model.ifc' => ['application/octet-stream', 'attachment; filename="model.ifc"'],
            'media/m_aaaaaaaaaaaa/800.webp' => ['image/webp', null],
            'media/m_aaaaaaaaaaaa/original.jpg' => ['image/jpeg', null],
            'media/m_bbbbbbbbbbbb/report.pdf' => ['application/pdf', 'attachment'],
        ], $headers);
    }

    /** Defence in depth: the library only stores slug names here (DownloadExtensions::servableName). */
    public function test_a_private_name_is_quoted_safely(): void
    {
        $bucket = $this->fake();
        $path = $this->stagedWith(['x.ifc' => 'i'], MediaTier::Private) . '/x.ifc';
        $this->store()->putFile(MediaTier::Private, 'm_cccccccccccc', "a\"b\\c\r\nd.ifc", $path);
        self::assertSame('attachment; filename="a\"b\\\\c__d.ifc"', $bucket->objects["files/m_cccccccccccc/a\"b\\c\r\nd.ifc"]['disposition']);
    }

    public function test_keys_use_the_prefix(): void
    {
        $store = $this->store('site-a/');
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->stagedWith(['original.jpg' => 'j']));
        self::assertSame(['site-a/media/m_aaaaaaaaaaaa/original.jpg'], $this->keys());
        self::assertSame(MediaTier::Public, $store->tierOf('m_aaaaaaaaaaaa'));
        self::assertNull($this->store()->tierOf('m_aaaaaaaaaaaa'));
    }

    public function test_a_failing_put_leaves_no_object(): void
    {
        $puts = 0;
        $this->fake()->failOn = static function (string $method) use (&$puts): ?StorageError {
            return $method === 'put' && ++$puts === 3 ? new StorageError('InternalError') : null;
        };
        $staging = $this->stagedWith(['1.webp' => '1', '2.webp' => '2', '3.webp' => '3', 'original.jpg' => 'o']);
        try {
            $this->store()->put('m_aaaaaaaaaaaa', MediaTier::Public, $staging);
            self::fail('Expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame('InternalError', $e->s3Code);
        }
        self::assertSame([], $this->keys());
        self::assertFalse($this->store()->exists('m_aaaaaaaaaaaa'));
        self::assertSame(['1.webp', '2.webp', '3.webp', 'original.jpg'], array_values(array_diff(scandir($staging) ?: [], ['.', '..'])));
    }

    public function test_a_failing_cleanup_keeps_the_put_error(): void
    {
        $error = new StorageError('InternalError');
        $puts = 0;
        $this->fake()->failOn = static function (string $method) use ($error, &$puts): ?StorageError {
            return match ($method) {
                'put' => ++$puts === 2 ? $error : null,
                'delete' => throw new \RuntimeException('the delete failed too'),   // not even a StorageError
                default => null,
            };
        };
        try {
            $this->store()->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->stagedWith(['1.webp' => '1', '2.webp' => '2', '3.webp' => '3']));
            self::fail('Expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame($error, $e);
        }
    }

    public function test_put_skips_dot_files_and_folders(): void
    {
        $staging = $this->stagedWith(['original.jpg' => 'o', '.incoming' => 'raw']);
        mkdir("$staging/sub");
        file_put_contents("$staging/sub/x.jpg", 'x');
        $this->store()->put('m_aaaaaaaaaaaa', MediaTier::Public, $staging);
        self::assertSame(['media/m_aaaaaaaaaaaa/original.jpg'], $this->keys());
    }

    public function test_foreign_keys_are_not_media(): void
    {
        $this->seed('media/.probe-abc');
        $this->seed('media/notes/readme.txt');
        $this->seed('other-site/media/m_000000000009/x.jpg');
        self::assertSame([], $this->store()->stored());
        self::assertFalse($this->store()->exists('m_000000000009'));

        $site = $this->store('site-a/');
        $site->put('m_000000000001', MediaTier::Public, $this->stagedWith(['original.jpg' => 'o', '800.webp' => 'w']));
        $this->seed('media/m_000000000002/x.jpg');         // under media/, outside the prefix
        $this->seed('media/m_000000000001/x.jpg');         // the same id, outside the prefix
        $this->seed('site-a/media/m_0000000000012/x.jpg'); // a longer name starting with the id
        self::assertSame(['m_000000000001'], array_keys($site->stored()));
        self::assertFalse($site->exists('m_000000000002'));

        $site->remove('m_000000000001');
        self::assertSame([
            'media/.probe-abc',
            'media/m_000000000001/x.jpg',
            'media/m_000000000002/x.jpg',
            'media/notes/readme.txt',
            'other-site/media/m_000000000009/x.jpg',
            'site-a/media/m_0000000000012/x.jpg',
        ], $this->keys());
    }

    public function test_remove_throws_when_an_object_remains(): void
    {
        $bucket = $this->fake();
        $this->store()->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->staged());
        $deleted = false;
        // An object written again between the delete and the second listing.
        $bucket->failOn = static function (string $method) use ($bucket, &$deleted): ?StorageError {
            if ($method === 'delete') {
                $deleted = true;
            } elseif ($method === 'list' && $deleted) {
                $bucket->objects['media/m_aaaaaaaaaaaa/late.jpg'] = ['body' => 'l', 'contentType' => 'image/jpeg', 'disposition' => null, 'cacheControl' => Bucket::CACHE_CONTROL, 'modified' => time()];
            }
            return null;
        };
        $this->expectExceptionObject(new \RuntimeException('Cannot remove the media objects of m_aaaaaaaaaaaa'));
        $this->store()->remove('m_aaaaaaaaaaaa');
    }

    public function test_stored_takes_the_newest_object_time(): void
    {
        $bucket = $this->fake();
        $store = $this->store();
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->stagedWith(['original.jpg' => 'o', '800.webp' => 'w']));
        $store->put('m_bbbbbbbbbbbb', MediaTier::Private, $this->stagedWith(['model.ifc' => 'i'], MediaTier::Private));
        $bucket->objects['media/m_aaaaaaaaaaaa/original.jpg']['modified'] = 1_700_000_500;
        $bucket->objects['media/m_aaaaaaaaaaaa/800.webp']['modified'] = 1_700_000_000;
        $bucket->objects['files/m_bbbbbbbbbbbb/model.ifc']['modified'] = 1_600_000_000;
        $before = $bucket->requests;

        $stored = $store->stored();
        ksort($stored);
        self::assertSame(['m_aaaaaaaaaaaa' => 1_700_000_500, 'm_bbbbbbbbbbbb' => 1_600_000_000], $stored);
        self::assertSame(2, $bucket->requests - $before, 'one listing of each tier');
    }

    public function test_sweeps_once_a_day(): void
    {
        self::assertSame(86400, $this->store()->sweepEvery());
    }

    public function test_sizes_lists_both_tiers(): void
    {
        $store = $this->store();
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->stagedWith(['original.jpg' => 'ooo', '800.webp' => 'ww']));
        $store->put('m_bbbbbbbbbbbb', MediaTier::Private, $this->stagedWith(['model.ifc' => 'iiiii'], MediaTier::Private));
        $this->seed('media/.probe-abc');
        $sizes = $store->sizes();
        ksort($sizes);
        self::assertSame([
            'files/m_bbbbbbbbbbbb/model.ifc' => 5,
            'media/m_aaaaaaaaaaaa/800.webp' => 2,
            'media/m_aaaaaaaaaaaa/original.jpg' => 3,
        ], $sizes);
    }

    public function test_size_and_fetch_of_a_file(): void
    {
        $store = $this->store('site-a/');
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->stagedWith(['original.jpg' => 'abc']));
        self::assertSame(3, $store->sizeOf(MediaTier::Public, 'm_aaaaaaaaaaaa', 'original.jpg'));
        self::assertNull($store->sizeOf(MediaTier::Private, 'm_aaaaaaaaaaaa', 'original.jpg'));
        self::assertNull($store->sizeOf(MediaTier::Public, 'm_aaaaaaaaaaaa', 'other.jpg'));

        $fetched = $store->fetch(MediaTier::Public, 'm_aaaaaaaaaaaa', 'original.jpg', 'bytes=1-1');
        self::assertSame(206, $fetched->status);
        self::assertSame(['b'], [...$fetched->chunks]);
        self::assertSame(304, $store->fetch(MediaTier::Public, 'm_aaaaaaaaaaaa', 'original.jpg', ifNoneMatch: $fetched->etag)->status);
        self::assertSame(404, $store->fetch(MediaTier::Private, 'm_aaaaaaaaaaaa', 'original.jpg')->status);
    }

    public function test_put_file_writes_one_object(): void
    {
        $path = $this->stagedWith(['report.pdf' => 'pdf']) . '/report.pdf';
        $this->store()->putFile(MediaTier::Public, 'm_aaaaaaaaaaaa', 'report.pdf', $path);
        self::assertSame('pdf', $this->storedBody(MediaTier::Public, 'm_aaaaaaaaaaaa', 'report.pdf'));
    }

    public function test_probe_leaves_nothing(): void
    {
        $this->store('site-a/')->probe();
        self::assertSame([], $this->keys());
    }

    public function test_probe_throws_the_bucket_error_and_leaves_nothing(): void
    {
        $bucket = $this->fake();
        $error = new StorageError('AccessDenied');
        $probed = [];
        $bucket->failOn = static function (string $method, string $key) use ($error, &$probed): ?StorageError {
            $probed[] = $key;
            return $method === 'head' ? $error : null;
        };
        try {
            $this->store('site-a/')->probe();
            self::fail('Expected a StorageError');
        } catch (StorageError $e) {
            self::assertSame($error, $e);
        }
        self::assertSame([], $bucket->objects);
        self::assertMatchesRegularExpression('#^site-a/media/\.probe-[0-9a-f]{16}$#D', $probed[0]);
    }
}
