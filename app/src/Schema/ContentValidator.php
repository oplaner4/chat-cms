<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

final class ContentValidator
{
    private const BASE = 'https://chat-cms.invalid/types/';
    private const MEDIA_ID = '/^m_[0-9a-f]{12}$/';
    private const LINK_MESSAGE = 'must be a link starting with https://, http://, mailto:, tel: or /';

    private Validator $validator;
    /** @var array<string, object> original (decoded) schema per registered type */
    private array $schemas = [];

    public function __construct(private readonly SchemaRegistry $schema)
    {
        $this->validator = new Validator(null, 50, false);
    }

    /**
     * @param callable(string $mediaId): bool $mediaExists
     * @return list<FieldError> empty when valid
     */
    public function validate(string $type, array $data, callable $mediaExists): array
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
        $this->checkLinks($root, $value, '', $errors);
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

    private function register(TypeDef $def): string
    {
        $uri = self::BASE . $def->name . '.json';
        if (!isset($this->schemas[$def->name])) {
            $original = json_decode(json_encode($def->jsonSchema, JSON_THROW_ON_ERROR), false);
            $this->schemas[$def->name] = $original;
            // `format: url|path` is checked by checkLinks(), so opis must not see it.
            $this->validator->resolver()->registerRaw(self::stripFormats(json_decode(json_encode($def->jsonSchema, JSON_THROW_ON_ERROR), false)), $uri);
        }
        return $uri;
    }

    /** An empty PHP array is `[]` after decoding; where the schema wants an object it must be `{}`. */
    private static function objectify(object $schema, mixed $data): mixed
    {
        if (is_array($data)) {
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
        if (is_object($data)) {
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
        $keyword = $error->keyword();

        if ($keyword === 'oneOf') {
            return $this->oneOf($error, $root, $rootData, $path);
        }
        $subs = $error->subErrors();
        if ($subs !== []) {
            $out = [];
            foreach ($subs as $sub) {
                array_push($out, ...$this->flatten($sub, $root, $rootData));
            }
            return $out;
        }

        $args = $error->args();
        $schema = self::navigate($root, $error->schema()->info()->path() ?? []);
        switch ($keyword) {
            case 'required':
                return array_map(
                    static fn ($name) => new FieldError("$path/$name", 'is required'),
                    (array) ($args['missing'] ?? []),
                );
            case 'additionalProperties':
                return array_map(
                    static fn ($name) => new FieldError("$path/$name", 'is not allowed'),
                    (array) ($args['properties'] ?? []),
                );
            case 'type':
                $types = (array) ($schema->type ?? $args['expected'] ?? []);
                $names = array_map(static fn ($t) => (in_array($t, ['array', 'object', 'integer'], true) ? 'an ' : 'a ') . $t, $types);
                return [new FieldError($path, 'must be ' . implode(' or ', $names))];
            case 'maxLength':
                return [new FieldError($path, "must be at most {$args['max']} characters")];
            case 'minLength':
                return [new FieldError($path, "must be at least {$args['min']} characters")];
            case 'minItems':
                return [new FieldError($path, "must have at least {$args['min']} items")];
            case 'maxItems':
                return [new FieldError($path, "must have at most {$args['max']} items")];
            case 'enum':
                return [new FieldError($path, 'must be one of: ' . implode(', ', array_map(self::show(...), (array) ($schema->enum ?? []))))];
            case 'const':
                return [new FieldError($path, 'must be one of: ' . self::show($schema->const ?? null))];
            case 'pattern':
                return [new FieldError($path, 'has an invalid format')];
            default:
                return [new FieldError($path, $error->message())];
        }
    }

    /** @return list<FieldError> */
    private function oneOf(ValidationError $error, object $root, mixed $rootData, string $path): array
    {
        $schemaPath = $error->schema()->info()->path() ?? [];
        $node = self::navigate($root, $schemaPath);
        $branches = is_object($node) ? ($node->oneOf ?? []) : [];
        $allowed = [];
        $match = null;
        $data = $rootData;
        foreach ($error->data()->fullPath() as $seg) {
            $data = is_array($data) ? ($data[$seg] ?? null) : ($data->$seg ?? null);
        }
        $given = is_object($data) && isset($data->type) && is_string($data->type) ? $data->type : null;
        foreach ($branches as $i => $branch) {
            $const = $branch->properties->type->const ?? null;
            if (is_string($const)) {
                $allowed[] = $const;
                if ($const === $given) {
                    $match = $i;
                }
            }
        }
        if ($match === null) {
            $label = $given === null ? 'missing type' : "unknown block type '$given'";
            return [new FieldError($path, "$label; allowed: " . implode(', ', $allowed))];
        }
        $prefix = [...$schemaPath, 'oneOf', $match];
        $out = [];
        foreach ($error->subErrors() as $sub) {
            foreach ($this->flatten($sub, $root, $rootData) as $e) {
                $out[] = $e;
            }
        }
        // keep only the errors produced by the matching branch
        $keep = [];
        foreach ($error->subErrors() as $sub) {
            if (self::startsWith($sub->schema()->info()->path() ?? [], $prefix)) {
                array_push($keep, ...$this->flatten($sub, $root, $rootData));
            }
        }
        return $keep !== [] ? $keep : $out;
    }

    /** @param list<FieldError> $errors */
    private function checkLinks(object $schema, mixed $data, string $path, array &$errors): void
    {
        $format = $schema->format ?? null;
        if (is_string($data) && ($format === 'url' || $format === 'path') && !self::validLink($data, $format === 'url')) {
            $errors[] = new FieldError($path, self::LINK_MESSAGE);
        }
        if (is_object($data)) {
            foreach ((array) ($schema->properties ?? []) as $name => $sub) {
                if (is_object($sub) && property_exists($data, (string) $name)) {
                    $this->checkLinks($sub, $data->{$name}, $path . '/' . $name, $errors);
                }
            }
            if (isset($schema->oneOf) && is_string($data->type ?? null)) {
                foreach ($schema->oneOf as $branch) {
                    if (($branch->properties->type->const ?? null) === $data->type) {
                        $this->checkLinks($branch, $data, $path, $errors);
                    }
                }
            }
        } elseif (is_array($data) && isset($schema->items) && is_object($schema->items)) {
            foreach ($data as $i => $item) {
                $this->checkLinks($schema->items, $item, "$path/$i", $errors);
            }
        }
    }

    private static function validLink(string $value, bool $allowAbsolute): bool
    {
        if (preg_match('/[\s\x00-\x1f\x7f]/u', $value) !== 0) { // also fails (false) on invalid UTF-8
            return false;
        }
        if (str_starts_with($value, '/')) {
            return !str_starts_with($value, '//') && !str_starts_with($value, '/\\');
        }
        return $allowAbsolute && preg_match('#^(https?://|mailto:|tel:)#i', $value) === 1;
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
