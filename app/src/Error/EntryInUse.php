<?php

declare(strict_types=1);

namespace ChatCms\Error;

final class EntryInUse extends DomainError
{
    /** @param list<string> $usedBy draft keys (type/id) of the entries that refer to it */
    public function __construct(public readonly string $key, public readonly array $usedBy)
    {
        parent::__construct("Entry $key is still referenced in the draft by: " . implode(', ', $usedBy));
    }
}
