<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Auth;

/**
 * Validates each bearer once and answers again from that result. Validation has side effects (a token of
 * someone no longer on the allow-list revokes its family), so the endpoint's own look at the token and the
 * SDK's middleware must share one answer. One instance per request.
 */
final class OncePerRequestTokenValidator implements TokenValidator
{
    /** @var array<string, array{provider:string, uid:string, client:string}|null> */
    private array $results = [];

    public function __construct(private readonly TokenValidator $inner)
    {
    }

    #[\Override]
    public function validate(string $bearer): ?array
    {
        if (!array_key_exists($bearer, $this->results)) {
            $this->results[$bearer] = $this->inner->validate($bearer);
        }
        return $this->results[$bearer];
    }
}
