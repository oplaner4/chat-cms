<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Schema;

use ChatCms\Error\SchemaError;
use ChatCms\Error\UnknownType;
use ChatCms\Role;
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
            'collection kind' => [['types' => ['post' => ['kind' => 'collection', 'fields' => []]], 'blocks' => []], "kind 'collection' is not supported in this version"],
            'unknown kind' => [['types' => ['x' => ['kind' => 'weird', 'fields' => []]], 'blocks' => []], "unknown kind 'weird'"],
            'unknown block' => [['types' => ['page' => ['kind' => 'page', 'fields' => ['blocks' => ['type' => 'array', 'items' => ['blocks' => ['ghost']]]]]], 'blocks' => []], "unknown block 'ghost'"],
            'reserved media' => [['types' => ['media' => ['kind' => 'singleton', 'fields' => []]], 'blocks' => []], "'media' is a built-in type"],
            'bad field type' => [['types' => ['s' => ['kind' => 'singleton', 'fields' => ['a' => ['type' => 'html']]]], 'blocks' => []], "unknown field type 'html'"],
            'slug declared' => [['types' => ['page' => ['kind' => 'page', 'fields' => ['slug' => ['type' => 'string']]]], 'blocks' => []], "'slug' is added automatically"],
            'bad write role' => [['types' => ['s' => ['kind' => 'singleton', 'write_role' => 'admin', 'fields' => []]], 'blocks' => []], "unknown write_role 'admin'"],
            'bad type name' => [['types' => ['Bad_Name' => ['kind' => 'singleton', 'fields' => []]], 'blocks' => []], 'Bad_Name'],
            'bad block name' => [['types' => [], 'blocks' => ['bad-name' => ['fields' => []]]], 'bad-name'],
        ];
    }
}
