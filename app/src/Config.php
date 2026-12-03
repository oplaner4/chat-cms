<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Error\SchemaError;

final readonly class Config
{
    /** @param list<array{provider:string,id:string|int,name:string,role:string}> $users */
    public function __construct(
        public string $baseUrl,
        public bool $allowSetup,
        public int $retention,
        public array $users,
    ) {
    }

    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new SchemaError("Config file not found: $file");
        }
        $raw = require $file;
        if (!is_array($raw)) {
            throw new SchemaError('Config file must return an array');
        }
        $base = $raw['base_url'] ?? null;
        if (!is_string($base) || $base === '') {
            throw new SchemaError('Config: base_url is required');
        }
        $ok = preg_match('#^https://[^/\s]+$#D', $base) === 1
            || preg_match('#^http://localhost(:[0-9]+)?$#D', $base) === 1;
        if (!$ok) {
            throw new SchemaError("Config: base_url must be https://host with no path or trailing slash (http://localhost allowed), got: $base");
        }
        $retention = $raw['retention'] ?? 20;
        if (!is_int($retention) || $retention < 1) {
            throw new SchemaError('Config: retention must be a positive integer');
        }
        $users = $raw['users'] ?? [];
        if (!is_array($users)) {
            throw new SchemaError('Config: users must be a list');
        }
        return new self($base, (bool) ($raw['allow_setup'] ?? false), $retention, array_values($users));
    }
}
