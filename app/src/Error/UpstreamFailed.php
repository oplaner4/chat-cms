<?php

declare(strict_types=1);

namespace ChatCms\Error;

/**
 * The upstream sign-in did not complete. The message is safe to show a person; the detail (the cause, for the
 * operator) goes only to the auth error log, and never holds a code, token or secret.
 */
final class UpstreamFailed extends DomainError
{
    public const string GENERIC = 'The sign-in provider did not complete the sign-in. Please try again.';

    public function __construct(string $message = self::GENERIC, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }
}
