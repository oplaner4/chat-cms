<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\Entities\RefreshTokenEntity;
use ChatCms\Auth\ExchangeContext;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Clock;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/** Refresh tokens are league's encrypted payloads; TokenFamilies keeps their records by identifier. */
final class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private readonly TokenFamilies $families,
        private readonly ExchangeContext $context,
        private readonly Clock $clock,
    ) {
    }

    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    /** Joins the family of the access token it is issued with. */
    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $id = $refreshTokenEntity->getIdentifier();
        if ($this->families->familyIdOfRefreshToken($id) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $family = $this->families->familyOfAccessToken($refreshTokenEntity->getAccessToken()->getIdentifier())
            ?? throw new \LogicException('Refresh token issued without a stored access token');
        $this->families->addRefreshToken($family['family_id'], $id, LeagueExpiry::onClock($refreshTokenEntity->getExpiryDateTime(), $this->clock));
    }

    /** league calls this when it rotates: the old token is kept, marked rotated, for reuse detection. */
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->families->rotate($tokenId);
    }

    /** True for 'reused' (the family is revoked by now) and 'unknown' (also: expired, revoked family). */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $state = $this->families->presentRefreshToken($tokenId);
        if ($state === 'ok' || $state === 'grace') {
            $this->context->refreshId = $tokenId;
            return false;
        }
        return true;
    }
}
