<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Store\AuditLog;

/** Publisher-only administration tools. */
final class AdminTools
{
    public function __construct(private readonly AuditLog $audit)
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        return [
            new ToolDefinition('get_audit_log', 'Audit log', 'Read the audit log, newest first: who did what and when. Filter by user (a user_id as returned in entries or in describe_site.you.id, such as github:8) or action (such as entry.save). Publisher only.',
                ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200], 'user' => ['type' => 'string', 'description' => 'A user_id as returned in entries or in describe_site.you.id, such as github:8'], 'action' => ['type' => 'string']], 'required' => [], 'additionalProperties' => false],
                ['read_only' => true], Role::Publisher, fn (ToolArgs $a, Actor $u): array => $this->audit($a)),
        ];
    }

    /** @return array<string,mixed> */
    private function audit(ToolArgs $a): array
    {
        $limit = $a->optionalInt('limit') ?? 50;
        if ($limit < 1 || $limit > 200) {
            throw new ValidationFailed([new FieldError('/limit', 'must be between 1 and 200')]);
        }
        $entries = [];
        foreach ($this->audit->read($limit, $a->optionalString('user'), $a->optionalString('action')) as $r) {
            $d = $r['details'] ?? [];
            $entries[] = ['at' => $r['at'], 'user' => $r['userName'] ?? null, 'user_id' => $r['userId'] ?? null, 'role' => $r['role'] ?? null, 'client' => $r['client'] ?? null, 'action' => $r['action'], 'details' => $d === [] ? new \stdClass() : $d];
        }
        return ['entries' => $entries];
    }
}
