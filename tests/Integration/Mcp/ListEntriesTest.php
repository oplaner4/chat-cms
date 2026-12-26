<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\EventsSchema;
use ChatCms\Tests\Support\McpHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ListEntriesTest extends TestCase
{
    private McpHarness $h;

    protected function setUp(): void
    {
        $this->h = McpHarness::create(types: EventsSchema::types());
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    private function event(string $id, array $data = []): void
    {
        $this->h->app->draft->save(Actors::editor(), 'event', $id, $data + ['title' => "Event $id", 'date' => '2027-01-01'], null);
    }

    /** @return array<string, mixed> */
    private function list(array $args): array
    {
        $r = $this->h->call('list_entries', $args);
        self::assertFalse($r['is_error'], $r['text']);
        return $r['structured'];
    }

    public function test_default_is_cut_at_100(): void
    {
        for ($i = 1; $i <= 105; $i++) {
            $this->event(sprintf('e%03d', $i));
        }
        $first = $this->list(['type' => 'event']);
        self::assertCount(100, $first['entries']);
        self::assertSame(105, $first['total']);
        self::assertSame(100, $first['next_offset']);
        self::assertSame(['key', 'type', 'id', 'version', 'changed', 'last_by', 'slug'], array_keys($first['entries'][0]));
        self::assertSame('event/e001', $first['entries'][0]['key']);
        $second = $this->list(['type' => 'event', 'offset' => 100]);
        self::assertSame(['e101', 'e102', 'e103', 'e104', 'e105'], array_column($second['entries'], 'id'));
        self::assertSame(105, $second['total']);
        self::assertNull($second['next_offset']);
        self::assertNull($this->list(['type' => 'event', 'limit' => 5, 'offset' => 100])['next_offset'], 'the last page is exactly full');
        self::assertCount(105, $this->list(['type' => 'event', 'limit' => 200])['entries']);
    }

    public function test_where_sort_and_fields(): void
    {
        $this->event('old', ['date' => '2026-01-01']);
        $this->event('jazz', ['date' => '2027-05-01', 'tags' => ['jazz', 'open air'], 'price' => 5]);
        $this->event('fair', ['date' => '2027-06-01']);
        $this->event('ball', ['date' => '2027-02-01']);
        $r = $this->list(['type' => 'event', 'where' => ['date' => ['from' => '2027-01-01']], 'sort' => '-date', 'fields' => ['title', 'date', 'tags'], 'limit' => 2]);
        self::assertSame(['fair', 'jazz'], array_column($r['entries'], 'id'));
        self::assertSame(3, $r['total']);
        self::assertSame(2, $r['next_offset']);
        self::assertSame(['title' => 'Event fair', 'date' => '2027-06-01'], (array) $r['entries'][0]['data']);
        self::assertSame(['title' => 'Event jazz', 'date' => '2027-05-01', 'tags' => ['jazz', 'open air']], (array) $r['entries'][1]['data']);
        $none = $this->list(['type' => 'event', 'where' => ['title' => 'Event old'], 'fields' => ['price']]);
        self::assertStringContainsString('"data":{}', (string) json_encode($none));
        self::assertSame(['jazz', 'ball', 'fair', 'old'], array_column($this->list(['type' => 'event', 'sort' => ['price', 'title']])['entries'], 'id'));
    }

    public function test_pages_can_be_filtered_too(): void
    {
        $r = $this->list(['type' => 'page', 'where' => ['slug' => 'about'], 'fields' => ['title']]);
        self::assertSame(['about'], array_column($r['entries'], 'id'));
        self::assertSame('about', $r['entries'][0]['slug']);
        self::assertSame(['title' => 'About'], (array) $r['entries'][0]['data']);
    }

    public function test_long_strings_are_cut(): void
    {
        $long = str_repeat('a', 199) . 'ž' . str_repeat('b', 50);
        $this->event('a', ['title' => $long, 'tags' => [$long, str_repeat('c', 200)]]);
        $data = (array) $this->list(['type' => 'event', 'fields' => ['title', 'tags']])['entries'][0]['data'];
        $cut = str_repeat('a', 199) . 'ž…';
        self::assertSame(['title' => $cut, 'tags' => [$cut, str_repeat('c', 200)]], $data);
    }

    public function test_paging_without_a_type(): void
    {
        $all = array_column($this->list([])['entries'], 'key');
        self::assertGreaterThan(3, count($all));
        $r = $this->list(['limit' => 2, 'offset' => 1]);
        self::assertSame(array_slice($all, 1, 2), array_column($r['entries'], 'key'));
        self::assertSame(count($all), $r['total']);
        self::assertSame(3, $r['next_offset']);
    }

    /** @return list<array{array<string, mixed>, string, string}> */
    public static function refused(): array
    {
        $media = 'cannot be used with media; use list_media';
        return [
            [['where' => ['title' => 'x']], '/where', 'needs type'],
            [['sort' => 'title'], '/sort', 'needs type'],
            [['fields' => ['title']], '/fields', 'needs type'],
            [['type' => 'media', 'where' => ['alt' => 'x']], '/where', $media],
            [['type' => 'media', 'sort' => 'alt'], '/sort', $media],
            [['type' => 'media', 'fields' => ['alt']], '/fields', $media],
            [['type' => 'event', 'fields' => ['body']], '/fields/0', 'cannot be listed (markdown); use get_entry'],
            [['type' => 'page', 'fields' => ['blocks']], '/fields/0', 'cannot be listed (block[]); use get_entry'],
            [['type' => 'event', 'fields' => ['title', 'nope']], '/fields/1', "is not a field of 'event'"],
            [['type' => 'event', 'fields' => [5]], '/fields/0', 'must be a string'],
            [['type' => 'event', 'where' => ['dat' => 'x']], '/where/dat', "is not a field of 'event'"],
            [['type' => 'event', 'sort' => 'nope'], '/sort', "'nope' is not a field of 'event'"],
            [['limit' => 0], '/limit', 'must be between 1 and 200'],
            [['limit' => 201], '/limit', 'must be between 1 and 200'],
            [['offset' => -1], '/offset', 'must not be negative'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refused(array $args, string $path, string $message): void
    {
        $r = $this->h->call('list_entries', $args);
        self::assertTrue($r['is_error']);
        self::assertSame('ValidationFailed', $r['structured']['error']);
        self::assertSame([['path' => $path, 'message' => $message]], $r['structured']['details']['errors']);
    }
}
