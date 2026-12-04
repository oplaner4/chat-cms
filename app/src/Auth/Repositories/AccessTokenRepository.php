<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Entities\AccessTokenEntity;
use ChatCms\Auth\ExchangeContext;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Clock;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;

/**
 * Access tokens are JWTs verified by signature; their record is stored by jti. Each one belongs to a
 * family: started from the auth code on a code exchange, joined from the presented refresh token on a
 * refresh (see ExchangeContext).
 */
final class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    public function __construct(
        private readonly AuthStore $store,
        private readonly TokenFamilies $families,
        private readonly ExchangeContext $context,
        private readonly ClientRegistry $clients,
        private readonly Clock $clock,
    ) {
    }

    #[\Override]
    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new AccessTokenEntity($this->clock);
        $token->setClient($clientEntity);
        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }
        if ($userIdentifier !== null) {
            $token->setUserIdentifier($userIdentifier);
        }
        return $token;
    }

    #[\Override]
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $jti = $accessTokenEntity->getIdentifier();
        if ($this->store->get('oauth_access', $jti) !== null) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }
        $clientId = $accessTokenEntity->getClient()->getIdentifier();
        $userId = (string) $accessTokenEntity->getUserIdentifier();

        if ($this->context->refreshId !== null) {
            $familyId = $this->families->familyIdOfRefreshToken($this->context->refreshId)
                ?? throw new \LogicException('Presented refresh token has no family');
        } elseif ($this->context->codeId !== null) {
            $code = $this->store->get('oauth_codes', $this->context->codeId)
                ?? throw new \LogicException('Exchanged auth code has no record');
            if ($code['client_id'] !== $clientId || $code['user_id'] !== $userId) {
                throw new \LogicException('Auth code record does not match the token being issued');
            }
            $familyId = $this->families->start($userId, $clientId, $code['resource'], $accessTokenEntity->getClient()->getName());
            $this->store->updateExisting('oauth_codes', $this->context->codeId, static function (array $r) use ($familyId): array {
                $r['family_id'] = $familyId;
                return $r;
            }, AuthCodeRepository::TTL);
            $this->clients->markUsed($clientId);
        } else {
            throw new \LogicException('Access token issued outside a code exchange or refresh');
        }

        $this->families->addAccessToken($familyId, $jti, LeagueExpiry::onClock($accessTokenEntity->getExpiryDateTime(), $this->clock));
    }

    /** league calls this for the old access token on refresh: drops that one token, not the family. */
    #[\Override]
    public function revokeAccessToken(string $tokenId): void
    {
        $this->families->forgetAccessToken($tokenId);
    }

    #[\Override]
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return !$this->families->isAccessTokenActive($tokenId);
    }
}
