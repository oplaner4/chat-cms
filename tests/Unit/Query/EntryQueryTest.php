<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Query;

use ChatCms\Query\EntryQuery;
use ChatCms\Query\QueryError;
use ChatCms\Schema\SchemaRegistry;
use ChatCms\Schema\TypeDef;
use ChatCms\Tests\Support\EventsSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryQueryTest extends TestCase
{
    private const array ROWS = [
        'd' => ['title' => 'zebra', 'date' => '2027-12-31', 'price' => 9, 'free' => true, 'tags' => ['rock']],
        'b' => ['title' => 'Čapek', 'date' => '2027-01-01', 'price' => 10.0, 'free' => false, 'venue' => 'hall', 'tags' => ['jazz', 'rock']],
        'c' => ['title' => 'apple', 'date' => '2026-12-31', 'venue' => 'hall', 'seats' => 5],
        'a' => ['title' => 'Dvořák', 'date' => '2027-01-01', 'price' => 100],
        '2024' => ['title' => 'Apple', 'date' => '2028-01-01'],
    ];

    private static function type(): TypeDef
    {
        $schema = EventsSchema::array();
        $schema['types']['event']['fields'] += ['free' => ['type' => 'boolean'], 'seats' => ['type' => 'integer']];
        return SchemaRegistry::fromArray($schema)->type('event');
    }

    /** @return array{rows: list<array>, total: int} */
    private function run_(array $options, bool $intl = true, array $rows = self::ROWS): array
    {
        $list = [];
        foreach ($rows as $id => $data) {
            $list[] = ['id' => (string) $id, 'data' => $data, 'extra' => "x$id"];
        }
        return EntryQuery::from(self::type(), $options, $intl)->apply($list);
    }

    /** @return list<string> */
    private function ids(array $options, bool $intl = true): array
    {
        return array_column($this->run_($options, $intl)['rows'], 'id');
    }

    public function test_default_order_is_by_id_and_rows_stay_whole(): void
    {
        $r = $this->run_([]);
        self::assertSame(['2024', 'a', 'b', 'c', 'd'], array_column($r['rows'], 'id'));
        self::assertSame(5, $r['total']);
        self::assertSame(['id' => '2024', 'data' => self::ROWS['2024'], 'extra' => 'x2024'], $r['rows'][0]);
        self::assertSame($r, $this->run_(['where' => null, 'sort' => null, 'limit' => null, 'offset' => null]));
        self::assertSame($r, $this->run_(['where' => [], 'sort' => []]));
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function filters(): array
    {
        return [
            'text is exact' => [['title' => 'apple'], ['c']],
            'int matches float' => [['price' => 10], ['b']],
            'float matches int' => [['price' => 9.0], ['d']],
            'integer' => [['seats' => 5], ['c']],
            'false is not missing' => [['free' => false], ['b']],
            'list contains' => [['tags' => 'rock'], ['b', 'd']],
            'reference' => [['venue' => 'hall'], ['b', 'c']],
            'date' => [['date' => '2027-01-01'], ['a', 'b']],
            'both' => [['venue' => 'hall', 'date' => '2027-01-01'], ['b']],
            'range includes the ends' => [['date' => ['from' => '2027-01-01', 'to' => '2027-12-31']], ['a', 'b', 'd']],
            'from' => [['date' => ['from' => '2027-12-31']], ['2024', 'd']],
            'number range skips missing' => [['price' => ['to' => 10]], ['b', 'd']],
            'integer range' => [['seats' => ['from' => 5]], ['c']],
            'no match' => [['title' => 'nope'], []],
        ];
    }

    #[DataProvider('filters')]
    public function test_where(array $where, array $ids): void
    {
        self::assertSame($ids, $this->ids(['where' => $where]));
        self::assertSame(count($ids), $this->run_(['where' => $where])['total']);
    }

    /** @return array<string, array{mixed, list<string>}> */
    public static function orders(): array
    {
        return [
            'date, ties by id' => ['date', ['c', 'a', 'b', 'd', '2024']],
            'date descending, ties still by id' => ['-date', ['2024', 'd', 'a', 'b', 'c']],
            'two fields' => [['-date', '-price'], ['2024', 'd', 'a', 'b', 'c']],
            'two fields, other way' => [['-date', 'price'], ['2024', 'd', 'b', 'a', 'c']],
            'numbers, missing last' => ['price', ['d', 'b', 'a', '2024', 'c']],
            'numbers descending, missing last' => ['-price', ['a', 'b', 'd', '2024', 'c']],
            'false first' => ['free', ['b', 'd', '2024', 'a', 'c']],
            'id descending' => ['-_id', ['d', 'c', 'b', 'a', '2024']],
        ];
    }

    #[DataProvider('orders')]
    public function test_sort(mixed $sort, array $ids): void
    {
        self::assertSame($ids, $this->ids(['sort' => $sort]));
    }

    public function test_text_sorts_by_letters_with_intl(): void
    {
        if (!class_exists(\Collator::class)) {
            self::markTestSkipped('needs ext-intl');
        }
        // apple and Apple are equal, so their ids decide
        self::assertSame(['2024', 'c', 'b', 'a', 'd'], $this->ids(['sort' => 'title']));
        self::assertSame(['d', 'a', 'b', '2024', 'c'], $this->ids(['sort' => '-title']));
    }

    public function test_text_sorts_accents_after_z_without_intl(): void
    {
        self::assertSame(['2024', 'c', 'd', 'b'], array_values(array_diff($this->ids(['sort' => 'title'], false), ['a'])));
    }

    public function test_limit_and_offset(): void
    {
        self::assertSame(['a', 'b'], $this->ids(['limit' => 2, 'offset' => 1]));
        self::assertSame(['d'], $this->ids(['offset' => 4]));
        self::assertSame(['rows' => [], 'total' => 5], $this->run_(['limit' => 0]));
        self::assertSame(['rows' => [], 'total' => 5], $this->run_(['offset' => 5]));
        self::assertSame(5, $this->run_(['limit' => 2])['total']);
    }

    public function test_values_that_do_not_fit_the_schema_count_as_missing(): void
    {
        $rows = ['a' => ['price' => 'many', 'tags' => 'rock', 'date' => 5], 'b' => ['price' => 1, 'tags' => ['rock', 7], 'date' => '2027-01-01']];
        $ids = fn (array $o): array => array_column($this->run_($o, true, $rows)['rows'], 'id');
        self::assertSame(['b', 'a'], $ids(['sort' => '-price']));
        self::assertSame(['b'], $ids(['where' => ['tags' => 'rock']]));
        self::assertSame(['b'], $ids(['where' => ['date' => ['from' => '0001-01-01']]]));
    }

    /** @return list<array{array<string, mixed>, string}> */
    public static function mistakes(): array
    {
        $date = 'must be a date like 2027-06-12';
        $only = 'from and to work only for date, number and integer fields';
        return [
            [['order' => 'date'], '/order: is not an option; use where, sort, limit or offset'],
            [['where' => 'x'], '/where: must be an object'],
            [['where' => ['dat' => 'x']], "/where/dat: is not a field of 'event'"],
            [['where' => ['body' => 'x']], '/where/body: cannot be filtered (markdown)'],
            [['where' => ['price' => '10']], '/where/price: must be a number'],
            [['where' => ['seats' => '10']], '/where/seats: must be a number'],
            [['where' => ['free' => 1]], '/where/free: must be a boolean'],
            [['where' => ['title' => null]], '/where/title: must be a string'],
            [['where' => ['tags' => 5]], '/where/tags: must be a string'],
            [['where' => ['date' => 'today']], "/where/date: $date"],
            [['where' => ['date' => ['from' => 'today']]], "/where/date/from: $date"],
            [['where' => ['price' => ['to' => 'x']]], '/where/price/to: must be a number'],
            [['where' => ['date' => []]], '/where/date: must have from, to or both'],
            [['where' => ['date' => ['since' => '2027-01-01']]], '/where/date: must have from, to or both'],
            [['where' => ['date' => ['from' => '2027-01-01', 'till' => 'x']]], '/where/date: must have from, to or both'],
            [['where' => ['title' => ['from' => 'a']]], "/where/title: $only"],
            [['where' => ['tags' => ['rock']]], "/where/tags: $only"],
            [['sort' => 'dat'], "/sort: 'dat' is not a field of 'event'"],
            [['sort' => ['date', '-dat']], "/sort: 'dat' is not a field of 'event'"],
            [['sort' => 'tags'], "/sort: 'tags' cannot be sorted (string[])"],
            [['sort' => 'venue'], "/sort: 'venue' cannot be sorted (reference)"],
            [['sort' => 5], '/sort: must be a field name or a list of field names'],
            [['sort' => [5]], '/sort: must be a field name or a list of field names'],
            [['limit' => -1], '/limit: must be a whole number, 0 or more'],
            [['offset' => '2'], '/offset: must be a whole number, 0 or more'],
        ];
    }

    #[DataProvider('mistakes')]
    public function test_mistakes(array $options, string $message): void
    {
        try {
            $this->run_($options);
            self::fail('expected QueryError');
        } catch (QueryError $e) {
            self::assertSame($message, $e->getMessage());
            self::assertSame($message, "$e->option: $e->problem");
        }
    }
}
