<?php

declare(strict_types=1);

namespace ChatCms\Ops\Health;

/** One health check outcome. $status is ok, warn or fail; the message never contains a filesystem path or a secret. */
final readonly class CheckResult
{
    public function __construct(public string $id, public string $status, public string $message)
    {
    }
}
