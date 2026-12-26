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
            $rows = EntryQuery::from($def, $options)->apply($this->c->entries($type))['rows'];
        } catch (QueryError $e) {
            throw new RuntimeError("entries('$type'): {$e->getMessage()}", previous: $e);
        }
        return array_map(fn (array $row): array => EntryView::of($def, $row['id'], $row['data'], $this->prefix), $rows);
    }

    /** @return array<string, mixed>|null null when $id is not the id of an entry of that type */
    public function entry(string $type, mixed $id): ?array
    {
        $def = $this->type('entry', $type);
        $data = is_string($id) ? $this->c->entry($type, $id) : null;
        return $data === null ? null : EntryView::of($def, $id, $data, $this->prefix);
    }

    private function type(string $function, string $name): TypeDef
    {
        return $this->c->type($name) ?? throw new RuntimeError("$function(): '$name' is not a page or collection type");
    }
}
