<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Schema;

use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\FieldError;
use ChatCms\Schema\SchemaRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentValidatorTest extends TestCase
{
    private SchemaRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = SchemaRegistry::fromArray([
            'types' => [
                'page' => ['kind' => 'page', 'template' => 'page.html.twig',
                    'fields' => ['title' => ['type' => 'string', 'maxLength' => 120],
                        'description' => ['type' => 'string', 'maxLength' => 160],
                        'blocks' => ['type' => 'array', 'items' => ['blocks' => ['hero', 'text', 'cta']]]],
                    'required' => ['title', 'description', 'blocks']],
            ],
            'blocks' => [
                'hero' => ['fields' => ['title' => ['type' => 'string'], 'image' => ['type' => 'media']], 'required' => ['title']],
                'text' => ['fields' => ['body' => ['type' => 'markdown']], 'required' => ['body']],
                'cta' => ['fields' => ['label' => ['type' => 'string'], 'href' => ['type' => 'string', 'format' => 'url']], 'required' => ['label', 'href']],
            ],
        ]);
    }

    private function v(array $data, array $media = []): array
    {
        return array_map(
            fn (FieldError $e) => "$e->path: $e->message",
            (new ContentValidator($this->registry))->validate('page', $data, fn (string $id) => in_array($id, $media, true)),
        );
    }

    private function page(array $blocks): array
    {
        return ['slug' => 'a', 'title' => 'T', 'description' => 'D', 'blocks' => $blocks];
    }

    public function test_valid_page_has_no_errors(): void
    {
        self::assertSame([], $this->v($this->page([['type' => 'hero', 'title' => 'Hi', 'image' => 'm_0123456789ab']]), ['m_0123456789ab']));
    }

    public function test_reports_every_problem_with_paths(): void
    {
        $e = $this->v(['slug' => 'a', 'blocks' => [['type' => 'hero']], 'extra' => 1]);
        self::assertContains('/title: is required', $e);
        self::assertContains('/description: is required', $e);
        self::assertContains('/blocks/0/title: is required', $e);
        self::assertContains('/extra: is not allowed', $e);
    }

    public function test_unknown_block_type_is_one_clear_error(): void
    {
        self::assertSame(["/blocks/0: unknown block type 'video'; allowed: hero, text, cta"], $this->v($this->page([['type' => 'video']])));
    }

    public function test_missing_block_type_is_one_clear_error(): void
    {
        self::assertSame(['/blocks/0: missing type; allowed: hero, text, cta'], $this->v($this->page([['title' => 'x']])));
    }

    public function test_missing_media_is_reported(): void
    {
        self::assertSame(["/blocks/0/image: media 'm_0123456789ab' does not exist"], $this->v($this->page([['type' => 'hero', 'title' => 'x', 'image' => 'm_0123456789ab']])));
    }

    public function test_max_length(): void
    {
        self::assertContains('/description: must be at most 160 characters', $this->v(['slug' => 'a', 'title' => 'T', 'description' => str_repeat('x', 161), 'blocks' => []]));
    }

    #[DataProvider('hrefs')]
    public function test_url_fields(string $href, bool $ok): void
    {
        $e = $this->v($this->page([['type' => 'cta', 'label' => 'Go', 'href' => $href]]));
        self::assertSame($ok, $e === [], implode('|', $e));
        if (!$ok) {
            self::assertSame(['/blocks/0/href: must be a link starting with https://, http://, mailto:, tel: or /'], $e);
        }
    }

    public static function hrefs(): array
    {
        return [['https://a.example/x', true], ['/about/', true], ['mailto:a@b.cz', true], ['tel:+420123', true],
            ['javascript:alert(1)', false], ['JaVaScRiPt:alert(1)', false], ['//evil.example', false], ['data:text/html,x', false],
            [' javascript:alert(1)', false], ['about', false], ['/\\evil.example', false], ["/a\nb", false], ['https://a b', false]];
    }

    public function test_wrong_type_message(): void
    {
        self::assertContains('/title: must be a string', $this->v(['slug' => 'a', 'title' => 5, 'description' => 'D', 'blocks' => []]));
    }

    public function test_errors_are_sorted_and_validator_is_reusable(): void
    {
        $v = new ContentValidator($this->registry);
        $data = ['slug' => 'a', 'blocks' => [['type' => 'hero']], 'extra' => 1];
        $a = $v->validate('page', $data, fn () => true);
        $b = $v->validate('page', $data, fn () => true);
        self::assertEquals($a, $b);
        $paths = array_map(fn ($e) => $e->path, $a);
        $sorted = $paths;
        sort($sorted);
        self::assertSame($sorted, $paths);
    }

    public function test_empty_array_becomes_object_where_schema_says_object(): void
    {
        $v = new ContentValidator($this->registry);
        $media = ['file' => 'f.jpg', 'variants' => [], 'mime' => 'image/jpeg', 'bytes' => 1, 'sha256' => 'x', 'alt' => ''];
        self::assertSame([], $v->validate('media', $media, fn () => true));
    }

    public function test_empty_list_stays_a_list(): void
    {
        self::assertSame([], $this->v($this->page([])));
    }

    public function test_nested_object_with_optional_properties_accepts_empty(): void
    {
        $r = SchemaRegistry::fromArray(['types' => ['settings' => ['kind' => 'singleton',
            'fields' => ['meta' => ['type' => 'object', 'fields' => ['a' => ['type' => 'string']]]], 'required' => ['meta']]]]);
        self::assertSame([], (new ContentValidator($r))->validate('settings', ['meta' => []], fn () => true));
    }

    public function test_keyword_messages(): void
    {
        $r = SchemaRegistry::fromArray(['types' => ['s' => ['kind' => 'singleton', 'fields' => [
            'e' => ['type' => 'string', 'enum' => ['a', 'b']],
            'p' => ['type' => 'string', 'pattern' => '^x'],
            'i' => ['type' => 'integer'],
            'o' => ['type' => 'object', 'fields' => []],
            'l' => ['type' => 'array', 'minItems' => 2, 'maxItems' => 3, 'items' => ['type' => 'boolean']],
            'm' => ['type' => 'media'],
        ]]]]);
        $v = fn (array $d) => array_map(fn (FieldError $e) => "$e->path: $e->message", (new ContentValidator($r))->validate('s', $d, fn () => true));
        self::assertSame([
            '/e: must be one of: a, b',
            '/i: must be an integer',
            '/l: must have at least 2 items',
            '/m: has an invalid format',
            '/o: must be an object',
            '/p: has an invalid format',
        ], $v(['e' => 'c', 'p' => 'y', 'i' => 1.5, 'o' => 'x', 'l' => [true], 'm' => 'bad']));
        self::assertSame(['/l: must have at most 3 items', '/l/1: must be a boolean'], $v(['l' => [true, 1, false, true]]));
    }

    public function test_errors_inside_matching_block_only(): void
    {
        self::assertSame(
            ['/blocks/0/extra: is not allowed', '/blocks/0/title: must be a string', '/blocks/1/body: is required'],
            $this->v($this->page([['type' => 'hero', 'title' => 1, 'extra' => 1], ['type' => 'text']])),
        );
    }

    public function test_non_object_block_reports_missing_type(): void
    {
        self::assertSame(['/blocks/0: missing type; allowed: hero, text, cta'], $this->v($this->page(['x'])));
        self::assertSame(['/blocks/0: missing type; allowed: hero, text, cta'], $this->v($this->page([['type' => 5]])));
    }

    private function events(): ContentValidator
    {
        $ref = static fn (string $to): array => ['type' => 'reference', 'to' => $to];
        return new ContentValidator(SchemaRegistry::fromArray([
            'types' => [
                'venue' => ['kind' => 'collection', 'fields' => ['name' => ['type' => 'string']]],
                'person' => ['kind' => 'collection', 'fields' => ['name' => ['type' => 'string']]],
                'event' => ['kind' => 'collection', 'fields' => [
                    'date' => ['type' => 'date'],
                    'venue' => $ref('venue'),
                    'related' => ['type' => 'array', 'items' => $ref('event')],
                    'blocks' => ['type' => 'array', 'items' => ['blocks' => ['place', 'guest']]],
                ]],
            ],
            'blocks' => ['place' => ['fields' => ['who' => $ref('venue')]], 'guest' => ['fields' => ['who' => $ref('person')]]],
        ]));
    }

    /**
     * @param list<string>|null $existing entry keys; null leaves the argument out
     * @return list<string>
     */
    private function eventErrors(array $data, ?array $existing = []): array
    {
        $args = $existing === null ? [] : [static fn (string $type, string $id): bool => in_array("$type/$id", $existing, true)];
        return array_map(static fn (FieldError $e): string => "$e->path: $e->message", $this->events()->validate('event', $data, static fn (): bool => false, ...$args));
    }

    public static function dates(): array
    {
        $bad = '/date: must be a date like 2027-06-12';
        return [
            'a day' => ['2027-06-12', null],
            'leap day' => ['2028-02-29', null],
            'no leap day' => ['2027-02-29', $bad],
            'short' => ['2027-6-1', $bad],
            'with time' => ['2027-06-12T10:00', $bad],
            'newline' => ["2027-06-12\n", $bad],
            'empty' => ['', $bad],
            'word' => ['tomorrow', $bad],
            'number' => [20270612, '/date: must be a string'],
        ];
    }

    #[DataProvider('dates')]
    public function test_dates(mixed $value, ?string $error): void
    {
        self::assertSame($error === null ? [] : [$error], $this->eventErrors(['date' => $value]));
    }

    public function test_references_must_exist(): void
    {
        $have = ['venue/town-hall', 'event/2024'];
        self::assertSame([], $this->eventErrors(['venue' => 'town-hall', 'related' => ['2024']], $have));
        self::assertSame(["/venue: venue 'ghost' does not exist"], $this->eventErrors(['venue' => 'ghost'], $have));
        self::assertSame(["/related/1: event 'ghost' does not exist"], $this->eventErrors(['related' => ['2024', 'ghost']], $have));
        self::assertSame(['/venue: has an invalid format'], $this->eventErrors(['venue' => 'No Such'], $have));
        self::assertSame(["/venue: venue 'town-hall' does not exist"], $this->eventErrors(['venue' => 'town-hall'], null));
    }

    public function test_same_field_in_two_blocks_refers_to_different_types(): void
    {
        $have = ['venue/x', 'person/y'];
        $blocks = static fn (string $place, string $guest): array => ['blocks' => [['type' => 'place', 'who' => $place], ['type' => 'guest', 'who' => $guest]]];
        self::assertSame([], $this->eventErrors($blocks('x', 'y'), $have));
        self::assertSame(["/blocks/0/who: venue 'y' does not exist", "/blocks/1/who: person 'x' does not exist"], $this->eventErrors($blocks('y', 'x'), $have));
    }

    public function test_references_lists_them(): void
    {
        $v = $this->events();
        self::assertSame([
            ['path' => '/venue', 'type' => 'venue', 'id' => 'town-hall'],
            ['path' => '/related/0', 'type' => 'event', 'id' => '2024'],
            ['path' => '/blocks/0/who', 'type' => 'person', 'id' => 'ann'],
        ], $v->references('event', ['venue' => 'town-hall', 'related' => ['2024', 7], 'blocks' => [['type' => 'guest', 'who' => 'ann'], 'junk']]));
        self::assertSame([], $v->references('event', ['related' => 'junk', 'blocks' => null]));
        self::assertSame([], $v->references('event', []));
    }
}
