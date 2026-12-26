<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use ChatCms\Error\SchemaError;

/** Turns the field specs of app/schema.php into JSON Schema, and collects the paths of media and markdown fields. */
final class FieldSchemaBuilder
{
    private const string ENTRY_ID_PATTERN = '^[a-z0-9-]{1,64}$';
    private const string MEDIA_PATTERN = '^m_[0-9a-f]{12}$';

    /**
     * @param list<string> $required
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    public static function object(array $properties, array $required, string $where): array
    {
        foreach ($required as $r) {
            if (!array_key_exists($r, $properties)) {
                throw new SchemaError("$where: required field '$r' is not declared");
            }
        }
        return [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass() : $properties,
            'required' => array_values($required),
            'additionalProperties' => false,
        ];
    }

    /**
     * @param array<string, mixed> $specs
     * @param array<string, mixed> $blockSpecs
     * @param array<string, array{schema: array, media: list<string>, md: list<string>}> $blockSchemas
     * @return array{properties: array<string, mixed>, media: list<string>, md: list<string>}
     */
    public static function fields(array $specs, string $where, array $blockSpecs, array $blockSchemas = [], string $prefix = ''): array
    {
        $props = [];
        $media = [];
        $md = [];
        foreach ($specs as $name => $spec) {
            $r = self::field((array) $spec, "$where, field '$name'", $prefix . '/' . $name, $blockSpecs, $blockSchemas);
            $props[(string) $name] = $r['schema'];
            array_push($media, ...$r['media']);
            array_push($md, ...$r['md']);
        }
        return ['properties' => $props, 'media' => $media, 'md' => $md];
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $blockSpecs
     * @param array<string, array{schema: array, media: list<string>, md: list<string>}> $blockSchemas
     * @return array{schema: array<string, mixed>, media: list<string>, md: list<string>}
     */
    private static function field(array $spec, string $where, string $path, array $blockSpecs, array $blockSchemas): array
    {
        $type = (string) ($spec['type'] ?? '');
        return match ($type) {
            'string' => ['schema' => self::stringSchema($spec, $where), 'media' => [], 'md' => []],
            'number', 'integer', 'boolean' => ['schema' => ['type' => $type], 'media' => [], 'md' => []],
            'media' => ['schema' => ['type' => 'string', 'pattern' => self::MEDIA_PATTERN], 'media' => [$path], 'md' => []],
            'markdown' => ['schema' => ['type' => 'string', 'maxLength' => 50000], 'media' => [], 'md' => [$path]],
            'date' => ['schema' => ['type' => 'string', 'format' => 'date', 'description' => 'A date, YYYY-MM-DD'], 'media' => [], 'md' => []],
            'reference' => ['schema' => self::referenceSchema($spec, $where), 'media' => [], 'md' => []],
            'object' => self::objectField($spec, $where, $path, $blockSpecs, $blockSchemas),
            'array' => self::arrayField($spec, $where, $path, $blockSpecs, $blockSchemas),
            default => throw new SchemaError("$where: unknown field type '$type'"),
        };
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private static function stringSchema(array $spec, string $where): array
    {
        $s = ['type' => 'string'] + self::pick($spec, ['maxLength', 'pattern', 'enum']);
        if (isset($spec['format'])) {
            if (!in_array($spec['format'], ['url', 'path'], true)) {
                throw new SchemaError("$where: unknown format '{$spec['format']}'");
            }
            $s['format'] = $spec['format'];
        }
        return $s;
    }

    /**
     * The id of an entry of the type 'to'. 'x-reference' names that type for ContentValidator.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private static function referenceSchema(array $spec, string $where): array
    {
        $to = $spec['to'] ?? null;
        if (!is_string($to) || $to === '') {
            throw new SchemaError("$where: reference needs 'to'");
        }
        return ['type' => 'string', 'pattern' => self::ENTRY_ID_PATTERN, 'x-reference' => $to, 'description' => "The id of an entry of type '$to'"];
    }

    /**
     * The keys of $spec that are set, in the order of $keys.
     *
     * @param array<string, mixed> $spec
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function pick(array $spec, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (isset($spec[$k])) {
                $out[$k] = $spec[$k];
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $blockSpecs
     * @param array<string, array{schema: array, media: list<string>, md: list<string>}> $blockSchemas
     * @return array{schema: array<string, mixed>, media: list<string>, md: list<string>}
     */
    private static function objectField(array $spec, string $where, string $path, array $blockSpecs, array $blockSchemas): array
    {
        $f = self::fields($spec['fields'] ?? [], $where, $blockSpecs, $blockSchemas, $path);
        return ['schema' => self::object($f['properties'], $spec['required'] ?? [], $where), 'media' => $f['media'], 'md' => $f['md']];
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $blockSpecs
     * @param array<string, array{schema: array, media: list<string>, md: list<string>}> $blockSchemas
     * @return array{schema: array<string, mixed>, media: list<string>, md: list<string>}
     */
    private static function arrayField(array $spec, string $where, string $path, array $blockSpecs, array $blockSchemas): array
    {
        $items = $spec['items'] ?? null;
        if (!is_array($items)) {
            throw new SchemaError("$where: array needs 'items'");
        }
        $s = ['type' => 'array'] + self::pick($spec, ['minItems', 'maxItems']);
        $r = isset($items['blocks'])
            ? self::blockItems($items['blocks'], $where, $path, $blockSpecs, $blockSchemas)
            : self::field($items, "$where items", $path . '/*', $blockSpecs, $blockSchemas);
        $s['items'] = $r['schema'];
        return ['schema' => $s, 'media' => $r['media'], 'md' => $r['md']];
    }

    /**
     * Items of an array that holds blocks: a oneOf over the named block schemas.
     *
     * @param list<string> $names
     * @param array<string, mixed> $blockSpecs
     * @param array<string, array{schema: array, media: list<string>, md: list<string>}> $blockSchemas
     * @return array{schema: array<string, mixed>, media: list<string>, md: list<string>}
     */
    private static function blockItems(mixed $names, string $where, string $path, array $blockSpecs, array $blockSchemas): array
    {
        $one = [];
        $media = [];
        $md = [];
        foreach ($names as $b) {
            if (!isset($blockSpecs[$b])) {
                throw new SchemaError("$where: unknown block '$b'");
            }
            if (!isset($blockSchemas[$b])) {
                throw new SchemaError("$where: block '$b' cannot be used here (blocks cannot nest)");
            }
            $one[] = $blockSchemas[$b]['schema'];
            foreach ($blockSchemas[$b]['media'] as $p) {
                $media[] = $path . '/*' . $p;
            }
            foreach ($blockSchemas[$b]['md'] as $p) {
                $md[] = $path . '/*' . $p;
            }
        }
        return ['schema' => ['oneOf' => $one], 'media' => $media, 'md' => $md];
    }
}
