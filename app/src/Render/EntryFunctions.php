<?php

declare(strict_types=1);

namespace ChatCms\Render;

use ChatCms\Query\EntryQuery;
use ChatCms\Query\QueryError;
use ChatCms\Schema\TypeDef;
use Twig\Error\RuntimeError;

/** The Twig functions entries() and entry(). A mistake in their arguments stops the render, it never gives an empty list. */
final class EntryFunctions
{
    /** @var array<string, list<array<string, mixed>>> lists by type and options: a layout asks for the same one on every page */
    private array $lists = [];
    /** @var array<string, array<string, mixed>> views by type/id, shared by all lists */
    private array $views = [];

    public function __construct(private readonly ContentSnapshot $c, private readonly string $prefix)
    {
    }

    /**
     * @param array<array-key, mixed> $options where, sort, limit and offset, see EntryQuery
     * @return list<array<string, mixed>>
     */
    public function entries(string $type, array $options = []): array
    {
        $def = $this->type('entries', $type);
        try {
            $query = EntryQuery::from($def, $options);
        } catch (QueryError $e) {
            throw new RuntimeError("entries('$type'): {$e->getMessage()}", previous: $e);
        }
        // options that EntryQuery accepts hold only text, numbers and booleans
        return $this->lists["$type " . serialize($options)] ??= array_map(
            fn (array $row): array => $this->view($def, $row['id'], $row['data']),
            $query->apply($this->c->entries($type))['rows'],
        );
    }

    /** @return array<string, mixed>|null null when $id is not the id of an entry of that type */
    public function entry(string $type, mixed $id): ?array
    {
        $def = $this->type('entry', $type);
        $data = is_string($id) ? $this->c->entry($type, $id) : null;
        return $data === null ? null : $this->view($def, $id, $data);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function view(TypeDef $type, string $id, array $data): array
    {
        return $this->views["$type->name/$id"] ??= EntryView::of($type, $id, $data, $this->prefix);
    }

    private function type(string $function, string $name): TypeDef
    {
        return $this->c->type($name) ?? throw new RuntimeError("$function(): '$name' is not a page or collection type");
    }
}
