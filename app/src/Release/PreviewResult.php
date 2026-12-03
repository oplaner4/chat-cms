<?php

declare(strict_types=1);

namespace ChatCms\Release;

final readonly class PreviewResult
{
    public function __construct(public int $revision, public int $pages)
    {
    }
}
