<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class UnknownType extends DomainError
{
    public function __construct(public readonly string $type)
    {
        parent::__construct("Unknown type: $type");
    }
}
