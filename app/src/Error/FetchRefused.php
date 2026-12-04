<?php

declare(strict_types=1);

namespace ChatCms\Error;

/** A remote fetch was refused or failed (SSRF guard, limits, network). */
final class FetchRefused extends DomainError
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Fetch refused: $reason");
    }
}
