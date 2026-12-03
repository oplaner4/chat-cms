<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class RenderFailed extends DomainError
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct('Render failed: ' . implode('; ', $problems));
    }
}
