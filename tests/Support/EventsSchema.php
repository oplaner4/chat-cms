<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

/** The schema of tests/fixtures/site plus two collections: events that refer to venues and to each other. */
final class EventsSchema
{
    /**
     * @param array<string, mixed> $types more types to add
     * @return array<string, mixed>
     */
    public static function array(array $types = []): array
    {
        $schema = require __DIR__ . '/../fixtures/site/schema.php';
        $schema['types'] += self::types() + $types;
        return $schema;
    }

    /** @return array<string, mixed> the two collections alone */
    public static function types(): array
    {
        return [
            'venue' => ['kind' => 'collection', 'fields' => [
                'name' => ['type' => 'string', 'maxLength' => 80],
            ], 'required' => ['name']],
            'event' => ['kind' => 'collection', 'fields' => [
                'title' => ['type' => 'string', 'maxLength' => 300],
                'date' => ['type' => 'date'],
                'price' => ['type' => 'number'],
                'venue' => ['type' => 'reference', 'to' => 'venue'],
                'related' => ['type' => 'array', 'items' => ['type' => 'reference', 'to' => 'event']],
                'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                'body' => ['type' => 'markdown'],
            ], 'required' => ['title', 'date']],
        ];
    }
}
