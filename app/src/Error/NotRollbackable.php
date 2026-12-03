<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class NotRollbackable extends DomainError
{
    public function __construct(public readonly string $releaseId, public readonly string $status)
    {
        parent::__construct("Release $releaseId cannot be rolled back to (status: $status)");
    }
}
