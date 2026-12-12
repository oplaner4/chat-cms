<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Draft\DraftService;
use ChatCms\Error\NotFound;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Role;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Schema\TypeDef;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\VersionMeta;

/** Tools to read and edit draft entries. The domain enforces permissions, versions and validation. */
final class EntryTools
{
    public function __construct(private readonly SchemaRegistry $schema, private readonly DraftService $draft, private readonly ManifestStore $manifests)
    {
    }

    /** @return list<ToolDefinition> */
    public function definitions(): array
    {
        $read = array_map(static fn (TypeDef $t): string => $t->name, $this->schema->types());
        $write = array_values(array_filter($read, static fn (string $n): bool => $n !== 'media'));
        $type = static fn (array $enum): array => ['type' => 'string', 'enum' => $enum];
        $id = ['type' => 'string'];
        $version = ['type' => 'integer', 'minimum' => 1];
        $note = ['type' => 'string'];
        $schema = static fn (array $props, array $required): array => ['type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false];
        $def = static fn (string $name, string $title, string $description, array $schema, array $annotations, \Closure $h): ToolDefinition
            => new ToolDefinition($name, $title, $description, $schema, $annotations, Role::Editor, $h);

        return [
            $def('list_entries', 'List entries', 'List the entries in the draft, optionally of one type, with their version, whether they changed since the live release and who edited them last.',
                $schema(['type' => $type($read)], []), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->list($a)),
            $def('get_entry', 'Read an entry', 'Read one entry. Pass type and id; without version you get the current draft. The returned draft_version is the base_version to pass when you save, patch or delete.',
                $schema(['type' => $type($read), 'id' => $id, 'version' => $version], ['type', 'id']), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->get($a)),
            $def('save_entry', 'Save an entry', 'Create an entry or replace all of its data. Pass the complete data object, and base_version from get_entry when the entry already exists.',
                $schema(['type' => $type($write), 'id' => $id, 'data' => ['type' => 'object'], 'base_version' => $version, 'note' => $note], ['type', 'id', 'data']), [], fn (ToolArgs $a, Actor $u): array => $this->save($a, $u)),
            $def('patch_entry', 'Change part of an entry', 'Change part of an entry without re-sending it. Prefer this for small edits. Pass base_version from get_entry; ops: set/unset by JSON pointer, insert_block, replace_block, remove_block, move_block.',
                $schema(['type' => $type($write), 'id' => $id, 'ops' => ['type' => 'array', 'items' => ['type' => 'object']], 'base_version' => $version, 'note' => $note], ['type', 'id', 'ops', 'base_version']), [], fn (ToolArgs $a, Actor $u): array => $this->patch($a, $u)),
            $def('delete_entry', 'Delete an entry', 'Remove an entry from the draft; ask the user first. Pass base_version from get_entry; the entry stays live until the next publish.',
                $schema(['type' => $type($write), 'id' => $id, 'base_version' => $version], ['type', 'id', 'base_version']), ['destructive' => true], fn (ToolArgs $a, Actor $u): array => $this->delete($a, $u)),
            $def('entry_history', 'Entry history', 'List the versions of an entry, newest first, with who changed it, when and why. Use it to find a version to read or restore.',
                $schema(['type' => $type($read), 'id' => $id], ['type', 'id']), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->history($a)),
            $def('restore_entry_version', 'Restore an entry version', 'Make an older version of an entry the current draft by saving it as a new version. Pass the version number from entry_history.',
                $schema(['type' => $type($write), 'id' => $id, 'version' => $version], ['type', 'id', 'version']), [], fn (ToolArgs $a, Actor $u): array => $this->restore($a, $u)),
        ];
    }

    /** @return array<string,mixed> */
    private function list(ToolArgs $a): array
    {
        $entries = [];
        foreach ($this->draft->list($a->optionalString('type')) as $s) {
            $entries[] = ['key' => $s->key, 'type' => $s->type, 'id' => $s->id, 'version' => $s->version, 'changed' => $s->changed, 'last_by' => $s->lastByName, 'slug' => $s->slug];
        }
        return ['entries' => $entries];
    }

    /** @return array<string,mixed> */
    private function get(ToolArgs $a): array
    {
        $type = $a->string('type');
        $id = $a->string('id');
        $e = $this->draft->get($type, $id, $a->optionalInt('version'));
        return [
            'type' => $e->type,
            'id' => $e->id,
            'version' => $e->version,
            'draft_version' => $this->manifests->draft()->version($type, $id),
            'data' => $e->data === [] ? new \stdClass() : $e->data,   // {} on the wire, not []
            'meta' => $this->meta($e->meta),
        ];
    }

    /** @return array<string,mixed> */
    private function save(ToolArgs $a, Actor $u): array
    {
        $type = $a->string('type');
        $id = $a->string('id');
        $v = $this->draft->save($u, $type, $id, $a->object('data'), $a->optionalInt('base_version'), $a->optionalString('note'));
        return ['key' => "$type/$id", 'version' => $v, 'draft_revision' => $this->revision()];
    }

    /** @return array<string,mixed> */
    private function patch(ToolArgs $a, Actor $u): array
    {
        $type = $a->string('type');
        $id = $a->string('id');
        $v = $this->draft->patch($u, $type, $id, $a->list('ops'), $a->int('base_version'), $a->optionalString('note'));
        return ['key' => "$type/$id", 'version' => $v, 'draft_revision' => $this->revision()];
    }

    /** @return array<string,mixed> */
    private function delete(ToolArgs $a, Actor $u): array
    {
        $type = $a->string('type');
        $id = $a->string('id');
        $base = $a->int('base_version');
        $this->draft->delete($u, $type, $id, $base);
        return ['key' => "$type/$id", 'deleted_version' => $base, 'draft_revision' => $this->revision()];
    }

    /** @return array<string,mixed> */
    private function history(ToolArgs $a): array
    {
        $versions = [];
        foreach ($this->draft->history($a->string('type'), $a->string('id')) as $e) {
            $versions[] = ['version' => $e->version] + $this->meta($e->meta);
        }
        return ['versions' => $versions];
    }

    /** @return array<string,mixed> */
    private function restore(ToolArgs $a, Actor $u): array
    {
        $type = $a->string('type');
        $id = $a->string('id');
        $from = $a->int('version');
        $v = $this->draft->restore($u, $type, $id, $from);
        return ['key' => "$type/$id", 'version' => $v, 'restored_from' => $from, 'draft_revision' => $this->revision()];
    }

    private function revision(): int
    {
        return $this->manifests->draft()->revision;
    }

    /** @return array{by:string, at:string, client:string, note:?string} */
    private function meta(VersionMeta $m): array
    {
        return ['by' => $m->byName, 'at' => $m->at, 'client' => $m->client, 'note' => $m->note];
    }
}
