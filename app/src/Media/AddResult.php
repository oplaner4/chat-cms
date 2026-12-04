<?php

declare(strict_types=1);

namespace ChatCms\Media;

/** The outcome of MediaLibrary::add(). */
final readonly class AddResult
{
    /** @param list<string> $warnings e.g. 'orientation_not_checked' */
    public function __construct(public string $id, public bool $deduplicated, public array $warnings)
    {
    }
}
