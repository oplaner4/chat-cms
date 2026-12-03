<?php

declare(strict_types=1);

namespace ChatCms\Error;

use ChatCms\Schema\FieldError;

final class ValidationFailed extends DomainError
{
    /** @param list<FieldError> $errors */
    public function __construct(public readonly array $errors)
    {
        $lines = array_map(static fn (FieldError $e): string => ($e->path === '' ? '(root)' : $e->path) . ': ' . $e->message, $errors);
        parent::__construct('Validation failed: ' . implode('; ', $lines));
    }
}
