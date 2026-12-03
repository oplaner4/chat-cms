<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\Entities\ScopeEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/** One scope, 'site'; roles stay server-side. */
final class ScopeRepository implements ScopeRepositoryInterface
{
    public const SCOPE = 'site';

    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $identifier === self::SCOPE ? new ScopeEntity(self::SCOPE) : null;
    }

    /** @return list<ScopeEntityInterface> always ['site'], whatever was asked */
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        string|null $userIdentifier = null,
        ?string $authCodeId = null,
    ): array {
        return [new ScopeEntity(self::SCOPE)];
    }
}
