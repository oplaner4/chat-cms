<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use Opis\JsonSchema\Errors\ValidationError;

/** Turns the validator's error tree into field errors in our wording. */
final class ValidationErrors
{
    /** @return list<FieldError> */
    public static function flatten(ValidationError $error, object $root, mixed $rootData): array
    {
        $path = self::pointer($error->data()->fullPath());
        if ($error->keyword() === 'oneOf') {
            return self::oneOf($error, $root, $rootData, $path);
        }
        $subs = $error->subErrors();
        if ($subs !== []) {
            return self::flattenAll($subs, $root, $rootData);
        }
        return self::leaf($error, $root, $path);
    }

    /**
     * @param list<ValidationError> $errors
     * @return list<FieldError>
     */
    private static function flattenAll(array $errors, object $root, mixed $rootData): array
    {
        $out = [];
        foreach ($errors as $sub) {
            array_push($out, ...self::flatten($sub, $root, $rootData));
        }
        return $out;
    }

    /** @return list<FieldError> an error without sub-errors, as field errors */
    private static function leaf(ValidationError $error, object $root, string $path): array
    {
        $args = $error->args();
        $schema = self::navigate($root, $error->schema()->info()->path() ?? []);
        return match ($error->keyword()) {
            'required' => array_map(
                static fn ($name) => new FieldError("$path/$name", 'is required'),
                (array) ($args['missing'] ?? []),
            ),
            'additionalProperties' => array_map(
                static fn ($name) => new FieldError("$path/$name", 'is not allowed'),
                (array) ($args['properties'] ?? []),
            ),
            default => [new FieldError($path, self::message($error->keyword(), $args, $schema) ?? $error->message())],
        };
    }

    /**
     * Our wording for a single-value keyword; null keeps the validator's own message.
     *
     * @param array<string, mixed> $args
     */
    private static function message(string $keyword, array $args, mixed $schema): ?string
    {
        return match ($keyword) {
            'type' => self::typeMessage($schema, $args),
            'maxLength' => "must be at most {$args['max']} characters",
            'minLength' => "must be at least {$args['min']} characters",
            'minItems' => "must have at least {$args['min']} items",
            'maxItems' => "must have at most {$args['max']} items",
            'enum' => 'must be one of: ' . implode(', ', array_map(self::show(...), (array) ($schema->enum ?? []))),
            'const' => 'must be one of: ' . self::show($schema->const ?? null),
            'pattern' => 'has an invalid format',
            default => null,
        };
    }

    /** @param array<string, mixed> $args */
    private static function typeMessage(mixed $schema, array $args): string
    {
        $types = (array) ($schema->type ?? $args['expected'] ?? []);
        $names = array_map(static fn ($t) => (in_array($t, ['array', 'object', 'integer'], true) ? 'an ' : 'a ') . $t, $types);
        return 'must be ' . implode(' or ', $names);
    }

    /** @return list<FieldError> */
    private static function oneOf(ValidationError $error, object $root, mixed $rootData, string $path): array
    {
        $schemaPath = $error->schema()->info()->path() ?? [];
        $node = self::navigate($root, $schemaPath);
        $branches = is_object($node) ? ($node->oneOf ?? []) : [];
        $given = self::blockType(self::dataAt($rootData, $error->data()->fullPath()));
        [$allowed, $match] = self::branchTypes($branches, $given);
        if ($match === null) {
            $label = $given === null ? 'missing type' : "unknown block type '$given'";
            return [new FieldError($path, "$label; allowed: " . implode(', ', $allowed))];
        }
        $prefix = [...$schemaPath, 'oneOf', $match];
        $out = self::flattenAll($error->subErrors(), $root, $rootData);
        // keep only the errors produced by the matching branch
        $keep = [];
        foreach ($error->subErrors() as $sub) {
            if (self::startsWith($sub->schema()->info()->path() ?? [], $prefix)) {
                array_push($keep, ...self::flatten($sub, $root, $rootData));
            }
        }
        return $keep !== [] ? $keep : $out;
    }

    /** @param list<string|int> $fullPath */
    private static function dataAt(mixed $data, array $fullPath): mixed
    {
        foreach ($fullPath as $seg) {
            $data = is_array($data) ? ($data[$seg] ?? null) : ($data->$seg ?? null);
        }
        return $data;
    }

    private static function blockType(mixed $data): ?string
    {
        return is_object($data) && isset($data->type) && is_string($data->type) ? $data->type : null;
    }

    /**
     * The block types the oneOf branches allow, and the index of the branch for $given (the last one wins).
     *
     * @return array{0: list<string>, 1: int|string|null}
     */
    private static function branchTypes(mixed $branches, ?string $given): array
    {
        $allowed = [];
        $match = null;
        foreach ($branches as $i => $branch) {
            $const = $branch->properties->type->const ?? null;
            if (is_string($const)) {
                $allowed[] = $const;
                if ($const === $given) {
                    $match = $i;
                }
            }
        }
        return [$allowed, $match];
    }

    /** @param list<string|int> $segments */
    private static function pointer(array $segments): string
    {
        return $segments === [] ? '' : '/' . implode('/', $segments);
    }

    /** @param list<string|int> $path */
    private static function navigate(object $root, array $path): mixed
    {
        $node = $root;
        foreach ($path as $seg) {
            $node = is_array($node) ? ($node[$seg] ?? null) : ($node->$seg ?? null);
            if ($node === null) {
                return null;
            }
        }
        return $node;
    }

    /** @param list<string|int> $path @param list<string|int> $prefix */
    private static function startsWith(array $path, array $prefix): bool
    {
        return array_slice($path, 0, count($prefix)) === $prefix;
    }

    private static function show(mixed $v): string
    {
        return is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
