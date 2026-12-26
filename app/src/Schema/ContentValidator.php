<?php

declare(strict_types=1);

namespace ChatCms\Schema;

use ChatCms\Render\Links;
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
        $value = SchemaWalker::objectify($root, json_decode(json_encode($data, JSON_THROW_ON_ERROR), false));

        $errors = [];
        $result = $this->validator->validate($value, $uri);
        if (!$result->isValid() && $result->error() !== null) {
            foreach (ValidationErrors::flatten($result->error(), $root, $value) as $e) {
                $errors[] = $e;
            }
        }
        $entryExists ??= static fn (string $type, string $id): bool => false;
        SchemaWalker::walk($root, $value, '', static function (object $node, string $v, string $path) use ($entryExists, &$errors): void {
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
        SchemaWalker::walk($this->schemas[$type], json_decode(json_encode($data, JSON_THROW_ON_ERROR), false), '', static function (object $node, string $v, string $path) use (&$out): void {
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
            $this->validator->resolver()->registerRaw(SchemaWalker::stripFormats(json_decode(json_encode($def->jsonSchema, JSON_THROW_ON_ERROR), false)), $uri);
        }
        return $uri;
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
}
