<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Config;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Release\ReleaseService;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Store\ManifestStore;

/** Tools to publish, list, compare and roll back releases. The domain enforces who may publish. */
final class ReleaseTools
{
    public function __construct(private readonly ReleaseService $releases, private readonly ManifestStore $manifests, private readonly Config $config)
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        $schema = static fn (array $props, array $required): array => ['type' => 'object', 'properties' => $props === [] ? new \stdClass() : $props, 'required' => $required, 'additionalProperties' => false];
        $def = static fn (string $name, string $title, string $description, array $schema, array $annotations, \Closure $h): ToolDefinition
            => new ToolDefinition($name, $title, $description, $schema, $annotations, Role::Editor, $h);
        $release = ['type' => 'string'];

        return [
            $def('publish', 'Publish the draft', 'Make the draft the live site. Ask the user to confirm first. Pass the draft_revision from preview; if the draft changed since, you get a StaleDraft error listing the changes: preview again and retry.',
                $schema(['note' => ['type' => 'string'], 'draft_revision' => ['type' => 'integer', 'minimum' => 0]], ['note', 'draft_revision']), ['destructive' => true], fn (ToolArgs $a, Actor $u): array => $this->publish($a, $u)),
            $def('list_releases', 'List releases', 'List releases, newest first, and which one is live.',
                $schema(['limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]], []), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->list($a)),
            $def('diff_releases', 'Compare releases', 'List the entries that differ between two releases (from, to are release ids).',
                $schema(['from' => $release, 'to' => $release], ['from', 'to']), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->diff($a)),
            $def('rollback', 'Roll back to a release', 'Make an earlier release live again. Ask the user to confirm first. If the draft has unpublished changes you get DraftHasChanges; to discard them, confirm with the user, then call again with discard_draft true and the returned draft_revision.',
                $schema(['release' => $release, 'discard_draft' => ['type' => 'boolean'], 'draft_revision' => ['type' => 'integer', 'minimum' => 0]], ['release']), ['destructive' => true], fn (ToolArgs $a, Actor $u): array => $this->rollback($a, $u)),
            $def('rerender', 'Re-render the live site', 'Build a new release from the same content with the current templates and make it live; use it after a code update.',
                $schema([], []), ['destructive' => true], fn (ToolArgs $a, Actor $u): array => $this->rerender($u)),
        ];
    }

    /** @return array<string,mixed> */
    private function publish(ToolArgs $a, Actor $u): array
    {
        $r = $this->releases->publish($u, $a->string('note'), $a->int('draft_revision'));
        return ['release' => $r->id, 'live' => true, 'url' => $this->config->baseUrl . '/', 'draft_revision' => $this->revision()];
    }

    /** @return array<string,mixed> */
    private function list(ToolArgs $a): array
    {
        $limit = $a->optionalInt('limit') ?? 20;
        if ($limit < 1 || $limit > 100) {
            throw new ValidationFailed([new FieldError('/limit', 'must be between 1 and 100')]);
        }
        $live = $this->manifests->currentId();
        $all = $this->releases->list();
        usort($all, static fn ($x, $y): int => strcmp($y->id, $x->id));   // release ids are zero-padded
        $out = [];
        foreach (array_slice($all, 0, $limit) as $m) {
            $out[] = ['id' => $m->id, 'status' => $m->status, 'note' => $m->note, 'by' => $m->byName, 'at' => $m->at, 'live' => $m->id === $live, 'automatic' => $m->automatic];
        }
        return ['live_release' => $live, 'releases' => $out];
    }

    /** @return array<string,mixed> */
    private function diff(ToolArgs $a): array
    {
        return ['changes' => DraftTools::changeList($this->releases->diff($a->string('from'), $a->string('to')))];
    }

    /** @return array<string,mixed> */
    private function rollback(ToolArgs $a, Actor $u): array
    {
        $r = $this->releases->rollback($u, $a->string('release'), $a->bool('discard_draft', false), $a->optionalInt('draft_revision'));
        return ['release' => $r->id, 'live' => true, 'draft_revision' => $this->revision()];
    }

    /** @return array<string,mixed> */
    private function rerender(Actor $u): array
    {
        $from = $this->manifests->currentId();
        $r = $this->releases->rerender($u);
        return ['release' => $r->id, 'from' => $from, 'live' => true];
    }

    private function revision(): int
    {
        return $this->manifests->draft()->revision;
    }
}
