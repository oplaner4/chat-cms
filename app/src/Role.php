<?php

declare(strict_types=1);

namespace ChatCms;

enum Role: string
{
    case Editor = 'editor';
    case Publisher = 'publisher';
    case Admin = 'admin';

    public function rank(): int
    {
        return match ($this) {
            self::Editor => 1,
            self::Publisher => 2,
            self::Admin => 3,
        };
    }

    public function allows(Role $required): bool
    {
        return $this->rank() >= $required->rank();
    }
}
