<?php

declare(strict_types=1);

namespace ChatCms\Error;

/** A remote fetch was refused or failed (SSRF guard, limits, network). */
final class FetchRefused extends DomainError
{
    /** The reason SafeFetcher gives when the body exceeds the byte limit. */
    public const string TOO_LARGE = 'response too large';

    public function __construct(public readonly string $reason)
    {
        parent::__construct("Fetch refused: $reason");
    }
}
