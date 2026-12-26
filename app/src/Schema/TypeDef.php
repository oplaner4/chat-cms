<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use ChatCms\Role;

final readonly class TypeDef
{
    /**
     * @param array<string, mixed> $jsonSchema
     * @param list<string> $mediaPaths
     * @param list<string> $markdownPaths
     * @param array<string, string> $fieldTypes top-level field => declared type; for an array the item type plus '[]' ('block[]' for blocks)
     */
    public function __construct(
        public string $name,
        public Kind $kind,
        public Role $writeRole,
        public ?string $template,
        public array $jsonSchema,
        public array $mediaPaths,
        public array $markdownPaths,
        public array $fieldTypes = [],
    ) {
    }
}
