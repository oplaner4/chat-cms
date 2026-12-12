<?php

declare(strict_types=1);

namespace ChatCms\Ops\Export;

/**
 * What SiteRestorer::restore() did: whether the site's own data/users.json was kept (it always is when the site has
 * one: a backup must not let back in people removed since; on a fresh site the backup's copy is used), and whether
 * the backup was made with the media in an S3 bucket (its manifest says media_store 's3': it holds no media).
 */
final readonly class RestoreResult
{
    public function __construct(public bool $usersKept, public bool $mediaInBucket)
    {
    }
}
