<?php

declare(strict_types=1);

namespace ChatCms\Render;

final readonly class RenderReport
{
    /** @param list<string> $files relative paths written, in route order */
    public function __construct(public int $pages, public array $files)
    {
    }
}
