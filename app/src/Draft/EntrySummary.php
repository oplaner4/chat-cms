<?php

declare(strict_types=1);

namespace ChatCms\Draft;

final readonly class EntrySummary
{
    /** @param array<string, mixed> $data the entry's draft data */
    public function __construct(
        public string $key,
        public string $type,
        public string $id,
        public int $version,
        public bool $changed,
        public string $lastByName,
        public ?string $slug,
        public array $data = [],
    ) {
    }
}
