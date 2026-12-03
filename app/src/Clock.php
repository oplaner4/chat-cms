<?php

declare(strict_types=1);

namespace ChatCms;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
