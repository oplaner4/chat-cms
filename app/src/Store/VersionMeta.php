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
        return new self($a->id, $a->name, self::utc($c), $a->client, $note);
    }

    /** A version written by chat-cms itself, with no person behind it. */
    public static function system(Clock $c): self
    {
        return new self('system', 'system', self::utc($c), '');
    }

    private static function utc(Clock $c): string
    {
        return $c->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
