<?php

declare(strict_types=1);

namespace ChatCms\Auth\Entities;

use League\OAuth2\Server\Entities\UserEntityInterface;

/** The signed-in person as league sees them: identifier "{provider}:{uid}", e.g. "github:1234567". */
final class UserEntity implements UserEntityInterface
{
    public function __construct(private readonly string $identifier)
    {
        if (preg_match('/^[^\s:]+:\S+$/D', $identifier) !== 1) {
            throw new \InvalidArgumentException('User identifier must be "provider:uid"');
        }
    }

    public static function of(string $provider, string|int $uid): self
    {
        return new self($provider . ':' . $uid);
    }

    #[\Override]
    public function getIdentifier(): string
    {
        return $this->identifier;
    }
}
