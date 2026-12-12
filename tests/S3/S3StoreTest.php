<?php

declare(strict_types=1);

namespace ChatCms\Tests\S3;

use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\S3Store;
use ChatCms\Tests\Integration\Media\S3StoreTest as FakeBucketS3StoreTest;

/**
 * S3Store's tests against a real S3 server (see AsyncAwsBucketTest for the environment), every key under a random
 * `t-<hex>/` root removed after each test, in the private bucket too (CHATCMS_S3_PRIVATE_BUCKET). The tests that need
 * FakeBucket (failures, headers, object times) skip; the direct-upload tests below take their place.
 */
final class S3StoreTest extends FakeBucketS3StoreTest
{
    protected function setUp(): void
    {
        if ((string) getenv('CHATCMS_S3_ENDPOINT') === '') {
            self::markTestSkipped('CHATCMS_S3_ENDPOINT is not set (run scripts/test-s3)');
        }
        $this->root = 't-' . bin2hex(random_bytes(6)) . '/';
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            foreach (array_filter([$this->bucket, $this->privateBucket()]) as $b) {
                $keys = [];
                foreach ($b->list($this->root) as $info) {
                    $keys[] = $info->key;
                }
                $b->delete($keys);
            }
            parent::tearDown();
        }
    }

    protected function bucket(): Bucket
    {
        return new AsyncAwsBucket(AsyncAwsBucketTest::config());
    }

    private function privateBucket(): ?Bucket
    {
        $name = (string) getenv('CHATCMS_S3_PRIVATE_BUCKET');
        return $name === '' ? null : new AsyncAwsBucket(AsyncAwsBucketTest::config(), bucket: $name);
    }

    /** A PUT through the signed link, as the browser sends it; returns the status. */
    private static function putSigned(string $url, string $bytes): int
    {
        $ch = curl_init($url);
        self::assertNotFalse($ch);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Expect:'],
            CURLOPT_POSTFIELDS => $bytes,
        ]);
        self::assertIsString(curl_exec($ch), curl_error($ch));
        return curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    public function test_incoming_after_a_signed_put_takes_the_md5_from_the_etag(): void
    {
        $store = $this->store();
        $key = $store->incomingKey('u1');
        $bytes = random_bytes(4096);
        self::assertSame(200, self::putSigned($store->signedPut($key, 4096, 900), $bytes));

        $in = $store->incoming($key, 'a.bin', 4096);

        self::assertSame([md5($bytes), null], [$in->md5(), $in->sha256()]);
        self::assertTrue($in->bytes() === $bytes, 'the incoming bytes differ');
        self::assertSame([], $store->stored());
    }

    public function test_keep_within_the_bucket(): void
    {
        $store = $this->store();
        $key = $store->incomingKey('u1');
        $this->bucket->put($key, '%PDF-1.4 body', 'application/octet-stream');
        $in = $store->incoming($key, 'report.pdf', 13);

        $store->sink('m_aaaaaaaaaaaa', MediaTier::Public, $in)->keep('report.pdf');
        $store->sink('m_bbbbbbbbbbbb', MediaTier::Private, $in)->keep('model.ifc');
        $store->dropIncoming($key);

        self::assertSame('%PDF-1.4 body', $this->storedBody(MediaTier::Public, 'm_aaaaaaaaaaaa', 'report.pdf'));
        self::assertSame('%PDF-1.4 body', $this->storedBody(MediaTier::Private, 'm_bbbbbbbbbbbb', 'model.ifc'));
        self::assertNull($this->bucket->head($key));
    }

    public function test_keep_across_buckets(): void
    {
        $private = $this->privateBucket();
        if ($private === null) {
            self::markTestSkipped('no private bucket (CHATCMS_S3_PRIVATE_BUCKET)');
        }
        $store = new S3Store($this->bucket, $this->root, $private);
        $key = $store->incomingKey('u1');
        $bytes = random_bytes(5000);
        self::assertSame(200, self::putSigned($store->signedPut($key, 5000, 900), $bytes));
        self::assertNotNull($private->head($key), 'incoming/ is in the private bucket');

        $in = $store->incoming($key, 'a.pdf', 5000);
        $store->sink('m_aaaaaaaaaaaa', MediaTier::Public, $in)->keep('a.pdf');
        $store->sink('m_bbbbbbbbbbbb', MediaTier::Private, $in)->keep('model.ifc');

        self::assertSame(5000, $this->bucket->head($this->root . 'media/m_aaaaaaaaaaaa/a.pdf')?->size);
        self::assertSame(5000, $private->head($this->root . 'files/m_bbbbbbbbbbbb/model.ifc')?->size);
        self::assertSame(MediaTier::Public, $store->tierOf('m_aaaaaaaaaaaa'));
        self::assertSame(MediaTier::Private, $store->tierOf('m_bbbbbbbbbbbb'));
        $store->probe();
    }

    public function test_sweep_incoming(): void
    {
        $store = $this->store();
        $this->bucket->put($store->incomingKey('u1'), 'a', 'application/octet-stream');
        $this->bucket->put($store->incomingKey('u2'), 'b', 'application/octet-stream');
        $store->put('m_aaaaaaaaaaaa', MediaTier::Public, $this->staged());

        self::assertSame(0, $store->sweepIncoming(time() - 3600));
        self::assertSame(2, $store->sweepIncoming(time() + 3600));
        self::assertSame([], iterator_to_array($this->bucket->list($this->root . 'incoming/'), false));
        self::assertSame(MediaTier::Public, $store->tierOf('m_aaaaaaaaaaaa'));
    }
}
