<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

/**
 * Valid sample data for any entry type of a schema array (the shape of app/schema.php), so tests can render every
 * block type of a fork's own site without knowing its fields. Strings carry $text (to check escaping) when it fits
 * their maxLength; links are '/'; media fields use $mediaId; a reference is the id() of its type's sample entry; arrays get max(minItems, 1) items, and an array of
 * blocks gets one item of every block type it allows.
 */
final class SampleContent
{
    /** @param array<string, mixed> $schema */
    public function __construct(private array $schema, private string $text, private string $mediaId)
    {
    }

    /** The id of the sample entry of $type (and the slug, for a page). */
    public static function id(string $type): string
    {
        return 'sample-' . strtolower($type);
    }

    /** @return array<string, mixed> */
    public function entry(string $type): array
    {
        return $this->fields((array) ($this->schema['types'][$type]['fields'] ?? []));
    }

    /**
     * @param array<string, mixed> $defs
     * @return array<string, mixed>
     */
    private function fields(array $defs): array
    {
        $out = [];
        foreach ($defs as $name => $def) {
            $out[(string) $name] = $this->value((array) $def);
        }
        return $out;
    }

    /** @param array<string, mixed> $def */
    private function value(array $def): mixed
    {
        if (isset($def['enum'])) {
            return array_values((array) $def['enum'])[0];
        }
        return match ($def['type'] ?? null) {
            'string' => $this->string($def),
            'markdown' => '**b** ' . $this->text,
            'media' => $this->mediaId,
            'date' => '2027-01-15',
            'reference' => self::id((string) ($def['to'] ?? '')),
            'number', 'integer' => max((int) ($def['minimum'] ?? 1), 1),
            'boolean' => true,
            'object' => $this->fields((array) ($def['fields'] ?? [])),
            'array' => $this->items($def),
            default => null,
        };
    }

    /** @param array<string, mixed> $def */
    private function string(array $def): string
    {
        if (in_array($def['format'] ?? null, ['url', 'path'], true)) {
            return '/';
        }
        $max = (int) ($def['maxLength'] ?? PHP_INT_MAX);
        return mb_strlen($this->text) <= $max ? $this->text : mb_substr('x', 0, max($max, 1));
    }

    /**
     * @param array<string, mixed> $def
     * @return list<mixed>
     */
    private function items(array $def): array
    {
        $items = (array) ($def['items'] ?? []);
        if (isset($items['blocks'])) {
            $out = [];
            foreach ((array) $items['blocks'] as $block) {
                $fields = (array) ($this->schema['blocks'][$block]['fields'] ?? []);
                $out[] = ['type' => (string) $block] + $this->fields($fields);
            }
            return $out;
        }
        $n = max((int) ($def['minItems'] ?? 1), 1);
        return array_fill(0, $n, $this->value($items));
    }
}
