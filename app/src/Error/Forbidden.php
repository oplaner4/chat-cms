<?php

declare(strict_types=1);

namespace ChatCms\Error;

use ChatCms\Role;

final class Forbidden extends DomainError
{
    public function __construct(public readonly Role $required)
    {
        parent::__construct("This action requires the {$required->value} role");
    }
}
