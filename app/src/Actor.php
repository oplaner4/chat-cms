<?php

declare(strict_types=1);

namespace ChatCms;

final readonly class Actor
{
    public function __construct(
        public string $id,
        public string $name,
        public Role $role,
        public string $client,
    ) {
    }
}
