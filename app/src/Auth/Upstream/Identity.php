<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

final readonly class Identity
{
    public function __construct(
        public string $provider,
        public string $uid,
        public string $displayName,
        public ?string $email = null,
        public ?bool $emailVerified = null,
    ) {
    }
}
