<?php

declare(strict_types=1);

namespace ChatCms\Error;

/** The upstream sign-in did not complete. The message is safe to show a person. */
final class UpstreamFailed extends DomainError
{
    public const string GENERIC = 'The sign-in provider did not complete the sign-in. Please try again.';

    public function __construct(string $message = self::GENERIC)
    {
        parent::__construct($message);
    }
}
