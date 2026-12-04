<?php

declare(strict_types=1);

namespace ChatCms\Ops;

/** The first setup failed; the details are in data/setup.log under $incident, the cause is the previous exception. */
final class SetupFailed extends \RuntimeException
{
    public function __construct(public readonly string $incident, \Throwable $previous)
    {
        parent::__construct("Setup failed (incident $incident)", 0, $previous);
    }
}
