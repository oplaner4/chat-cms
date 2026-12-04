<?php

declare(strict_types=1);

namespace ChatCms\Mcp;

use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\FieldError;

/**
 * Typed access to a tool call's arguments. Every shape problem becomes a ValidationFailed naming
 * the argument, never a PHP TypeError. Nested JSON objects may arrive as \stdClass (as the SDK
 * decodes them) or as associative arrays; both are handed out as arrays.
 */
final class ToolArgs
{
    /**
     * @param array<string,mixed> $raw
     * @param array{provider:string, uid:string, client:string}|null $claims the token claims the caller was resolved from
     */
    public function __construct(private readonly array $raw, private readonly ?array $claims = null)
    {
    }

    /**
     * The caller's token claims, exact as issued (provider and uid may contain ':').
     * @return array{provider:string, uid:string, client:string}
     */
    public function claims(): array
    {
        return $this->claims ?? throw new \LogicException('This call carries no token claims');
    }

    public function string(string $name): string
    {
        $v = $this->required($name);
        return is_string($v) ? $v : throw self::invalid($name, 'must be a string');
    }

    public function optionalString(string $name): ?string
    {
        return $this->present($name) ? $this->string($name) : null;
    }

    public function int(string $name): int
    {
        $v = $this->required($name);
        return is_int($v) ? $v : throw self::invalid($name, 'must be an integer');
    }

    public function optionalInt(string $name): ?int
    {
        return $this->present($name) ? $this->int($name) : null;
    }

    public function bool(string $name, bool $default): bool
    {
        if (!$this->present($name)) {
            return $default;
        }
        $v = $this->raw[$name];
        return is_bool($v) ? $v : throw self::invalid($name, 'must be a boolean');
    }

    /** @return array<string,mixed> a JSON object as an associative array; {} gives [] */
    public function object(string $name): array
    {
        $v = $this->required($name);
        if ($v instanceof \stdClass || (is_array($v) && ($v === [] || !array_is_list($v)))) {
            return self::plain($v);
        }
        throw self::invalid($name, 'must be an object');
    }

    /** @return list<mixed> */
    public function list(string $name): array
    {
        $v = $this->required($name);
        if (is_array($v) && array_is_list($v)) {
            return self::plain($v);
        }
        throw self::invalid($name, 'must be a list');
    }

    /** @return array<string,mixed> every argument, nested objects as arrays */
    public function raw(): array
    {
        return self::plain($this->raw);
    }

    private function has(string $name): bool
    {
        return array_key_exists($name, $this->raw);
    }

    /** An argument sent as null counts as not sent. */
    private function present(string $name): bool
    {
        return $this->has($name) && $this->raw[$name] !== null;
    }

    private function required(string $name): mixed
    {
        return $this->present($name) ? $this->raw[$name] : throw self::invalid($name, 'is required');
    }

    private static function invalid(string $name, string $message): ValidationFailed
    {
        return new ValidationFailed([new FieldError('/' . $name, $message)]);
    }

    /**
     * @param array<mixed>|\stdClass $v
     * @return array<mixed>
     */
    private static function plain(array|\stdClass $v): array
    {
        $out = [];
        foreach ((array) $v as $k => $item) {
            $out[$k] = is_array($item) || $item instanceof \stdClass ? self::plain($item) : $item;
        }
        return $out;
    }
}
