<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class InvalidId extends DomainError
{
    public function __construct(public readonly string $kind, public readonly string $value)
    {
        parent::__construct("Invalid $kind id: " . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
