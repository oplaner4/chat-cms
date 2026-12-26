<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use ChatCms\Render\Links;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

final class ContentValidator
{
    private const string BASE = 'https://chat-cms.invalid/types/';
    private const string MEDIA_ID = '/^m_[0-9a-f]{12}$/';
    private const string ENTRY_ID = '/^[a-z0-9-]{1,64}$/D';
    private const string DATE_MESSAGE = 'must be a date like 2027-06-12';
    private const string LINK_MESSAGE = 'must be a link starting with https://, http://, mailto:, tel: or /';

    private Validator $validator;
    /** @var array<string, object> original (decoded) schema per registered type */
    private array $schemas = [];

    public function __construct(private readonly SchemaRegistry $schema)
    {
        $this->validator = new Validator(null, 50, false);
    }

    /**
     * @param callable(string $mediaId): bool $mediaExists
     * @param null|callable(string $type, string $id): bool $entryExists null: no entry exists, so every reference is refused
     * @return list<FieldError> empty when valid
     */
    public function validate(string $type, array $data, callable $mediaExists, ?callable $entryExists = null): array
    {
        $def = $this->schema->type($type);
        $uri = $this->register($def);
        $root = $this->schemas[$type];
        $value = self::objectify($root, json_decode(json_encode($data, JSON_THROW_ON_ERROR), false));

        $errors = [];
        $result = $this->validator->validate($value, $uri);
        if (!$result->isValid() && $result->error() !== null) {
            foreach ($this->flatten($result->error(), $root, $value) as $e) {
                $errors[] = $e;
            }
        }
        $entryExists ??= static fn (string $type, string $id): bool => false;
        self::walk($root, $value, '', static function (object $node, string $v, string $path) use ($entryExists, &$errors): void {
            $message = self::stringProblem($node, $v, $entryExists);
            if ($message !== null) {
                $errors[] = new FieldError($path, $message);
            }
        });
        foreach ($def->mediaPaths as $mediaPath) {
            $this->checkMedia($data, array_values(array_filter(explode('/', $mediaPath), 'strlen')), '', $mediaExists, $errors);
        }

        $unique = [];
        foreach ($errors as $e) {
            $unique["$e->path\0$e->message"] = $e;
        }
        $errors = array_values($unique);
        usort($errors, static fn (FieldError $a, FieldError $b) => [$a->path, $a->message] <=> [$b->path, $b->message]);
        return $errors;
    }

    /**
     * The entries that $data refers to, in document order. Data that does not fit the schema is no problem: whatever is
     * not a string where a reference belongs is skipped.
     *
     * @return list<array{path: string, type: string, id: string}>
     */
    public function references(string $type, array $data): array
    {
        $this->register($this->schema->type($type));
        $out = [];
        self::walk($this->schemas[$type], json_decode(json_encode($data, JSON_THROW_ON_ERROR), false), '', static function (object $node, string $v, string $path) use (&$out): void {
            if (isset($node->{'x-reference'})) {
                $out[] = ['path' => $path, 'type' => $node->{'x-reference'}, 'id' => $v];
            }
        });
        return $out;
    }

    private function register(TypeDef $def): string
    {
        $uri = self::BASE . $def->name . '.json';
        if (!isset($this->schemas[$def->name])) {
            $original = json_decode(json_encode($def->jsonSchema, JSON_THROW_ON_ERROR), false);
            $this->schemas[$def->name] = $original;
            // `format: url|path|date` is checked by stringProblem(), so opis must not see it.
            $this->validator->resolver()->registerRaw(self::stripFormats(json_decode(json_encode($def->jsonSchema, JSON_THROW_ON_ERROR), false)), $uri);
        }
        return $uri;
    }

    /** An empty PHP array is `[]` after decoding; where the schema wants an object it must be `{}`. */
    private static function objectify(object $schema, mixed $data): mixed
    {
        if (is_array($data)) {
            return self::objectifyArray($schema, $data);
        }
        if (is_object($data)) {
            $data = self::objectifyObject($schema, $data);
        }
        return $data;
    }

    /**
     * objectify() for decoded array data: `{}` where the schema wants an object, else each item.
     *
     * @param array<mixed> $data
     */
    private static function objectifyArray(object $schema, array $data): mixed
    {
        if ($data === [] && (($schema->type ?? null) === 'object' || isset($schema->properties))) {
            return new \stdClass();
        }
        if (isset($schema->items) && is_object($schema->items)) {
            foreach ($data as $i => $item) {
                $data[$i] = self::objectify($schema->items, $item);
            }
        }
        return $data;
    }

    /** objectify() for decoded object data: each known property, then the oneOf branch its `type` names. */
    private static function objectifyObject(object $schema, object $data): mixed
    {
        foreach ((array) ($schema->properties ?? []) as $name => $sub) {
            if (is_object($sub) && property_exists($data, (string) $name)) {
                $data->{$name} = self::objectify($sub, $data->{$name});
            }
        }
        if (isset($schema->oneOf) && is_string($data->type ?? null)) {
            foreach ($schema->oneOf as $branch) {
                if (($branch->properties->type->const ?? null) === $data->type) {
                    $data = self::objectify($branch, $data);
                }
            }
        }
        return $data;
    }

