<?php

declare(strict_types=1);

namespace ChatCms\Schema;

final readonly class FieldError
{
    public function __construct(public string $path, public string $message)
    {
    }
}
