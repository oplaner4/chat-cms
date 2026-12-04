<?php

declare(strict_types=1);

namespace ChatCms\Mcp\Auth;

/** Asks each validator in order; the first that accepts the token wins. */
final class CompositeTokenValidator implements TokenValidator
{
    /** @var list<TokenValidator> */
    private readonly array $validators;

    public function __construct(TokenValidator ...$validators)
    {
        $this->validators = array_values($validators);
    }

    #[\Override]
    public function validate(string $bearer): ?array
    {
        foreach ($this->validators as $v) {
            $claims = $v->validate($bearer);
            if ($claims !== null) {
                return $claims;
            }
        }
        return null;
    }
}
