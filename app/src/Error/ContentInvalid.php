<?php

declare(strict_types=1);

namespace ChatCms\Error;

use ChatCms\Schema\FieldError;

final class ContentInvalid extends DomainError
{
    /** @param array<string, list<FieldError>> $byEntry */
    public function __construct(public readonly array $byEntry)
    {
        $parts = [];
        foreach ($byEntry as $entry => $errors) {
            $parts[] = $entry . ': ' . implode(', ', array_map(static fn (FieldError $e): string => $e->path . ' ' . $e->message, $errors));
        }
        parent::__construct('Content invalid for entries: ' . implode('; ', $parts));
    }
}
