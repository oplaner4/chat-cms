<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Tools;

use ChatCms\Actor;
use ChatCms\Draft\DraftService;
use ChatCms\Draft\EntrySummary;
use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ToolArgs;
use ChatCms\Mcp\ToolDefinition;
use ChatCms\Query\EntryQuery;
use ChatCms\Query\QueryError;
use ChatCms\Role;
use ChatCms\Schema\FieldError;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Schema\TypeDef;
use ChatCms\Store\ManifestStore;
use ChatCms\Store\VersionMeta;

/** Tools to read and edit draft entries. The domain enforces permissions, versions and validation. */
final class EntryTools
{
    private const int MAX_LIMIT = 200;
    private const int DEFAULT_LIMIT = 100;
    /** Longer strings are cut in list_entries, so that a page of it stays small. */
    private const int MAX_LISTED_STRING = 200;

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
            $def('list_entries', 'List entries', 'List the entries in the draft, with their version, whether they changed since the live release and who edited them last. With type you can filter with where (a field equals a value or a list contains it, or {from, to} for dates and numbers), sort by a field (-field for descending) and get short fields in data with fields. At most limit rows (100 by default) come back; total counts all matches, and next_offset is the offset of the next page.',
                $schema([
                    'type' => $type($read),
                    'where' => ['type' => 'object'],
                    'sort' => ['type' => ['string', 'array'], 'items' => ['type' => 'string']],
                    'fields' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                ], []), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->list($a)),
            $def('get_entry', 'Read an entry', 'Read one entry. Pass type and id; without version you get the current draft. The returned draft_version is the base_version to pass when you save, patch or delete.',
                $schema(['type' => $type($read), 'id' => $id, 'version' => $version], ['type', 'id']), ['read_only' => true], fn (ToolArgs $a, Actor $u): array => $this->get($a)),
            $def('save_entry', 'Save an entry', 'Create an entry or replace all of its data. Pass the complete data object, and base_version from get_entry when the entry already exists.',
                $schema(['type' => $type($write), 'id' => $id, 'data' => ['type' => 'object'], 'base_version' => $version, 'note' => $note], ['type', 'id', 'data']), [], fn (ToolArgs $a, Actor $u): array => $this->save($a, $u)),
            $def('patch_entry', 'Change part of an entry', 'Change part of an entry without re-sending it. Prefer this for small edits. Pass base_version from get_entry; ops: set/unset by JSON pointer, insert_block, replace_block, remove_block, move_block.',
                $schema(['type' => $type($write), 'id' => $id, 'ops' => ['type' => 'array', 'items' => ['type' => 'object']], 'base_version' => $version, 'note' => $note], ['type', 'id', 'ops', 'base_version']), [], fn (ToolArgs $a, Actor $u): array => $this->patch($a, $u)),
            $def('delete_entry', 'Delete an entry', 'Remove an entry from the draft; ask the user first. Pass base_version from get_entry; the entry stays live until the next publish. Refused with EntryInUse while other entries refer to it: change those first.',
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
        [$limit, $offset] = self::window($a);
        $typeName = $a->optionalString('type');
        self::refuseTypeOptions($a, $typeName);
        $type = $typeName === null ? null : $this->schema->type($typeName);
        $fields = $type === null ? null : self::listedFields($a, $type);
        $rows = array_map(static fn (EntrySummary $s): array => ['id' => $s->id, 'data' => $s->data, 'summary' => $s], $this->draft->list($typeName));
        $total = count($rows);
        if ($type === null) {
            $rows = array_slice($rows, $offset, $limit);
        } else {
            $raw = $a->raw();
            try {
                $query = EntryQuery::from($type, ['where' => $raw['where'] ?? null, 'sort' => $raw['sort'] ?? null, 'limit' => $limit, 'offset' => $offset]);
            } catch (QueryError $e) {
                throw self::refused($e->option, $e->problem);
            }
            ['rows' => $rows, 'total' => $total] = $query->apply($rows);
        }
        $end = $offset + count($rows);
        return [
            'entries' => array_map(static fn (array $row): array => self::row($row['summary'], $fields), $rows),
            'total' => $total,
            'next_offset' => $rows !== [] && $end < $total ? $end : null,
        ];
    }

    /** @return array{int, int} limit and offset */
    private static function window(ToolArgs $a): array
    {
        $limit = $a->optionalInt('limit') ?? self::DEFAULT_LIMIT;
        $offset = $a->optionalInt('offset') ?? 0;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw self::refused('/limit', 'must be between 1 and ' . self::MAX_LIMIT);
        }
        if ($offset < 0) {
            throw self::refused('/offset', 'must not be negative');
        }
        return [$limit, $offset];
    }

    /** where, sort and fields name fields, so they need a type whose fields the schema declares. */
    private static function refuseTypeOptions(ToolArgs $a, ?string $type): void
    {
        if ($type !== null && $type !== 'media') {
            return;
        }
        foreach (['where', 'sort', 'fields'] as $name) {
            if (($a->raw()[$name] ?? null) !== null) {
                throw self::refused("/$name", $type === null ? 'needs type' : 'cannot be used with media; use list_media');
            }
        }
    }

    /** @return list<string>|null the fields to return under data; null: no data */
    private static function listedFields(ToolArgs $a, TypeDef $type): ?array
    {
        if (($a->raw()['fields'] ?? null) === null) {
            return null;
        }
        $fields = $a->list('fields');
        foreach ($fields as $i => $field) {
            if (!is_string($field)) {
                throw self::refused("/fields/$i", 'must be a string');
            }
            $fieldType = $type->fieldTypes[$field] ?? throw self::refused("/fields/$i", "is not a field of '$type->name'");
            if (!EntryQuery::isShort($fieldType)) {
                throw self::refused("/fields/$i", "cannot be listed ($fieldType); use get_entry");
            }
        }
        return $fields;
    }

    /**
     * @param list<string>|null $fields
     * @return array<string,mixed>
     */
    private static function row(EntrySummary $s, ?array $fields): array
    {
        $row = ['key' => $s->key, 'type' => $s->type, 'id' => $s->id, 'version' => $s->version, 'changed' => $s->changed, 'last_by' => $s->lastByName, 'slug' => $s->slug];
        if ($fields !== null) {
            $data = [];
            foreach ($fields as $field) {
                if (array_key_exists($field, $s->data)) {
                    $data[$field] = self::cut($s->data[$field]);
                }
            }
            $row['data'] = $data === [] ? new \stdClass() : $data;   // {} on the wire, not []
        }
        return $row;
    }

    private static function cut(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::cut(...), $value);
        }
        return is_string($value) && mb_strlen($value, 'UTF-8') > self::MAX_LISTED_STRING
            ? mb_substr($value, 0, self::MAX_LISTED_STRING, 'UTF-8') . '…'
            : $value;
    }

    private static function refused(string $path, string $message): ValidationFailed
    {
        return new ValidationFailed([new FieldError($path, $message)]);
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