    private static function stripFormats(object $schema): object
    {
        if (isset($schema->format)) {
            unset($schema->format);
        }
        foreach ((array) ($schema->properties ?? []) as $sub) {
            if (is_object($sub)) {
                self::stripFormats($sub);
            }
        }
        if (isset($schema->items) && is_object($schema->items)) {
            self::stripFormats($schema->items);
        }
        foreach ($schema->oneOf ?? [] as $sub) {
            if (is_object($sub)) {
                self::stripFormats($sub);
            }
        }
        return $schema;
    }

    /** @return list<FieldError> */
    private function flatten(ValidationError $error, object $root, mixed $rootData): array
    {
        $path = self::pointer($error->data()->fullPath());
        if ($error->keyword() === 'oneOf') {
            return $this->oneOf($error, $root, $rootData, $path);
        }
        $subs = $error->subErrors();
        if ($subs !== []) {
            return $this->flattenAll($subs, $root, $rootData);
        }
        return self::leaf($error, $root, $path);
    }

    /**
     * @param list<ValidationError> $errors
     * @return list<FieldError>
     */
    private function flattenAll(array $errors, object $root, mixed $rootData): array
    {
        $out = [];
        foreach ($errors as $sub) {
            array_push($out, ...$this->flatten($sub, $root, $rootData));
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
    private function oneOf(ValidationError $error, object $root, mixed $rootData, string $path): array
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
        $out = $this->flattenAll($error->subErrors(), $root, $rootData);
        // keep only the errors produced by the matching branch
        $keep = [];
        foreach ($error->subErrors() as $sub) {
            if (self::startsWith($sub->schema()->info()->path() ?? [], $prefix)) {
                array_push($keep, ...$this->flatten($sub, $root, $rootData));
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

    /**
     * Calls $visit(schema node, value, path) for every string in $data that the schema describes, in document order.
     *
     * @param \Closure(object, string, string): void $visit
     */
    private static function walk(object $schema, mixed $data, string $path, \Closure $visit): void
    {
        if (is_string($data)) {
            $visit($schema, $data, $path);
        } elseif (is_object($data)) {
            self::walkObject($schema, $data, $path, $visit);
        } elseif (is_array($data) && isset($schema->items) && is_object($schema->items)) {
            foreach ($data as $i => $item) {
                self::walk($schema->items, $item, "$path/$i", $visit);
            }
        }
    }

    /** walk() for an object: each known property, then the oneOf branch its `type` names. */
    private static function walkObject(object $schema, object $data, string $path, \Closure $visit): void
    {
        foreach ((array) ($schema->properties ?? []) as $name => $sub) {
            if (is_object($sub) && property_exists($data, (string) $name)) {
                self::walk($sub, $data->{$name}, $path . '/' . $name, $visit);
            }
        }
        if (isset($schema->oneOf) && is_string($data->type ?? null)) {
            foreach ($schema->oneOf as $branch) {
                if (($branch->properties->type->const ?? null) === $data->type) {
                    self::walk($branch, $data, $path, $visit);
                }
            }
        }
    }

    /** What JSON Schema cannot say about a string: links, real dates and references that exist. */
    private static function stringProblem(object $node, string $value, callable $entryExists): ?string
    {
        $format = $node->format ?? null;
        if ($format === 'url' || $format === 'path') {
            return self::validLink($value, $format === 'url') ? null : self::LINK_MESSAGE;
        }
        if ($format === 'date') {
            return self::isDate($value) ? null : self::DATE_MESSAGE;
        }
        $to = $node->{'x-reference'} ?? null;
        // an id of the wrong form already fails the pattern
        if ($to === null || preg_match(self::ENTRY_ID, $value) !== 1 || $entryExists($to, $value)) {
            return null;
        }
        return "$to '$value' does not exist";
    }

    /** Whether $value is a real calendar date written YYYY-MM-DD. */
    public static function isDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function validLink(string $value, bool $allowAbsolute): bool
    {
        return Links::isAllowed($value) && ($allowAbsolute || str_starts_with($value, '/'));
    }

    /**
     * @param list<string> $segments
     * @param list<FieldError> $errors
     */
    private function checkMedia(mixed $data, array $segments, string $path, callable $exists, array &$errors): void
    {
        if ($segments === []) {
            if (is_string($data) && preg_match(self::MEDIA_ID, $data) === 1 && !$exists($data)) {
                $errors[] = new FieldError($path, "media '$data' does not exist");
            }
            return;
        }
        if (!is_array($data)) {
            return;
        }
        $seg = array_shift($segments);
        if ($seg === '*') {
            foreach ($data as $k => $v) {
                $this->checkMedia($v, $segments, "$path/$k", $exists, $errors);
            }
        } elseif (array_key_exists($seg, $data)) {
            $this->checkMedia($data[$seg], $segments, "$path/$seg", $exists, $errors);
        }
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
