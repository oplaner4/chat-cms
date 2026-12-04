<?php

declare(strict_types=1);

namespace ChatCms\Error;

final class MediaInUse extends DomainError
{
    /** @param list<string> $usedBy draft keys (type/id) that still use the media */
    public function __construct(public readonly string $mediaId, public readonly array $usedBy)
    {
        parent::__construct("Media $mediaId is still used in the draft by: " . implode(', ', $usedBy));
    }
}
