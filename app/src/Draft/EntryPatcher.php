<?php

declare(strict_types=1);

namespace ChatCms\Draft;

use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\FieldError;

/** Applies a list of small edit operations to entry data. Any failing op aborts the whole patch. */
final class EntryPatcher
{
    public const int MAX_OPS = 100;
    private const array OPS = ['set', 'unset', 'insert_block', 'replace_block', 'remove_block', 'move_block'];

    /**
     * @param array<mixed> $data
     * @param array<mixed> $ops
     * @return array<mixed>
     * @throws ValidationFailed path "/ops/N" for a malformed or inapplicable op
     */
    public static function apply(array $data, array $ops): array
    {
        if ($ops === [] || !array_is_list($ops)) {
            self::fail('/ops', 'ops must be a non-empty list');
        }
        if (count($ops) > self::MAX_OPS) {
            self::fail('/ops', 'too many operations (max ' . self::MAX_OPS . ')');
        }
        foreach ($ops as $n => $op) {
            $at = "/ops/$n";
            if (!is_array($op) || !isset($op['op']) || !is_string($op['op'])) {
                self::fail($at, "op must be an object with a string 'op'; allowed: " . implode(', ', self::OPS));
            }
            if (!in_array($op['op'], self::OPS, true)) {
                self::fail($at, "unknown op '{$op['op']}'; allowed: " . implode(', ', self::OPS));
            }
            $data = match ($op['op']) {
                'set' => self::set($data, $op, $at),
                'unset' => self::unset($data, $op, $at),
                'insert_block' => self::insert($data, $op, $at),
                'replace_block' => self::replace($data, $op, $at),
                'remove_block' => self::remove($data, $op, $at),
                'move_block' => self::move($data, $op, $at),
            };
        }
        return $data;
    }

    private static function fail(string $path, string $message): never
    {
        throw new ValidationFailed([new FieldError($path, $message)]);
    }

    /** @return list<string> */
    private static function pointer(array $op, string $at): array
    {
        $path = $op['path'] ?? null;
        if (!is_string($path) || !str_starts_with($path, '/') || $path === '/') {
            self::fail($at, 'path must be a JSON pointer starting with / (e.g. /title or /blocks/0/title)');
        }
        return array_map(
            static fn (string $s): string => str_replace(['~1', '~0'], ['/', '~'], $s),
            explode('/', substr($path, 1)),
        );
    }

    private static function isList(mixed $v): bool
    {
        return is_array($v) && $v !== [] && array_is_list($v);
    }

    /** @param array<mixed> $node */
    private static function key(array $node, string $seg): int|string
    {
        return self::isList($node) && preg_match('/^(0|[1-9][0-9]*)$/', $seg) === 1 ? (int) $seg : $seg;
    }

    /** @param array<mixed> $data @param array<mixed> $op @return array<mixed> */
    private static function set(array $data, array $op, string $at): array
    {
        $segs = self::pointer($op, $at);
        if (!array_key_exists('value', $op)) {
            self::fail($at, "missing 'value'");
        }
        $path = $op['path'];
        $parent = &self::parentRef($data, $segs, $path, $at);
        $k = self::key($parent, $segs[count($segs) - 1]);
        if (self::isList($parent) && !array_key_exists($k, $parent)) {
            self::fail($at, "path $path does not exist (set cannot append to a list; use insert_block)");
        }
        $parent[$k] = $op['value'];
        return $data;
    }

    /** @param array<mixed> $data @param array<mixed> $op @return array<mixed> */
    private static function unset(array $data, array $op, string $at): array
    {
        $segs = self::pointer($op, $at);
        $path = $op['path'];
        $parent = &self::parentRef($data, $segs, $path, $at);
        if (self::isList($parent)) {
            self::fail($at, "path $path is a list element; use remove_block to remove it");
        }
        $k = $segs[count($segs) - 1];
        if (!array_key_exists($k, $parent)) {
            self::fail($at, "path $path does not exist");
        }
        unset($parent[$k]);
        return $data;
    }

