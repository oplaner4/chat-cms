<?php

declare(strict_types=1);

namespace ChatCms\Error;

/**
 * An uploaded file was refused. The message is written for a person.
 * reason ∈ too_large, empty, not_uploaded (a direct upload completed before its file arrived), unsupported_type,
 * type_mismatch, too_many_pixels, too_many_entries, corrupt, and
 * storage_error (import_media_from_url, when the bucket of media.storage refused the file).
 */
final class MediaRejected extends DomainError
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
