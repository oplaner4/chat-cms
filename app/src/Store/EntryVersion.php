<?php

declare(strict_types=1);

namespace ChatCms\Store;

final readonly class EntryVersion
{
    /** @param array<mixed> $data */
    public function __construct(
        public string $type,
        public string $id,
        public int $version,
        public array $data,
        public VersionMeta $meta,
    ) {
    }
}
