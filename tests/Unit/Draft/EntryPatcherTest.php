<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Draft;

use ChatCms\Draft\EntryPatcher;
use ChatCms\Error\ValidationFailed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryPatcherTest extends TestCase
{
    private array $d = ['title' => 'T', 'blocks' => [['type' => 'a'], ['type' => 'b'], ['type' => 'c']]];

    public function test_set_field_and_nested(): void
    {
        $r = EntryPatcher::apply($this->d, [['op' => 'set', 'path' => '/title', 'value' => 'X'], ['op' => 'set', 'path' => '/blocks/1/title', 'value' => 'Y']]);
        self::assertSame('X', $r['title']);
        self::assertSame('Y', $r['blocks'][1]['title']);
        self::assertSame('T', $this->d['title']);
    }

    public function test_block_ops(): void
    {
        $t = fn (array $ops) => array_column(EntryPatcher::apply($this->d, $ops)['blocks'], 'type');
        self::assertSame(['a', 'x', 'b', 'c'], $t([['op' => 'insert_block', 'index' => 1, 'block' => ['type' => 'x']]]));
        self::assertSame(['a', 'b', 'c', 'x'], $t([['op' => 'insert_block', 'index' => 3, 'block' => ['type' => 'x']]]));
        self::assertSame(['a', 'x', 'c'], $t([['op' => 'replace_block', 'index' => 1, 'block' => ['type' => 'x']]]));
        self::assertSame(['a', 'c'], $t([['op' => 'remove_block', 'index' => 1]]));
        self::assertSame(['b', 'c', 'a'], $t([['op' => 'move_block', 'from' => 0, 'to' => 2]]));
        self::assertSame(['c', 'a'], $t([['op' => 'remove_block', 'index' => 1], ['op' => 'move_block', 'from' => 1, 'to' => 0]]));
    }

    public function test_result_keeps_blocks_a_list(): void
    {
        self::assertTrue(array_is_list(EntryPatcher::apply($this->d, [['op' => 'remove_block', 'index' => 0]])['blocks']));
    }

    public function test_unset_new_key_and_pointer_escapes(): void
    {
        $r = EntryPatcher::apply(['a/b' => 1, 'c~d' => 2, 'x' => ['0' => 'z']], [
            ['op' => 'set', 'path' => '/a~1b', 'value' => 9],
            ['op' => 'unset', 'path' => '/c~0d'],
            ['op' => 'set', 'path' => '/x/0', 'value' => 'w'],
            ['op' => 'set', 'path' => '/new', 'value' => null],
        ]);
        self::assertSame(['a/b' => 9, 'x' => ['0' => 'w'], 'new' => null], $r);
    }

    public function test_field_option_and_error_messages(): void
    {
        $r = EntryPatcher::apply(['items' => [1, 2]], [['op' => 'insert_block', 'index' => 2, 'block' => ['t' => 1], 'field' => 'items']]);
        self::assertSame([1, 2, ['t' => 1]], $r['items']);
        try {
            EntryPatcher::apply($this->d, [['op' => 'remove_block', 'index' => 0, 'field' => 'title']]);
            self::fail();
        } catch (ValidationFailed $e) {
            self::assertSame("field 'title' is not a list", $e->errors[0]->message);
        }
    }

    #[DataProvider('bad')]
    public function test_bad_ops_fail_with_op_index(array $ops, string $path): void
    {
        try {
            EntryPatcher::apply($this->d, $ops);
            self::fail();
        } catch (ValidationFailed $e) {
            self::assertSame($path, $e->errors[0]->path);
        }
    }

    public static function bad(): array
    {
        return [
            [[['op' => 'nope']], '/ops/0'],
            [[['op' => 'set', 'path' => 'title', 'value' => 1]], '/ops/0'],
            [[['op' => 'set', 'path' => '/blocks/9/title', 'value' => 1]], '/ops/0'],
            [[['op' => 'set', 'path' => '/a/b', 'value' => 1]], '/ops/0'],
            [[['op' => 'remove_block', 'index' => 3]], '/ops/0'],
            [[['op' => 'insert_block', 'index' => 4, 'block' => []]], '/ops/0'],
            [[['op' => 'set', 'path' => '/title', 'value' => 'ok'], ['op' => 'move_block', 'from' => 0, 'to' => 5]], '/ops/1'],
            [[['op' => 'remove_block', 'index' => 0, 'field' => 'title']], '/ops/0'],
            [[], '/ops'],
            [[['op' => 'set', 'path' => '/title']], '/ops/0'],
            [[['op' => 'set', 'path' => '/blocks/3', 'value' => 1]], '/ops/0'],
            [[['op' => 'unset', 'path' => '/blocks/0']], '/ops/0'],
            [[['op' => 'unset', 'path' => '/nope']], '/ops/0'],
            [[['op' => 'insert_block', 'index' => 'x', 'block' => []]], '/ops/0'],
            [array_fill(0, 101, ['op' => 'set', 'path' => '/title', 'value' => 'x']), '/ops'],
            [['a' => ['op' => 'set']], '/ops'],
        ];
    }
}
