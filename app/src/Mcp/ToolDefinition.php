<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Role;

/** One MCP tool: what the client sees, who may call it and the code behind it. SDK-free. */
final readonly class ToolDefinition
{
    /**
     * @param array<string,mixed> $inputSchema JSON Schema object; empty properties as \stdClass
     * @param array<'read_only'|'destructive'|'idempotent', bool> $annotations
     * @param \Closure(ToolArgs, \ChatCms\Actor): array<mixed> $handler returns the structured result
     */
    public function __construct(
        public string $name,
        public string $title,
        public string $description,
        public array $inputSchema,
        public array $annotations,
        public Role $minRole,
        public \Closure $handler,
    ) {
    }
}
