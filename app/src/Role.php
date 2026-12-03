<?php

declare(strict_types=1);

namespace ChatCms;

enum Role: string
{
    case Editor = 'editor';
    case Publisher = 'publisher';

    public function allows(Role $required): bool
    {
        return $this === self::Publisher || $required === self::Editor;
    }
}
