<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Config;
use ChatCms\Draft\Change;
use ChatCms\Draft\DraftService;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Release\PreviewService;
use ChatCms\Role;

/** Tools to see what changed in the draft and to render a preview of it. */
final class DraftTools
{
    public function __construct(private readonly DraftService $draft, private readonly PreviewService $preview, private readonly Config $config)
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        $schema = static fn (array $props): array => ['type' => 'object', 'properties' => $props === [] ? new \stdClass() : $props, 'required' => [], 'additionalProperties' => false];
        return [
            new ToolDefinition('get_draft_changes', 'Draft changes', 'List the entries that differ between the draft and the live release, with who changed them and when. Pass since_revision to see only changes made after that draft revision.',
                $schema(['since_revision' => ['type' => 'integer', 'minimum' => 0]]), ['read_only' => true], Role::Editor, fn (ToolArgs $a, Actor $u): array => $this->changes($a)),
            new ToolDefinition('preview', 'Preview the draft', 'Render the draft and give the user the returned URL; pass the returned draft_revision to publish.',
                $schema([]), ['idempotent' => true], Role::Editor, fn (ToolArgs $a, Actor $u): array => $this->preview()),
        ];
    }

    /** @return array<string,mixed> */
    private function changes(ToolArgs $a): array
    {
        $c = $this->draft->changes($a->optionalInt('since_revision'));
        return ['draft_revision' => $c->revision, 'changes' => self::changeList($c->changes)];
    }

    /** @return array<string,mixed> */
    private function preview(): array
    {
        $r = $this->preview->render();
        return ['url' => $this->config->baseUrl . '/_preview/', 'draft_revision' => $r->revision, 'pages' => $r->pages];
    }

    /**
     * @param list<Change> $changes
     * @return list<array{key:string,kind:string,by:?string,at:?string}>
     */
    public static function changeList(array $changes): array
    {
        return array_map(static fn (Change $c): array => ['key' => $c->key, 'kind' => $c->kind, 'by' => $c->byName, 'at' => $c->at], $changes);
    }
}
