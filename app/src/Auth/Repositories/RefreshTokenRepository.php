<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\Entities\RefreshTokenEntity;
use ChatCms\Auth\ExchangeContext;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Clock;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Users\UserStore;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/** Refresh tokens are league's encrypted payloads; TokenFamilies keeps their records by identifier. */
final class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private readonly TokenFamilies $families,
        private readonly ExchangeContext $context,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly UserStore $users,
    ) {
    }

    #[\Override]
    public function getNewRefreshToken(): ?RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    /** Joins the family of the access token it is issued with. */
    #[\Override]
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
    #[\Override]
    public function revokeRefreshToken(string $tokenId): void
    {
        $this->families->rotate($tokenId);
    }

    /**
     * True for 'reused' (the family is revoked by now) and 'unknown' (also: expired, revoked family).
     * A person no longer on the allow-list: the family is revoked ('user removed'), so adding them back
     * later does not revive it, and the answer is invalid_grant.
     *
     * @throws OAuthServerException
     */
    #[\Override]
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        $state = $this->families->presentRefreshToken($tokenId);
        if ($state !== 'ok' && $state !== 'grace') {
            return true;
        }
        $familyId = $this->families->familyIdOfRefreshToken($tokenId);
        $userId = $familyId === null ? null : $this->families->userOfFamily($familyId);
        if ($familyId === null || $userId === null || !$this->allowed($userId)) {
            if ($familyId !== null) {
                $this->families->revokeFamily($familyId, 'user removed');
            }
            throw OAuthServerException::invalidGrant('The person is no longer allowed to edit this site');
        }
        $this->context->refreshId = $tokenId;
        return false;
    }

    /** $userId is "provider:uid", checked as ActorResolver does for /mcp. */
    private function allowed(string $userId): bool
    {
        if (preg_match('/^([^:]+):(.+)$/sD', $userId, $m) !== 1) {
            return false;
        }
        try {
            (new ActorResolver($this->config, $this->users))->resolve(['provider' => $m[1], 'uid' => $m[2], 'client' => '']);
            return true;
        } catch (NotAllowed) {
            return false;
        }
    }
}
