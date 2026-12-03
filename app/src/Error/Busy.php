<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class Busy extends DomainError
{
    public function __construct(string $message = 'Another operation is in progress, try again shortly')
    {
        parent::__construct($message);
    }
}
