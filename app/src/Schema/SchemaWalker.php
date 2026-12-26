<?php

declare(strict_types=1);

namespace ChatCms\Schema;

/** Walks decoded data along its (decoded) JSON Schema. */
final class SchemaWalker
{
    /**
     * Calls $visit(schema node, value, path) for every string in $data that the schema describes, in document order.
     *
     * @param \Closure(object, string, string): void $visit
     */
    public static function walk(object $schema, mixed $data, string $path, \Closure $visit): void
    {
        if (is_string($data)) {
            $visit($schema, $data, $path);
        } elseif (is_object($data)) {
            self::walkObject($schema, $data, $path, $visit);
        } elseif (is_array($data) && isset($schema->items) && is_object($schema->items)) {
            foreach ($data as $i => $item) {
                self::walk($schema->items, $item, "$path/$i", $visit);
            }
        }
    }

    /** walk() for an object: each known property, then the oneOf branch its `type` names. */
    private static function walkObject(object $schema, object $data, string $path, \Closure $visit): void
    {
        foreach ((array) ($schema->properties ?? []) as $name => $sub) {
            if (is_object($sub) && property_exists($data, (string) $name)) {
                self::walk($sub, $data->{$name}, $path . '/' . $name, $visit);
            }
        }
        if (isset($schema->oneOf) && is_string($data->type ?? null)) {
            foreach ($schema->oneOf as $branch) {
                if (($branch->properties->type->const ?? null) === $data->type) {
                    self::walk($branch, $data, $path, $visit);
                }
            }
        }
    }

    /** An empty PHP array is `[]` after decoding; where the schema wants an object it must be `{}`. */
    public static function objectify(object $schema, mixed $data): mixed
    {
        if (is_array($data)) {
            return self::objectifyArray($schema, $data);
        }
        if (is_object($data)) {
            $data = self::objectifyObject($schema, $data);
        }
        return $data;
    }

    /**
     * objectify() for decoded array data: `{}` where the schema wants an object, else each item.
     *
     * @param array<mixed> $data
     */
    private static function objectifyArray(object $schema, array $data): mixed
    {
        if ($data === [] && (($schema->type ?? null) === 'object' || isset($schema->properties))) {
            return new \stdClass();
        }
        if (isset($schema->items) && is_object($schema->items)) {
            foreach ($data as $i => $item) {
                $data[$i] = self::objectify($schema->items, $item);
            }
        }
        return $data;
    }

    /** objectify() for decoded object data: each known property, then the oneOf branch its `type` names. */
    private static function objectifyObject(object $schema, object $data): mixed
    {
        foreach ((array) ($schema->properties ?? []) as $name => $sub) {
            if (is_object($sub) && property_exists($data, (string) $name)) {
                $data->{$name} = self::objectify($sub, $data->{$name});
            }
        }
        if (isset($schema->oneOf) && is_string($data->type ?? null)) {
            foreach ($schema->oneOf as $branch) {
                if (($branch->properties->type->const ?? null) === $data->type) {
                    $data = self::objectify($branch, $data);
                }
            }
        }
        return $data;
    }

    public static function stripFormats(object $schema): object
    {
        if (isset($schema->format)) {
            unset($schema->format);
        }
        foreach ((array) ($schema->properties ?? []) as $sub) {
            if (is_object($sub)) {
                self::stripFormats($sub);
            }
        }
        if (isset($schema->items) && is_object($schema->items)) {
            self::stripFormats($schema->items);
        }
        foreach ($schema->oneOf ?? [] as $sub) {
            if (is_object($sub)) {
                self::stripFormats($sub);
            }
        }
        return $schema;
    }
}
