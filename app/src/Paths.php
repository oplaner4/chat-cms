<?php

declare(strict_types=1);

namespace ChatCms;

final readonly class Paths
{
    public function __construct(public string $app, public string $data, public string $public)
    {
    }

    /**
     * From the web root (the folder of index.php): app/ is the folder next to it when that exists, else the one
     * inside it (hosting where everything must sit under the web root); data/ sits next to that app/.
     * CHATCMS_DATA / CHATCMS_PUBLIC override data/ and the web root (empty values are ignored).
     */
    public static function fromPublic(string $publicDir): self
    {
        $publicDir = rtrim($publicDir, '/');
        $app = is_dir(dirname($publicDir) . '/app') ? dirname($publicDir) . '/app' : $publicDir . '/app';
        $env = static fn (string $name, string $default): string => (($v = getenv($name)) !== false && $v !== '') ? rtrim($v, '/') : $default;
        return new self($app, $env('CHATCMS_DATA', dirname($app) . '/data'), $env('CHATCMS_PUBLIC', $publicDir));
    }

    public function entries(): string { return $this->data . '/entries'; }
    public function releases(): string { return $this->data . '/releases'; }
    public function locks(): string { return $this->data . '/locks'; }
    public function preview(): string { return $this->data . '/preview'; }
    public function cache(): string { return $this->data . '/cache'; }
    public function rendered(string $releaseId): string { return $this->public . '/releases/' . $releaseId; }
    public function media(): string { return $this->public . '/media'; }
    public function mediaStaging(): string { return $this->public . '/media/.staging'; }
    public function templates(): string { return $this->app . '/templates'; }
    public function schemaFile(): string { return $this->app . '/schema.php'; }
}
