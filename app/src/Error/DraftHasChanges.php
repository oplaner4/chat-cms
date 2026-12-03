<?php

declare(strict_types=1);

namespace ChatCms\Error;

use ChatCms\Draft\Change;

final class DraftHasChanges extends DomainError
{
    /** @param list<Change> $changes */
    public function __construct(public readonly array $changes)
    {
        $parts = array_map(static fn (Change $c): string => "{$c->key} {$c->kind}" . ($c->byName !== null ? " by {$c->byName}" : '') . ($c->at !== null ? " at {$c->at}" : ''), $changes);
        parent::__construct('Draft has unpublished changes: ' . implode('; ', $parts));
    }
}
