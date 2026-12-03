<?php

declare(strict_types=1);

namespace ChatCms\Draft;

final readonly class EntrySummary
{
    public function __construct(
        public string $key,
        public string $type,
        public string $id,
        public int $version,
        public bool $changed,
        public string $lastByName,
        public ?string $slug,
    ) {
    }
}
