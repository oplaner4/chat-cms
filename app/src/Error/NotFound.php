<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class NotFound extends DomainError
{
    public function __construct(public readonly string $what)
    {
        parent::__construct("Not found: $what");
    }
}
