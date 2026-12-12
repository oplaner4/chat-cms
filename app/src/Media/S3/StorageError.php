<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

/**
 * The bucket could not do what was asked: refused (auth, a missing bucket), unreachable or failing. `$s3Code` is the
 * S3 error code (`AccessDenied`, `NoSuchBucket`, ...), `http_<status>` when the answer carries none, or `network`.
 * Never carries the access or secret key.
 */
final class StorageError extends \RuntimeException
{
    public function __construct(public readonly string $s3Code, string $message = '')
    {
        parent::__construct($message !== '' ? $message : "S3: $s3Code");
    }

    /** What a person uploading or importing a file is told. */
    public function forPeople(): string
    {
        return "The media storage refused the file ({$this->s3Code}). Ask the site's developer to run the health check.";
    }
}
