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
    private const string DRAFT = 'https://json-schema.org/draft/2020-12/schema';
    /** The names entries() adds to an entry's data in templates. */
    private const array ADDED_FIELDS = ['_id', '_type', '_url'];
    private const string ENTRY_ID_PATTERN = '^[a-z0-9-]{1,64}$';
    private const string MEDIA_PATTERN = '^m_[0-9a-f]{12}$';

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
        $blockSpecs = $schema['blocks'] ?? [];
        $blocks = self::blocks($blockSpecs);

        $types = [];
        foreach ($schema['types'] ?? [] as $name => $spec) {
            $name = self::name((string) $name, 'type');
            $types[$name] = self::typeDef($name, $spec, $blockSpecs, $blocks);
        }

        self::checkReferences($types, $blocks);

        $types['media'] = self::mediaType();
        $out = [];
        foreach ($blocks as $n => $b) {
            $out[$n] = $b['schema'];
        }
        return new self($types, $out);
    }

    /**
     * @param array<string, mixed> $blockSpecs
     * @return array<string, array{schema: array<string, mixed>, media: list<string>, md: list<string>}>
     */
    private static function blocks(array $blockSpecs): array
    {
        foreach (array_keys($blockSpecs) as $name) {
            self::name((string) $name, 'block');
        }
        $blocks = [];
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
        return $blocks;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $blockSpecs
     * @param array<string, array{schema: array, media: list<string>, md: list<string>}> $blockSchemas
     */
    private static function typeDef(string $name, mixed $spec, array $blockSpecs, array $blockSchemas): TypeDef
    {
        if ($name === 'media') {
            throw new SchemaError("Type 'media' is a built-in type and cannot be declared");
        }
        $kind = self::kind($name, (string) ($spec['kind'] ?? ''));
        $role = self::writeRole($name, $spec);
        if ($kind === Kind::Collection && isset($spec['template'])) {
            throw new SchemaError("Type '$name': a collection has no template");
        }
        $specFields = $spec['fields'] ?? [];
        $required = $spec['required'] ?? [];
        if ($kind === Kind::Page) {
            if (array_key_exists('slug', $specFields)) {
                throw new SchemaError("Type '$name': 'slug' is added automatically; do not declare it");
            }
            $specFields = ['slug' => ['type' => 'string']] + $specFields;
            $required = array_values(array_unique(['slug', ...$required]));
        }
        if ($kind !== Kind::Singleton) {
            self::refuseAddedFields($name, $specFields);
        }
        $f = self::fields($specFields, "type '$name'", $blockSpecs, $blockSchemas);
        $json = ['$schema' => self::DRAFT] + self::object($f['properties'], $required, "type '$name'");
        return new TypeDef(
            $name,
            $kind,
            $role,
            $kind === Kind::Page ? (string) ($spec['template'] ?? "$name.html.twig") : null,
            $json,
            array_values(array_unique($f['media'])),
            array_values(array_unique($f['md'])),
            array_map(self::fieldType(...), $specFields),
        );
    }

    /** @param array<string, mixed> $specFields */
    private static function refuseAddedFields(string $name, array $specFields): void
    {
        foreach (self::ADDED_FIELDS as $field) {
            if (array_key_exists($field, $specFields)) {
                throw new SchemaError("Type '$name': '$field' is added automatically; do not declare it");
            }
        }
    }

    /** @param array<string, mixed> $spec a field that fields() accepted */
    private static function fieldType(array $spec): string
    {
        if ($spec['type'] !== 'array') {
            return (string) $spec['type'];
        }
        return (isset($spec['items']['blocks']) ? 'block' : (string) $spec['items']['type']) . '[]';
    }

    /**
     * Every reference must point to a declared page or collection type; checked last, so types may be in any order.
     *
     * @param array<string, TypeDef> $types
     * @param array<string, array{schema: array<string, mixed>, media: list<string>, md: list<string>}> $blocks
     */
    private static function checkReferences(array $types, array $blocks): void
    {
        $schemas = [];
        foreach ($blocks as $name => $b) {
            $schemas["Block '$name'"] = $b['schema'];
        }
        foreach ($types as $name => $t) {
            $schemas["Type '$name'"] = $t->jsonSchema;
        }
        foreach ($schemas as $where => $schema) {
            array_walk_recursive($schema, static function (mixed $v, int|string $k) use ($types, $where): void {
                if ($k === 'x-reference' && !in_array(($types[$v] ?? null)?->kind, [Kind::Page, Kind::Collection], true)) {
                    throw new SchemaError("$where: a reference must point to a page or collection type, not '$v'");
                }
            });
        }
    }

    private static function kind(string $name, string $kind): Kind
    {
        if (!in_array($kind, ['page', 'singleton', 'collection'], true)) {
            throw new SchemaError("Type '$name': unknown kind '$kind'");
        }
        return Kind::from($kind);
    }

    /** @param array<string, mixed> $spec */
    private static function writeRole(string $name, mixed $spec): Role
    {
        if (!isset($spec['write_role'])) {
            return Role::Editor;
        }
        // A type is writable by editors or publishers; admins pass every publisher check.
        $role = Role::tryFrom((string) $spec['write_role']);
        return match (true) {
            $role === null => throw new SchemaError("Type '$name': unknown write_role '{$spec['write_role']}'"),
            $role === Role::Admin => throw new SchemaError("Type '$name': write_role must be editor or publisher"),
            default => $role,
        };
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
            'md5' => ['type' => 'string'],
            'alt' => ['type' => 'string'],
            'caption' => ['type' => 'string'],
            'hidden' => ['type' => 'boolean'],
            'store' => ['type' => 'string', 'enum' => ['private']],
        ], "type 'media'", []);
        // variants carries free-form data
        $f['properties']['variants'] = ['type' => 'object'];
        $json = ['$schema' => self::DRAFT] + self::object($f['properties'], ['file', 'mime', 'bytes', 'alt'], "type 'media'");
        // one hash is enough: direct uploads to object storage only know the md5
        $json['anyOf'] = [['required' => ['sha256']], ['required' => ['md5']]];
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
