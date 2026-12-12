<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Media\BothStores;
use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use ChatCms\Tests\Support\FakeBucket;
use PHPUnit\Framework\TestCase;

final class BothStoresTest extends TestCase
{
    private const string ID = 'm_0123456789ab';

    private FakeBucket $mainBucket;
    private FakeBucket $otherBucket;
    private string $staging;

    protected function setUp(): void
    {
        $this->mainBucket = new FakeBucket();
        $this->otherBucket = new FakeBucket();
        $this->staging = sys_get_temp_dir() . '/chatcms-both-' . bin2hex(random_bytes(6));
        mkdir($this->staging);
        file_put_contents("{$this->staging}/original.jpg", 'jpeg');
    }

    protected function tearDown(): void
    {
        @unlink("{$this->staging}/original.jpg");
        @rmdir($this->staging);
    }

    private function both(bool $readOther): BothStores
    {
        return new BothStores(new S3Store($this->mainBucket), new S3Store($this->otherBucket), $readOther);
    }

    public function test_put_goes_to_main_only(): void
    {
        $both = $this->both(true);
        $both->put(self::ID, MediaTier::Public, $this->staging);
        self::assertArrayHasKey('media/' . self::ID . '/original.jpg', $this->mainBucket->objects);
        self::assertSame([], $this->otherBucket->objects);
        self::assertSame([self::ID], array_keys($both->stored()));
        self::assertSame(86400, $both->sweepEvery());
        self::assertSame(0, $this->otherBucket->requests);
    }

    public function test_remove_clears_both(): void
    {
        (new S3Store($this->mainBucket))->put(self::ID, MediaTier::Public, $this->staging);
        (new S3Store($this->otherBucket))->put(self::ID, MediaTier::Public, $this->staging);
        $this->both(false)->remove(self::ID);
        self::assertSame([], $this->mainBucket->objects);
        self::assertSame([], $this->otherBucket->objects);
    }

    public function test_remove_tries_both_when_one_fails(): void
    {
        (new S3Store($this->mainBucket))->put(self::ID, MediaTier::Public, $this->staging);
        (new S3Store($this->otherBucket))->put(self::ID, MediaTier::Public, $this->staging);
        $this->mainBucket->failOn = static fn (string $method): ?StorageError => $method === 'delete' ? new StorageError('AccessDenied') : null;
        $thrown = null;
        try {
            $this->both(false)->remove(self::ID);
        } catch (StorageError $e) {
            $thrown = $e;
        }
        self::assertSame([], $this->otherBucket->objects, 'the other store is still emptied');
        self::assertNotNull($thrown);
        self::assertSame('AccessDenied', $thrown->s3Code);
    }

    public function test_reads_the_other_only_when_told(): void
    {
        (new S3Store($this->otherBucket))->put(self::ID, MediaTier::Private, $this->staging);
        $this->otherBucket->requests = 0;

        $reading = $this->both(true);
        self::assertTrue($reading->exists(self::ID));
        self::assertSame(MediaTier::Private, $reading->tierOf(self::ID));

        $this->otherBucket->requests = 0;
        $blind = $this->both(false);
        self::assertFalse($blind->exists(self::ID));
        self::assertNull($blind->tierOf(self::ID));
        self::assertSame(0, $this->otherBucket->requests);
    }

    public function test_remove_main_and_held_anywhere(): void
    {
        (new S3Store($this->mainBucket))->put(self::ID, MediaTier::Public, $this->staging);
        (new S3Store($this->otherBucket))->put(self::ID, MediaTier::Public, $this->staging);
        $blind = $this->both(false);
        $blind->removeMain(self::ID);
        self::assertSame([], $this->mainBucket->objects);
        self::assertNotSame([], $this->otherBucket->objects, 'the other store is not asked');
        self::assertFalse($blind->exists(self::ID));
        self::assertTrue($blind->heldAnywhere(self::ID), 'whatever readOther says');
    }
}
