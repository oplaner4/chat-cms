<?php

declare(strict_types=1);

namespace ChatCms\Error;

use ChatCms\Draft\Change;

final class DraftHasChanges extends DomainError
{
    /** @param list<Change> $changes @param int $revision the draft revision at refusal; pass it back to confirm discarding */
    public function __construct(public readonly array $changes, public readonly int $revision)
    {
        $parts = array_map(static fn (Change $c): string => "{$c->key} {$c->kind}" . ($c->byName !== null ? " by {$c->byName}" : '') . ($c->at !== null ? " at {$c->at}" : ''), $changes);
        parent::__construct('Draft has unpublished changes: ' . implode('; ', $parts));
    }
}
