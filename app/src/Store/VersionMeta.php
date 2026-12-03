<?php

declare(strict_types=1);

namespace ChatCms\Store;

use ChatCms\Actor;
use ChatCms\Clock;

final readonly class VersionMeta
{
    public function __construct(
        public string $by,
        public string $byName,
        public string $at,
        public string $client,
        public ?string $note = null,
    ) {
    }

    public static function from(Actor $a, Clock $c, ?string $note = null): self
    {
        return new self($a->id, $a->name, $c->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), $a->client, $note);
    }
}
