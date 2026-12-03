<?php

declare(strict_types=1);

namespace ChatCms\Draft;

final readonly class Change
{
    public function __construct(public string $key, public string $kind, public ?string $byName, public ?string $at)
    {
    }
}
