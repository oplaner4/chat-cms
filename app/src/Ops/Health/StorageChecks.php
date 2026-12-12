<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

use ChatCms\Config;
use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use ChatCms\Ops\MediaPush;
use ChatCms\Paths;
use ChatCms\Store\ManifestStore;

/**
 * The checks of media.storage (only built when it is set): the bucket (and the private bucket) can be used, the
 * media left on local disk after a move to the bucket (driver 's3' only), and the media address the live pages were
 * rendered with. Messages name S3 error codes and counts, never a key, a secret or a filesystem path.
 */
final class StorageChecks
{
    private const array REASONS = [
        'AccessDenied' => 'the keys may not write to this bucket',
        'NoSuchBucket' => 'the bucket does not exist: check bucket, endpoint and region',
        'SignatureDoesNotMatch' => 'the access key or the secret key is wrong',
        'InvalidAccessKeyId' => 'the access key or the secret key is wrong',
        'network' => 'the endpoint does not answer',
    ];

    public function __construct(private Config $c, private S3Store $s3, private Paths $p, private ManifestStore $m)
    {
    }

    /** @return list<CheckResult> */
    public function run(): array
    {
        return [
            $this->bucket(),
            ...($this->c->storage?->isS3() === true ? [$this->leftover()] : []),
            $this->mediaBase(),
        ];
    }

    /** The bucket, then the private bucket when there is one; a failure says which. */
    private function bucket(): CheckResult
    {
        $buckets = ['The bucket' => MediaTier::Public] + ($this->c->storage?->privateBucket !== null ? ['The private bucket' => MediaTier::Private] : []);
        foreach ($buckets as $which => $tier) {
            try {
                $this->s3->probe($tier);
            } catch (\Throwable $e) {
                $code = self::code($e);
                $reason = isset(self::REASONS[$code]) ? ': ' . self::REASONS[$code] : '';
                return new CheckResult('s3_bucket', 'fail', "$which cannot be used ($code)$reason");
            }
        }
        return new CheckResult('s3_bucket', 'ok', count($buckets) > 1
            ? 'Both buckets can be written, read and deleted from'
            : 'The bucket can be written, read and deleted from');
    }

    /** One listing of the bucket, and only when a local media file is left (as cms media push compares them). */
    private function leftover(): CheckResult
    {
        $local = iterator_to_array(MediaPush::localFiles($this->p));
        if ($local === []) {
            return new CheckResult('media_leftover', 'ok', 'No media are left on local disk');
        }
        try {
            $there = $this->s3->sizes();
        } catch (\Throwable $e) {
            return new CheckResult('media_leftover', 'warn', 'Not checked: the bucket cannot be listed (' . self::code($e) . ')');
        }
        $missing = 0;
        foreach ($local as $key => $path) {
            if (($there[$key] ?? null) !== @filesize($path)) {
                $missing++;
            }
        }
        return $missing > 0
            ? new CheckResult('media_leftover', 'warn', self::files($missing) . ' not in the bucket; run cms media push')
            : new CheckResult('media_leftover', 'ok', self::files(count($local)) . ' also in the bucket; run cms media push --remove-local when ready');
    }

    /** "1 local media file is", "<n> local media files are". */
    private static function files(int $n): string
    {
        return $n === 1 ? '1 local media file is' : "$n local media files are";
    }

    /** The S3 code of a bucket error; "error" for anything else (its message may carry a path, so it is not shown). */
    private static function code(\Throwable $e): string
    {
        return $e instanceof StorageError ? $e->s3Code : 'error';
    }

    private function mediaBase(): CheckResult
    {
        $id = $this->m->currentId();
        $live = $id === null ? null : $this->m->release($id);
        if ($live === null) {
            return new CheckResult('media_base', 'ok', 'No release is live yet');
        }
        return $live->mediaBase !== $this->c->mediaBase()
            ? new CheckResult('media_base', 'warn', 'The live pages were rendered for another media address; run cms render')
            : new CheckResult('media_base', 'ok', 'The live pages use the configured media address');
    }
}
