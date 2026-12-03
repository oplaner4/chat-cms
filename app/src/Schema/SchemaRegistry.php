<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use ChatCms\Error\InvalidId;
use ChatCms\Error\SchemaError;
use ChatCms\Error\UnknownType;
use ChatCms\Ids;
use ChatCms\Role;

final class SchemaRegistry
{
    private const DRAFT = 'https://json-schema.org/draft/2020-12/schema';
    private const MEDIA_PATTERN = '^m_[0-9a-f]{12}$';

    /** @param array<string, TypeDef> $types @param array<string, array<string, mixed>> $blocks */
    private function __construct(private array $types, private array $blocks)
    {
    }

    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new SchemaError("Schema file not found: $file");
        }
        $schema = (static fn () => require $file)();
        if (!is_array($schema)) {
            throw new SchemaError("Schema file must return an array: $file");
        }
        return self::fromArray($schema);
    }

    /** @param array<string, mixed> $schema */
    public static function fromArray(array $schema): self
    {
        $blocks = [];
        $blockSpecs = $schema['blocks'] ?? [];
        foreach (array_keys($blockSpecs) as $name) {
            self::name((string) $name, 'block');
        }
        foreach (array_keys($blockSpecs) as $name) {
            $name = (string) $name;
            $spec = $blockSpecs[$name];
            $fields = self::fields($spec['fields'] ?? [], "block '$name'", $blockSpecs);
            $obj = self::object(
                ['type' => ['const' => $name]] + $fields['properties'],
                array_values(array_unique(['type', ...($spec['required'] ?? [])])),
                "block '$name'",
            );
            $blocks[$name] = ['schema' => $obj, 'media' => $fields['media'], 'md' => $fields['md']];
        }

        $blockSchemas = $blocks;

        $types = [];
        foreach ($schema['types'] ?? [] as $name => $spec) {
            $name = self::name((string) $name, 'type');
            if ($name === 'media') {
                throw new SchemaError("Type 'media' is a built-in type and cannot be declared");
            }
            $kind = (string) ($spec['kind'] ?? '');
            if ($kind === 'collection') {
                throw new SchemaError("Type '$name': kind 'collection' is not supported in this version");
            }
            $kindEnum = in_array($kind, ['page', 'singleton'], true) ? Kind::from($kind) : null;
            if ($kindEnum === null) {
                throw new SchemaError("Type '$name': unknown kind '$kind'");
            }
            $role = Role::Editor;
            if (isset($spec['write_role'])) {
                $role = Role::tryFrom((string) $spec['write_role'])
                    ?? throw new SchemaError("Type '$name': unknown write_role '{$spec['write_role']}'");
            }
            $specFields = $spec['fields'] ?? [];
            $required = $spec['required'] ?? [];
            if ($kindEnum === Kind::Page) {
                if (array_key_exists('slug', $specFields)) {
                    throw new SchemaError("Type '$name': 'slug' is added automatically; do not declare it");
                }
                $specFields = ['slug' => ['type' => 'string']] + $specFields;
                $required = array_values(array_unique(['slug', ...$required]));
            }
            $f = self::fields($specFields, "type '$name'", $blockSpecs, $blockSchemas);
            $json = ['$schema' => self::DRAFT] + self::object($f['properties'], $required, "type '$name'");
            $types[$name] = new TypeDef(
                $name,
                $kindEnum,
                $role,
                $kindEnum === Kind::Page ? (string) ($spec['template'] ?? "$name.html.twig") : null,
                $json,
                array_values(array_unique($f['media'])),
                array_values(array_unique($f['md'])),
            );
        }

        $types['media'] = self::mediaType();
        $out = [];
        foreach ($blocks as $n => $b) {
            $out[$n] = $b['schema'];
        }
        return new self($types, $out);
    }

    public function type(string $name): TypeDef
    {
        return $this->types[$name] ?? throw new UnknownType($name);
    }

    /** @return list<TypeDef> */
    public function types(): array
    {
        return array_values($this->types);
    }

    /** @return list<string> */
    public function blockTypes(): array
    {
        return array_keys($this->blocks);
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        $types = [];
        foreach ($this->types as $name => $t) {
            $types[$name] = ['kind' => $t->kind->value, 'write_role' => $t->writeRole->value, 'schema' => $t->jsonSchema];
        }
        return ['types' => $types, 'blocks' => $this->blocks];
    }

    private static function name(string $name, string $what): string
    {
        try {
            return Ids::typeName($name);
        } catch (InvalidId) {
            throw new SchemaError("Invalid $what name '$name'");
        }
    }

    private static function mediaType(): TypeDef
    {
        $f = self::fields([
            'file' => ['type' => 'string'],
            'variants' => ['type' => 'object'],
            'mime' => ['type' => 'string'],
            'width' => ['type' => 'integer'],
            'height' => ['type' => 'integer'],
            'bytes' => ['type' => 'integer'],
            'sha256' => ['type' => 'string'],
            'alt' => ['type' => 'string'],
            'caption' => ['type' => 'string'],
            'hidden' => ['type' => 'boolean'],
        ], "type 'media'", []);
        // variants carries free-form data
        $f['properties']['variants'] = ['type' => 'object'];
        $json = ['$schema' => self::DRAFT] + self::object($f['properties'], ['file', 'mime', 'bytes', 'sha256', 'alt'], "type 'media'");
        return new TypeDef('media', Kind::Media, Role::Editor, null, $json, [], []);
    }

    /**
     * @param list<string> $required
     * @param array<string, mixed> $properties
     * @return array<string, mixed>
     */
    private static function object(array $properties, array $required, string $where): array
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
    private static function fields(array $specs, string $where, array $blockSpecs, array $blockSchemas = [], string $prefix = ''): array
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
        $none = ['media' => [], 'md' => []];
        switch ($type) {
            case 'string':
                $s = ['type' => 'string'];
                foreach (['maxLength', 'pattern', 'enum'] as $k) {
                    if (isset($spec[$k])) {
                        $s[$k] = $spec[$k];
                    }
                }
                if (isset($spec['format'])) {
                    if (!in_array($spec['format'], ['url', 'path'], true)) {
                        throw new SchemaError("$where: unknown format '{$spec['format']}'");
                    }
                    $s['format'] = $spec['format'];
                }
                return ['schema' => $s] + $none;
            case 'number':
            case 'integer':
            case 'boolean':
                return ['schema' => ['type' => $type]] + $none;
            case 'media':
                return ['schema' => ['type' => 'string', 'pattern' => self::MEDIA_PATTERN], 'media' => [$path], 'md' => []];
            case 'markdown':
                return ['schema' => ['type' => 'string', 'maxLength' => 50000], 'media' => [], 'md' => [$path]];
            case 'object':
                $f = self::fields($spec['fields'] ?? [], $where, $blockSpecs, $blockSchemas, $path);
                return ['schema' => self::object($f['properties'], $spec['required'] ?? [], $where), 'media' => $f['media'], 'md' => $f['md']];
            case 'array':
                $items = $spec['items'] ?? null;
                if (!is_array($items)) {
                    throw new SchemaError("$where: array needs 'items'");
                }
                $s = ['type' => 'array'];
                foreach (['minItems', 'maxItems'] as $k) {
                    if (isset($spec[$k])) {
                        $s[$k] = $spec[$k];
                    }
                }
                $media = [];
                $md = [];
                if (isset($items['blocks'])) {
                    $one = [];
                    foreach ($items['blocks'] as $b) {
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
                    $s['items'] = ['oneOf' => $one];
                } else {
                    $r = self::field($items, "$where items", $path . '/*', $blockSpecs, $blockSchemas);
                    $s['items'] = $r['schema'];
                    $media = $r['media'];
                    $md = $r['md'];
                }
                return ['schema' => $s, 'media' => $media, 'md' => $md];
            default:
                throw new SchemaError("$where: unknown field type '$type'");
        }
    }
}
