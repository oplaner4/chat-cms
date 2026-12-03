<?php

declare(strict_types=1);

namespace ChatCms\Tests\Unit\Mcp;

use ChatCms\Error\ValidationFailed;
use ChatCms\Mcp\ToolArgs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToolArgsTest extends TestCase
{
    public function test_typed_access(): void
    {
        $a = new ToolArgs(['s' => 'x', 'i' => 3, 'b' => true, 'o' => ['k' => 1], 'l' => [1, 2]]);
        self::assertSame('x', $a->string('s'));
        self::assertSame(3, $a->int('i'));
        self::assertTrue($a->bool('b', false));
        self::assertFalse($a->bool('missing', false));
        self::assertSame(['k' => 1], $a->object('o'));
        self::assertSame([1, 2], $a->list('l'));
        self::assertNull($a->optionalInt('missing'));
        self::assertNull($a->optionalString('missing'));
        self::assertSame('x', $a->optionalString('s'));
        self::assertSame(3, $a->optionalInt('i'));
    }

    /** @param callable(ToolArgs): mixed $call */
    #[DataProvider('bad')]
    public function test_bad_shapes(callable $call, string $message): void
    {
        try {
            $call(new ToolArgs(['n' => '3', 'f' => 3.0, 'o' => [1, 2], 'l' => ['a' => 1], 's' => 5, 'b' => 'yes', 'nul' => null, 'so' => new \stdClass()]));
            self::fail();
        } catch (ValidationFailed $e) {
            self::assertSame($message, $e->errors[0]->path . ': ' . $e->errors[0]->message);
        }
    }

    public static function bad(): array
    {
        return [
            [fn (ToolArgs $a) => $a->int('n'), '/n: must be an integer'],
            [fn (ToolArgs $a) => $a->int('f'), '/f: must be an integer'],
            [fn (ToolArgs $a) => $a->string('s'), '/s: must be a string'],
            [fn (ToolArgs $a) => $a->object('o'), '/o: must be an object'],
            [fn (ToolArgs $a) => $a->list('l'), '/l: must be a list'],
            [fn (ToolArgs $a) => $a->string('missing'), '/missing: is required'],
            [fn (ToolArgs $a) => $a->int('missing'), '/missing: is required'],
            [fn (ToolArgs $a) => $a->object('missing'), '/missing: is required'],
            [fn (ToolArgs $a) => $a->list('missing'), '/missing: is required'],
            [fn (ToolArgs $a) => $a->bool('b', false), '/b: must be a boolean'],
            [fn (ToolArgs $a) => $a->optionalInt('n'), '/n: must be an integer'],
            [fn (ToolArgs $a) => $a->optionalString('s'), '/s: must be a string'],
            [fn (ToolArgs $a) => $a->string('nul'), '/nul: is required'],
            [fn (ToolArgs $a) => $a->int('nul'), '/nul: is required'],
            [fn (ToolArgs $a) => $a->object('nul'), '/nul: is required'],
            [fn (ToolArgs $a) => $a->list('nul'), '/nul: is required'],
            [fn (ToolArgs $a) => $a->list('so'), '/so: must be a list'],
        ];
    }

    public function test_null_counts_as_absent_for_optional_arguments(): void
    {
        $a = new ToolArgs(['nul' => null]);
        self::assertNull($a->optionalString('nul'));
        self::assertNull($a->optionalInt('nul'));
        self::assertTrue($a->bool('nul', true));
        self::assertFalse($a->bool('nul', false));
    }

    public function test_decoded_json_objects_become_arrays(): void
    {
        // Over the protocol the SDK hands nested JSON objects over as \stdClass.
        $raw = json_decode('{"o": {"k": {"deep": [1, {"x": 2}]}}, "e": {}, "l": [{"a": 1}], "el": []}', false);
        $a = new ToolArgs((array) $raw);
        self::assertSame(['k' => ['deep' => [1, ['x' => 2]]]], $a->object('o'));
        self::assertSame([], $a->object('e'));
        self::assertSame([['a' => 1]], $a->list('l'));
        self::assertSame([], $a->list('el'));
        self::assertSame(['o' => ['k' => ['deep' => [1, ['x' => 2]]]], 'e' => [], 'l' => [['a' => 1]], 'el' => []], $a->raw());
    }
}
