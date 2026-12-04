<?php

declare(strict_types=1);

namespace ChatCms\Auth\Entities;

use ChatCms\Auth\Repositories\LeagueExpiry;
use ChatCms\Clock;
use Lcobucci\JWT\Token;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\AccessTokenTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * A signed JWT: aud = client id, sub = "provider:uid", jti = identifier, scopes = ['site'].
 * iat, nbf and exp are on the app Clock (league would stamp real time), so they agree with the
 * token's stored record and with the validator on /mcp, also under a fixed test clock.
 */
final class AccessTokenEntity implements AccessTokenEntityInterface
{
    use AccessTokenTrait;
    use EntityTrait;
    use TokenEntityTrait;

    public function __construct(private readonly Clock $clock)
    {
    }

    /** Replaces the trait's convertToJWT(): the same claims, with times taken from the Clock. */
    private function convertToJWT(): Token
    {
        $this->initJwtConfiguration();
        $now = $this->clock->now();
        $exp = (new \DateTimeImmutable('@' . LeagueExpiry::onClock($this->getExpiryDateTime(), $this->clock)));

        return $this->jwtConfiguration->builder()
            ->permittedFor($this->getClient()->getIdentifier())
            ->identifiedBy($this->getIdentifier())
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($exp)
            ->relatedTo($this->getSubjectIdentifier())
            ->withClaim('scopes', $this->getScopes())
            ->getToken($this->jwtConfiguration->signer(), $this->jwtConfiguration->signingKey());
    }
}
