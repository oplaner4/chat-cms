<?php

declare(strict_types=1);

namespace ChatCms\Draft;

final readonly class DraftChanges
{
    /** @param list<Change> $changes */
    public function __construct(public int $revision, public array $changes)
    {
    }
}
