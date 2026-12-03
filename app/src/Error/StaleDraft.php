<?php

declare(strict_types=1);

namespace ChatCms\Error;

use ChatCms\Draft\Change;

final class StaleDraft extends DomainError
{
    /** @param list<Change> $changesSince */
    public function __construct(public readonly int $currentRevision, public readonly array $changesSince)
    {
        parent::__construct("Draft changed since revision you read: now revision $currentRevision. " . self::describe($changesSince));
    }

    /** @param list<Change> $changes */
    private static function describe(array $changes): string
    {
        if ($changes === []) {
            return 'No listed changes.';
        }
        $parts = array_map(static fn (Change $c): string => "{$c->key} {$c->kind}" . ($c->byName !== null ? " by {$c->byName}" : '') . ($c->at !== null ? " at {$c->at}" : ''), $changes);
        return 'Changes since: ' . implode('; ', $parts);
    }
}
