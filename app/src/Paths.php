<?php

declare(strict_types=1);

namespace ChatCms;

final readonly class Paths
{
    public function __construct(public string $app, public string $data, public string $public)
    {
    }

    /**
     * app/ is "$root/app"; data/ and public_html/ sit next to it unless CHATCMS_DATA / CHATCMS_PUBLIC
     * say otherwise (empty values are ignored).
     */
    public static function fromRoot(string $root): self
    {
        $env = static fn (string $name, string $default): string => (($v = getenv($name)) !== false && $v !== '') ? rtrim($v, '/') : $default;
        return new self("$root/app", $env('CHATCMS_DATA', "$root/data"), $env('CHATCMS_PUBLIC', "$root/public_html"));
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
