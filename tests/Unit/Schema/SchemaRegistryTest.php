<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Schema;

use ChatCms\Error\SchemaError;
use ChatCms\Error\UnknownType;
use ChatCms\Role;
use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\Kind;
use ChatCms\Schema\SchemaRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SchemaRegistryTest extends TestCase
{
    private function demo(): array
    {
        return [
            'types' => [
                'page' => ['kind' => 'page', 'template' => 'page.html.twig',
                    'fields' => ['title' => ['type' => 'string', 'maxLength' => 120],
                        'description' => ['type' => 'string', 'maxLength' => 160],
                        'blocks' => ['type' => 'array', 'items' => ['blocks' => ['hero', 'text']]]],
                    'required' => ['title', 'description', 'blocks']],
                'settings' => ['kind' => 'singleton', 'fields' => ['siteName' => ['type' => 'string']], 'required' => ['siteName']],
                'guidelines' => ['kind' => 'singleton', 'write_role' => 'publisher', 'fields' => ['text' => ['type' => 'markdown']], 'required' => ['text']],
            ],
            'blocks' => [
                'hero' => ['fields' => ['title' => ['type' => 'string'], 'image' => ['type' => 'media']], 'required' => ['title']],
                'text' => ['fields' => ['body' => ['type' => 'markdown']], 'required' => ['body']],
            ],
        ];
    }

    public function test_builds_types_with_defaults(): void
    {
        $r = SchemaRegistry::fromArray($this->demo());
        self::assertSame(Kind::Page, $r->type('page')->kind);
        self::assertSame(Role::Editor, $r->type('page')->writeRole);
        self::assertSame(Role::Publisher, $r->type('guidelines')->writeRole);
        self::assertSame(Kind::Media, $r->type('media')->kind);
        self::assertSame(['hero', 'text'], $r->blockTypes());
        self::assertSame(['page', 'settings', 'guidelines', 'media'], array_map(fn ($t) => $t->name, $r->types()));
        self::assertSame('page.html.twig', $r->type('page')->template);
        self::assertNull($r->type('settings')->template);
    }

    /** @return array<string, array{0: array<string,mixed>, 1: bool}> */
    public static function mediaHashes(): array
    {
        return [
            'md5 only' => [['md5' => str_repeat('a', 32)], true],
            'sha256 only' => [['sha256' => str_repeat('a', 64)], true],
            'both' => [['md5' => str_repeat('a', 32), 'sha256' => str_repeat('a', 64)], true],
            'neither' => [[], false],
        ];
    }

    /** @param array<string,mixed> $hashes */
    #[DataProvider('mediaHashes')]
    public function test_schema_requires_one_hash(array $hashes, bool $valid): void
    {
        $data = ['file' => 'm_aaaaaaaaaaaa/a.pdf', 'mime' => 'application/pdf', 'bytes' => 5, 'alt' => 'x'] + $hashes;
        $errors = (new ContentValidator(SchemaRegistry::fromArray($this->demo())))->validate('media', $data, fn () => true);
        self::assertSame($valid, $errors === []);
    }

    public function test_page_schema_requires_slug_and_closes_objects(): void
    {
        $s = SchemaRegistry::fromArray($this->demo())->type('page')->jsonSchema;
        self::assertSame('https://json-schema.org/draft/2020-12/schema', $s['$schema']);
        self::assertContains('slug', $s['required']);
        self::assertFalse($s['additionalProperties']);
        $hero = $s['properties']['blocks']['items']['oneOf'][0];
        self::assertArrayNotHasKey('$schema', $hero);
        self::assertSame('hero', $hero['properties']['type']['const']);
        self::assertContains('type', $hero['required']);
        self::assertFalse($hero['additionalProperties']);
        self::assertSame('^m_[0-9a-f]{12}$', $hero['properties']['image']['pattern']);
    }

    public function test_records_media_and_markdown_paths(): void
    {
        $t = SchemaRegistry::fromArray($this->demo())->type('page');
        self::assertSame(['/blocks/*/image'], $t->mediaPaths);
        self::assertSame(['/blocks/*/body'], $t->markdownPaths);
    }

    public function test_paths_recurse_through_nested_objects_and_arrays(): void
    {
        $r = SchemaRegistry::fromArray(['types' => ['page' => ['kind' => 'page', 'fields' => [
            'blocks' => ['type' => 'array', 'items' => ['blocks' => ['columns']]],
            'meta' => ['type' => 'object', 'fields' => ['og' => ['type' => 'media']]],
        ]]], 'blocks' => ['columns' => ['fields' => ['columns' => ['type' => 'array', 'items' => ['type' => 'object', 'fields' => ['body' => ['type' => 'markdown']]]]]]]]);
        $t = $r->type('page');
        self::assertSame(['/blocks/*/columns/*/body'], $t->markdownPaths);
        self::assertSame(['/meta/og'], $t->mediaPaths);
    }

    public function test_empty_fields_encode_as_json_object(): void
    {
        $r = SchemaRegistry::fromArray(['types' => ['s' => ['kind' => 'singleton', 'fields' => []]], 'blocks' => ['b' => ['fields' => []]]]);
        $json = json_encode($r->describe());
        self::assertStringContainsString('"properties":{}', json_encode($r->type('s')->jsonSchema));
        $back = json_decode($json);
        self::assertIsObject($back->types->s->schema->properties);
        self::assertIsObject($back->blocks->b->properties);
        self::assertSame('b', $back->blocks->b->properties->type->const);
    }

    public function test_describe(): void
    {
        $d = SchemaRegistry::fromArray($this->demo())->describe();
        self::assertSame(['page', 'settings', 'guidelines', 'media'], array_keys($d['types']));
        self::assertSame('publisher', $d['types']['guidelines']['write_role']);
        self::assertSame('media', $d['types']['media']['kind']);
        self::assertSame('hero', $d['blocks']['hero']['properties']['type']['const']);
    }

    public function test_unknown_type_throws(): void
    {
        $this->expectException(UnknownType::class);
        SchemaRegistry::fromArray($this->demo())->type('nope');
    }

    public function test_from_file(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'schema');
        file_put_contents($f, '<?php return ' . var_export($this->demo(), true) . ';');
        self::assertSame(['hero', 'text'], SchemaRegistry::fromFile($f)->blockTypes());
        unlink($f);
        $this->expectException(SchemaError::class);
        SchemaRegistry::fromFile($f);
    }

    #[DataProvider('broken')]
    public function test_rejects_broken_schema(array $schema, string $messagePart): void
    {
        try {
            SchemaRegistry::fromArray($schema);
            self::fail('expected SchemaError');
        } catch (SchemaError $e) {
            self::assertStringContainsString($messagePart, $e->getMessage());
        }
    }

    public static function broken(): array
    {
        return [
            'unknown kind' => [['types' => ['x' => ['kind' => 'weird', 'fields' => []]], 'blocks' => []], "unknown kind 'weird'"],
            'unknown block' => [['types' => ['page' => ['kind' => 'page', 'fields' => ['blocks' => ['type' => 'array', 'items' => ['blocks' => ['ghost']]]]]], 'blocks' => []], "unknown block 'ghost'"],
            'reserved media' => [['types' => ['media' => ['kind' => 'singleton', 'fields' => []]], 'blocks' => []], "'media' is a built-in type"],
            'bad field type' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'html']]]], 'blocks' => []], "unknown field type 'html'"],
            'slug declared' => [['types' => ['page' => ['kind' => 'page', 'fields' => ['slug' => ['type' => 'string']]]], 'blocks' => []], "'slug' is added automatically"],
            'bad write role' => [['types' => ['s' => ['kind' => 'singleton', 'write_role' => 'admin', 'fields' => []]], 'blocks' => []], "Type 's': write_role must be editor or publisher"],
            'bad type name' => [['types' => ['Bad_Name' => ['kind' => 'singleton', 'fields' => []]], 'blocks' => []], 'Bad_Name'],
            'bad block name' => [['types' => [], 'blocks' => ['bad-name' => ['fields' => []]]], 'bad-name'],
        ];
    }

    #[DataProvider('brokenExact')]
    public function test_broken_schema_messages_are_exact(array $schema, string $message): void
    {
        try {
            SchemaRegistry::fromArray($schema);
            self::fail('expected SchemaError');
        } catch (SchemaError $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    public static function brokenExact(): array
    {
        return [
            'bad type name' => [['types' => ['Bad_Name' => ['kind' => 'singleton']]], "Invalid type name 'Bad_Name'"],
            'bad block name' => [['blocks' => ['bad-name' => []]], "Invalid block name 'bad-name'"],
            'missing kind' => [['types' => ['x' => []]], "Type 'x': unknown kind ''"],
            'unknown format' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'string', 'format' => 'email']]]]], "type 's', field 'a': unknown format 'email'"],
            'array without items' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'array']]]]], "type 's', field 'a': array needs 'items'"],
            'nested item without items' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'array', 'items' => ['type' => 'array']]]]]], "type 's', field 'a' items: array needs 'items'"],
            'nested blocks' => [['types' => [], 'blocks' => ['outer' => ['fields' => ['inner' => ['type' => 'array', 'items' => ['blocks' => ['outer']]]]]]], "block 'outer', field 'inner': block 'outer' cannot be used here (blocks cannot nest)"],
            'unknown block in block' => [['types' => [], 'blocks' => ['outer' => ['fields' => ['inner' => ['type' => 'array', 'items' => ['blocks' => ['ghost']]]]]]], "block 'outer', field 'inner': unknown block 'ghost'"],
            'block required undeclared' => [['blocks' => ['b' => ['fields' => [], 'required' => ['x']]]], "block 'b': required field 'x' is not declared"],
            'type required undeclared' => [['types' => ['s' => ['kind' => 'singleton', 'required' => ['x']]]], "type 's': required field 'x' is not declared"],
            'object required undeclared' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['o' => ['type' => 'object', 'required' => ['x']]]]]], "type 's', field 'o': required field 'x' is not declared"],
            'missing field type' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => []]]]], "type 's', field 'a': unknown field type ''"],
            'unknown item type' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'array', 'items' => ['type' => 'html']]]]]], "type 's', field 'a' items: unknown field type 'html'"],
            'block name checked before type' => [['types' => ['media' => ['kind' => 'page']], 'blocks' => ['Bad' => []]], "Invalid block name 'Bad'"],
            'collection template' => [['types' => ['p' => ['kind' => 'collection', 'template' => 'p.html.twig']]], "Type 'p': a collection has no template"],
            'reference without to' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'reference']]]]], "type 's', field 'a': reference needs 'to'"],
            'reference to unknown type' => [['types' => ['p' => ['kind' => 'collection', 'fields' => ['a' => ['type' => 'reference', 'to' => 'ghost']]]]], "Type 'p': a reference must point to a page or collection type, not 'ghost'"],
            'reference to singleton' => [['types' => ['p' => ['kind' => 'collection', 'fields' => ['a' => ['type' => 'reference', 'to' => 's']]], 's' => ['kind' => 'singleton']]], "Type 'p': a reference must point to a page or collection type, not 's'"],
            'reference to media' => [['types' => ['p' => ['kind' => 'collection', 'fields' => ['a' => ['type' => 'array', 'items' => ['type' => 'reference', 'to' => 'media']]]]]], "Type 'p': a reference must point to a page or collection type, not 'media'"],
            'reference in an unused block' => [['types' => [], 'blocks' => ['b' => ['fields' => ['a' => ['type' => 'reference', 'to' => 'ghost']]]]], "Block 'b': a reference must point to a page or collection type, not 'ghost'"],
            'reserved name in a collection' => [['types' => ['p' => ['kind' => 'collection', 'fields' => ['_id' => ['type' => 'string']]]]], "Type 'p': '_id' is added automatically; do not declare it"],
            'reserved name in a page' => [['types' => ['p' => ['kind' => 'page', 'fields' => ['_url' => ['type' => 'string']]]]], "Type 'p': '_url' is added automatically; do not declare it"],
            'write_role before slug' => [['types' => ['p' => ['kind' => 'page', 'write_role' => 'nope', 'fields' => ['slug' => ['type' => 'string']]]]], "Type 'p': unknown write_role 'nope'"],
        ];
    }

    public function test_collection_with_dates_and_references(): void
    {
        $r = SchemaRegistry::fromArray(['types' => [
            'event' => ['kind' => 'collection', 'write_role' => 'publisher', 'fields' => [
                'date' => ['type' => 'date'],
                'venue' => ['type' => 'reference', 'to' => 'venue'],   // declared below: order does not matter
                'related' => ['type' => 'array', 'items' => ['type' => 'reference', 'to' => 'event']],
                'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'fields' => []]],
                'text' => ['type' => 'markdown'],
            ], 'required' => ['date']],
            'venue' => ['kind' => 'collection', 'fields' => ['name' => ['type' => 'string']]],
        ]]);
        $t = $r->type('event');
        self::assertSame(Kind::Collection, $t->kind);
        self::assertSame(Role::Publisher, $t->writeRole);
        self::assertNull($t->template);
        self::assertSame(['date' => 'date', 'venue' => 'reference', 'related' => 'reference[]', 'rows' => 'object[]', 'text' => 'markdown'], $t->fieldTypes);
        self::assertSame(['type' => 'string', 'format' => 'date', 'description' => 'A date, YYYY-MM-DD'], $t->jsonSchema['properties']['date']);
        self::assertSame(['type' => 'string', 'pattern' => '^[a-z0-9-]{1,64}$', 'x-reference' => 'venue', 'description' => "The id of an entry of type 'venue'"], $t->jsonSchema['properties']['venue']);
        self::assertSame('collection', $r->describe()['types']['event']['kind']);
    }

    public function test_a_field_named_like_the_reference_marker_is_no_reference(): void
    {
        $t = SchemaRegistry::fromArray(['types' => ['s' => ['kind' => 'singleton', 'fields' => ['x-reference' => ['type' => 'string']]]]])->type('s');
        self::assertSame(['x-reference' => 'string'], $t->fieldTypes);
    }

    public function test_page_field_types_include_slug_and_blocks(): void
    {
        self::assertSame(
            ['slug' => 'string', 'title' => 'string', 'description' => 'string', 'blocks' => 'block[]'],
            SchemaRegistry::fromArray($this->demo())->type('page')->fieldTypes,
        );
    }

    public function test_every_field_option_maps_to_json_schema(): void
    {
        $r = SchemaRegistry::fromArray(['types' => ['p' => ['kind' => 'page', 'write_role' => 'publisher', 'fields' => [
            's' => ['type' => 'string', 'maxLength' => 5, 'pattern' => '^a', 'enum' => ['a', 'ab'], 'format' => 'url', 'ignored' => 1],
            'path' => ['type' => 'string', 'format' => 'path'],
            'n' => ['type' => 'number', 'maxLength' => 3],
            'i' => ['type' => 'integer'],
            'b' => ['type' => 'boolean'],
            'm' => ['type' => 'media'],
            'md' => ['type' => 'markdown'],
            'o' => ['type' => 'object', 'fields' => ['x' => ['type' => 'media'], 'y' => ['type' => 'markdown']], 'required' => ['x']],
            'list' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => ['type' => 'media']],
            'nested' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'markdown']]],
            'blocks' => ['type' => 'array', 'maxItems' => 2, 'items' => ['blocks' => ['a', 'b']]],
        ], 'required' => ['s', 's']]], 'blocks' => [
            'a' => ['fields' => ['img' => ['type' => 'media'], 'body' => ['type' => 'markdown']], 'required' => ['type', 'img']],
            'b' => ['fields' => ['o' => ['type' => 'object', 'fields' => ['m' => ['type' => 'media'], 'm2' => ['type' => 'media']]]]],
        ]]);
        $t = $r->type('p');
        self::assertSame('p.html.twig', $t->template);
        self::assertSame(Role::Publisher, $t->writeRole);
        self::assertSame(['/m', '/o/x', '/list/*', '/blocks/*/img', '/blocks/*/o/m', '/blocks/*/o/m2'], $t->mediaPaths);
        self::assertSame(['/md', '/o/y', '/nested/*/*', '/blocks/*/body'], $t->markdownPaths);
        $blockA = ['type' => 'object', 'properties' => ['type' => ['const' => 'a'], 'img' => ['type' => 'string', 'pattern' => '^m_[0-9a-f]{12}$'], 'body' => ['type' => 'string', 'maxLength' => 50000]], 'required' => ['type', 'img'], 'additionalProperties' => false];
        $mediaStr = ['type' => 'string', 'pattern' => '^m_[0-9a-f]{12}$'];
        $blockB = ['type' => 'object', 'properties' => ['type' => ['const' => 'b'], 'o' => ['type' => 'object', 'properties' => ['m' => $mediaStr, 'm2' => $mediaStr], 'required' => [], 'additionalProperties' => false]], 'required' => ['type'], 'additionalProperties' => false];
        self::assertSame([
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'type' => 'object',
            'properties' => [
                'slug' => ['type' => 'string'],
                's' => ['type' => 'string', 'maxLength' => 5, 'pattern' => '^a', 'enum' => ['a', 'ab'], 'format' => 'url'],
                'path' => ['type' => 'string', 'format' => 'path'],
                'n' => ['type' => 'number'],
                'i' => ['type' => 'integer'],
                'b' => ['type' => 'boolean'],
                'm' => $mediaStr,
                'md' => ['type' => 'string', 'maxLength' => 50000],
                'o' => ['type' => 'object', 'properties' => ['x' => $mediaStr, 'y' => ['type' => 'string', 'maxLength' => 50000]], 'required' => ['x'], 'additionalProperties' => false],
                'list' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 3, 'items' => $mediaStr],
                'nested' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 50000]]],
                'blocks' => ['type' => 'array', 'maxItems' => 2, 'items' => ['oneOf' => [$blockA, $blockB]]],
            ],
            'required' => ['slug', 's'],
            'additionalProperties' => false,
        ], $t->jsonSchema);
        self::assertSame(['a' => $blockA, 'b' => $blockB], $r->describe()['blocks']);
    }

    public function test_singleton_keeps_required_and_has_no_template(): void
    {
        $t = SchemaRegistry::fromArray(['types' => ['s' => ['kind' => 'singleton', 'template' => 'x.twig', 'fields' => ['a' => ['type' => 'string']], 'required' => ['a', 'a']]]])->type('s');
        self::assertNull($t->template);
        self::assertSame(['a', 'a'], $t->jsonSchema['required']);
        self::assertSame([], $t->mediaPaths);
    }
}
