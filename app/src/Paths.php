<?php

declare(strict_types=1);

namespace ChatCms;

final readonly class Paths
{
    public function __construct(public string $app, public string $data, public string $public)
    {
    }

    public function entries(): string { return $this->data . '/entries'; }
    public function releases(): string { return $this->data . '/releases'; }
    public function locks(): string { return $this->data . '/locks'; }
    public function preview(): string { return $this->data . '/preview'; }
    public function cache(): string { return $this->data . '/cache'; }
    public function rendered(string $releaseId): string { return $this->public . '/releases/' . $releaseId; }
    public function templates(): string { return $this->app . '/templates'; }
    public function schemaFile(): string { return $this->app . '/schema.php'; }
}
