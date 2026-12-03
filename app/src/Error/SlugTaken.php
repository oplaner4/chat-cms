<?php

declare(strict_types=1);

namespace ChatCms\Error;


final class SlugTaken extends DomainError
{
    public function __construct(public readonly string $slug, public readonly string $byEntry)
    {
        parent::__construct("Slug \"$slug\" is already used by entry $byEntry");
    }
}
