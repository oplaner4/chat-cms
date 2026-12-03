<?php

declare(strict_types=1);

namespace ChatCms\Render;

enum RenderMode
{
    case Live;
    case Preview;

    public function prefix(): string
    {
        return match ($this) {
            self::Live => '',
            self::Preview => '/_preview',
        };
    }
}
