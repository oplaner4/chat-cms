<?php

declare(strict_types=1);

namespace ChatCms\Query;

use ChatCms\Schema\ContentValidator;
use ChatCms\Schema\TypeDef;

/**
 * Filters, sorts and cuts a list of entries of one type: the one meaning of where, sort, limit and offset, for
 * entries() in templates and for the list_entries tool. Stored values that do not fit the schema count as missing.
 */
final class EntryQuery
{
    private const array OPTIONS = ['where', 'sort', 'limit', 'offset'];
    private const array SHORT = ['string', 'date', 'reference', 'media', 'number', 'integer', 'boolean'];
    private const array SORTABLE = ['string', 'date', 'number', 'integer', 'boolean'];
    private const array RANGES = ['date', 'number', 'integer'];

    /**
     * @param array<string, \Closure(mixed): bool> $where field => whether its value matches
     * @param list<array{field: string, type: string, descending: bool}> $sort
     */
    private function __construct(
        private readonly array $where,
        private readonly array $sort,
        private readonly ?int $limit,
        private readonly int $offset,
        private readonly ?\Collator $collator,
    ) {
    }

    /**
     * @param array<array-key, mixed> $options where, sort, limit and offset; an absent or null one is its default
     * @param bool $intl whether text may be sorted with ext-intl, when it is there
     * @throws QueryError
     */
    public static function from(TypeDef $type, array $options, bool $intl = true): self
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, self::OPTIONS, true)) {
                throw new QueryError("/$name", 'is not an option; use where, sort, limit or offset');
            }
        }
        $collator = null;
        if ($intl && class_exists(\Collator::class)) {
            $collator = new \Collator('root');
            $collator->setStrength(\Collator::SECONDARY);   // accents count, upper and lower case do not
        }
        return new self(
            self::conditions($type, $options['where'] ?? []),
            self::sortKeys($type, $options['sort'] ?? []),
            self::count('limit', $options['limit'] ?? null),
            self::count('offset', $options['offset'] ?? null) ?? 0,
            $collator,
        );
    }

    /** Whether values of a TypeDef::$fieldTypes type are short: they can be filtered and listed. */
    public static function isShort(string $fieldType): bool
    {
        return in_array(self::itemType($fieldType), self::SHORT, true);
    }

    /**
     * @template T of array{id: string, data: array<string, mixed>}
     * @param list<T> $rows
     * @return array{rows: list<T>, total: int} total counts the matches before offset and limit
     */
    public function apply(array $rows): array
    {
        $rows = array_values(array_filter($rows, $this->matches(...)));
        $keys = array_map($this->keys(...), $rows);   // once per row, not once per comparison
        $order = array_keys($rows);
        usort($order, fn (int $a, int $b): int => $this->compare($keys[$a], $keys[$b]) ?: strcmp($rows[$a]['id'], $rows[$b]['id']));
        $window = array_slice($order, $this->offset, $this->limit);
        return ['rows' => array_map(static fn (int $i): array => $rows[$i], $window), 'total' => count($rows)];
    }

    /** @param array{id: string, data: array<string, mixed>} $row */
    private function matches(array $row): bool
    {
        foreach ($this->where as $field => $matches) {
            if (!$matches($row['data'][$field] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * What to compare of a row, for each sort field: text for strcmp(), a number or a boolean; null when it is missing.
     *
     * @param array{id: string, data: array<string, mixed>} $row
     * @return list<string|int|float|bool|null>
     */
    private function keys(array $row): array
    {
        $out = [];
        foreach ($this->sort as ['field' => $field, 'type' => $type]) {
            $value = $field === '_id' ? $row['id'] : ($row['data'][$field] ?? null);
            $out[] = match (true) {
                $field === '_id' => $value,
                self::problem($type, $value) !== null => null,
                $type === 'string' => $this->textKey($value),
                default => $value,
            };
        }
        return $out;
    }

    private function textKey(string $text): string
    {
        $key = $this->collator?->getSortKey($text);
        return is_string($key) ? $key : mb_strtolower($text, 'UTF-8');
    }

    /**
     * @param list<string|int|float|bool|null> $a
     * @param list<string|int|float|bool|null> $b
     */
    private function compare(array $a, array $b): int
    {
        foreach ($this->sort as $i => ['descending' => $descending]) {
            [$x, $y] = [$a[$i], $b[$i]];
            if ($x === null || $y === null) {
                if ($x === $y) {
                    continue;
                }
                return $x === null ? 1 : -1;   // missing values are last in both directions
            }
            $order = is_string($x) ? strcmp($x, (string) $y) : $x <=> $y;
            if ($order !== 0) {
                return $descending ? -$order : $order;
            }
        }
        return 0;
    }

    /** @return array<string, \Closure(mixed): bool> */
    private static function conditions(TypeDef $type, mixed $where): array
    {
        if (!is_array($where)) {
            throw new QueryError('/where', 'must be an object');
        }
        $out = [];
        foreach ($where as $field => $wanted) {
            $at = "/where/$field";
            $fieldType = $type->fieldTypes[$field] ?? throw new QueryError($at, "is not a field of '$type->name'");
            if (!self::isShort($fieldType)) {
                throw new QueryError($at, "cannot be filtered ($fieldType)");
            }
            $out[(string) $field] = is_array($wanted) ? self::range($at, $fieldType, $wanted) : self::equals($at, $fieldType, $wanted);
        }
        return $out;
    }

    /** @return \Closure(mixed): bool the value equals $wanted, or is a list that contains it */
    private static function equals(string $at, string $fieldType, mixed $wanted): \Closure
    {
        $type = self::itemType($fieldType);
        self::require($at, $type, $wanted);
        $same = static fn (mixed $v): bool => self::problem($type, $v) === null && ($v <=> $wanted) === 0;
        if (in_array($type, ['string', 'date', 'reference', 'media'], true)) {
            $same = static fn (mixed $v): bool => $v === $wanted;   // <=> would find "1e1" and "10" equal
        }
        return $type === $fieldType
            ? $same
            : static fn (mixed $v): bool => is_array($v) && array_filter($v, $same) !== [];
    }

    /**
     * @param array<array-key, mixed> $range
     * @return \Closure(mixed): bool the value lies between from and to, both included
     */
    private static function range(string $at, string $fieldType, array $range): \Closure
    {
        if (!in_array($fieldType, self::RANGES, true)) {
            throw new QueryError($at, 'from and to work only for date, number and integer fields');
        }
        if ($range === [] || array_diff(array_keys($range), ['from', 'to']) !== []) {
            throw new QueryError($at, 'must have from, to or both');
        }
        foreach ($range as $end => $value) {
            self::require("$at/$end", $fieldType, $value);
        }
        $from = $range['from'] ?? null;
        $to = $range['to'] ?? null;
        return static fn (mixed $v): bool => self::problem($fieldType, $v) === null
            && ($from === null || $v >= $from) && ($to === null || $v <= $to);
    }

    /** @return list<array{field: string, type: string, descending: bool}> */
    private static function sortKeys(TypeDef $type, mixed $sort): array
    {
        $names = is_string($sort) ? [$sort] : $sort;
        if (!is_array($names) || array_filter($names, is_string(...)) !== $names) {
            throw new QueryError('/sort', 'must be a field name or a list of field names');
        }
        $out = [];
        foreach ($names as $name) {
            $descending = str_starts_with($name, '-');
            $field = $descending ? substr($name, 1) : $name;
            $fieldType = $field === '_id' ? 'string' : ($type->fieldTypes[$field] ?? throw new QueryError('/sort', "'$field' is not a field of '$type->name'"));
            if (!in_array($fieldType, self::SORTABLE, true)) {
                throw new QueryError('/sort', "'$field' cannot be sorted ($fieldType)");
            }
            $out[] = ['field' => $field, 'type' => $fieldType, 'descending' => $descending];
        }
        return $out;
    }

    private static function count(string $option, mixed $value): ?int
    {
        if ($value !== null && (!is_int($value) || $value < 0)) {
            throw new QueryError("/$option", 'must be a whole number, 0 or more');
        }
        return $value;
    }

    private static function require(string $at, string $type, mixed $value): void
    {
        $problem = self::problem($type, $value);
        if ($problem !== null) {
            throw new QueryError($at, $problem);
        }
    }

    /** Why $value is no value of the (non-list) field type; null when it is one. */
    private static function problem(string $type, mixed $value): ?string
    {
        return match ($type) {
            'date' => is_string($value) && ContentValidator::isDate($value) ? null : 'must be a date like 2027-06-12',
            'number', 'integer' => is_int($value) || is_float($value) ? null : 'must be a number',
            'boolean' => is_bool($value) ? null : 'must be a boolean',
            default => is_string($value) ? null : 'must be a string',
        };
    }

    private static function itemType(string $fieldType): string
    {
        return str_ends_with($fieldType, '[]') ? substr($fieldType, 0, -2) : $fieldType;
    }
}
