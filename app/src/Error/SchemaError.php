<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class SchemaError extends DomainError
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