    /** @param array<mixed> $data @param list<string> $segs @return array<mixed> reference to parent container */
    private static function &parentRef(array &$data, array $segs, string $path, string $at): array
    {
        $node = &$data;
        for ($i = 0, $last = count($segs) - 1; $i < $last; $i++) {
            $k = self::key($node, $segs[$i]);
            if (!array_key_exists($k, $node) || !is_array($node[$k])) {
                self::fail($at, "path $path does not exist");
            }
            $node = &$node[$k];
        }
        return $node;
    }

    /** @param array<mixed> $op */
    private static function field(array $op, array $data, string $at): string
    {
        $f = $op['field'] ?? 'blocks';
        if (!is_string($f) || $f === '') {
            self::fail($at, "'field' must be a field name");
        }
        if (!array_key_exists($f, $data)) {
            self::fail($at, "field '$f' does not exist");
        }
        if (!is_array($data[$f]) || ($data[$f] !== [] && !array_is_list($data[$f]))) {
            self::fail($at, "field '$f' is not a list");
        }
        return $f;
    }

    /** @param array<mixed> $op */
    private static function int(array $op, string $name, string $at): int
    {
        if (!array_key_exists($name, $op)) {
            self::fail($at, "missing '$name'");
        }
        if (!is_int($op[$name])) {
            self::fail($at, "'$name' must be an integer");
        }
        return $op[$name];
    }

    /** @param array<mixed> $op @return array<mixed> */
    private static function block(array $op, string $at): array
    {
        if (!array_key_exists('block', $op)) {
            self::fail($at, "missing 'block'");
        }
        if (!is_array($op['block'])) {
            self::fail($at, "'block' must be an object");
        }
        return $op['block'];
    }

    private static function range(int $i, int $max, string $at): void
    {
        if ($max < 0) {
            self::fail($at, "index $i is out of range (the list is empty)");
        }
        if ($i < 0 || $i > $max) {
            self::fail($at, "index $i is out of range (0..$max)");
        }
    }

    /** @param array<mixed> $data @param array<mixed> $op @return array<mixed> */
    private static function insert(array $data, array $op, string $at): array
    {
        $f = self::field($op, $data, $at);
        $i = self::int($op, 'index', $at);
        $block = self::block($op, $at);
        $n = count($data[$f]);
        if ($i < 0 || $i > $n) {
            self::fail($at, "index $i is out of range (0..$n)");
        }
        array_splice($data[$f], $i, 0, [$block]);
        return $data;
    }

    /** @param array<mixed> $data @param array<mixed> $op @return array<mixed> */
    private static function replace(array $data, array $op, string $at): array
    {
        $f = self::field($op, $data, $at);
        $i = self::int($op, 'index', $at);
        $block = self::block($op, $at);
        self::range($i, count($data[$f]) - 1, $at);
        $data[$f][$i] = $block;
        return $data;
    }

    /** @param array<mixed> $data @param array<mixed> $op @return array<mixed> */
    private static function remove(array $data, array $op, string $at): array
    {
        $f = self::field($op, $data, $at);
        $i = self::int($op, 'index', $at);
        self::range($i, count($data[$f]) - 1, $at);
        array_splice($data[$f], $i, 1);
        return $data;
    }

    /** @param array<mixed> $data @param array<mixed> $op @return array<mixed> */
    private static function move(array $data, array $op, string $at): array
    {
        $f = self::field($op, $data, $at);
        $from = self::int($op, 'from', $at);
        $to = self::int($op, 'to', $at);
        $n = count($data[$f]);
        self::range($from, $n - 1, $at);
        [$item] = array_splice($data[$f], $from, 1);
        if ($to < 0 || $to > $n - 1) {
            self::fail($at, "index $to is out of range (0..".($n - 1).')');
        }
        array_splice($data[$f], $to, 0, [$item]);
        return $data;
    }
}
