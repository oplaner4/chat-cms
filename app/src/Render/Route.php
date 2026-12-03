<?php

declare(strict_types=1);

namespace ChatCms\Render;

final readonly class Route
{
    /** @param \Closure(): string $render */
    public function __construct(public string $file, public \Closure $render)
    {
    }
}
