<?php

declare(strict_types=1);

namespace ChatCms\Error;

final class AlreadyInstalled extends DomainError
{
    public function __construct()
    {
        parent::__construct('Already installed');
    }
}
