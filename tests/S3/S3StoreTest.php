<?php

declare(strict_types=1);

namespace ChatCms\Tests\S3;

use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\Bucket;
use ChatCms\Tests\Integration\Media\S3StoreTest as FakeBucketS3StoreTest;

/**
 * S3Store's tests against a real S3 server (see AsyncAwsBucketTest for the environment), every key under a random
 * `t-<hex>/` root removed after each test. The tests that need FakeBucket (failures, headers, object times) skip.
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
            $keys = [];
            foreach ($this->bucket->list($this->root) as $info) {
                $keys[] = $info->key;
            }
            $this->bucket->delete($keys);
            parent::tearDown();
        }
    }

    protected function bucket(): Bucket
    {
        return new AsyncAwsBucket(AsyncAwsBucketTest::config());
    }
}
