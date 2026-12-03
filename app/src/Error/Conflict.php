<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class Conflict extends DomainError
{
    public function __construct(public readonly int $currentVersion, public readonly string $by, public readonly string $at)
    {
        parent::__construct("Entry changed since version you read: now version $currentVersion by $by at $at");
    }
}
