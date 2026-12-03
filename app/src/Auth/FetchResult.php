<?php

declare(strict_types=1);

namespace ChatCms\Auth;

final readonly class FetchResult
{
    /** @param array<string, string> $headers lower-case names, last value wins */
    public function __construct(public int $status, public array $headers, public string $body)
    {
    }
}
