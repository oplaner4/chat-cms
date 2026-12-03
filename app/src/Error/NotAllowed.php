<?php

declare(strict_types=1);

namespace ChatCms\Error;

/** The action is never possible this way, whatever the role. */
final class NotAllowed extends DomainError
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Not allowed: $reason");
    }
}
