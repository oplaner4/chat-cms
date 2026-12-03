<?php

declare(strict_types=1);

namespace ChatCms;

use ChatCms\Error\SchemaError;

final readonly class Config
{
    /**
     * @param list<array{provider:string,id:string|int,name:string,role:string}> $users
     * @param array<string, array{provider:string, id:string|int, client:string}> $devTokens token => identity
     */
    public function __construct(
        public string $baseUrl,
        public bool $allowSetup,
        public int $retention,
        public array $users,
        public array $devTokens = [],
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
        return new self($base, (bool) ($raw['allow_setup'] ?? false), $retention, array_values($users), self::devTokens($raw['dev_tokens'] ?? []));
    }

    /** @return array<string, array{provider:string, id:string|int, client:string}> */
    private static function devTokens(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new SchemaError('Config: dev_tokens must be an array of token => identity');
        }
        $out = [];
        foreach ($raw as $token => $v) {
            $token = (string) $token;
            if (strlen($token) < 32) {
                throw new SchemaError('Config: every dev_tokens key must be at least 32 characters');
            }
            if (!is_array($v)) {
                throw new SchemaError('Config: every dev_tokens value must be an array with provider and id');
            }
            $provider = $v['provider'] ?? null;
            if (!is_string($provider) || $provider === '') {
                throw new SchemaError('Config: dev_tokens provider must be a non-empty string');
            }
            $id = $v['id'] ?? null;
            if (!(is_int($id) || (is_string($id) && $id !== ''))) {
                throw new SchemaError('Config: dev_tokens id must be an integer or a non-empty string');
            }
            $client = $v['client'] ?? 'dev';
            if (!is_string($client)) {
                throw new SchemaError('Config: dev_tokens client must be a string');
            }
            $out[$token] = ['provider' => $provider, 'id' => $id, 'client' => $client];
        }
        return $out;
    }
}
