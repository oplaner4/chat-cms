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
    public const string SCOPE = 'site';

    /**
     * The requested scope parameter with only the scopes this server knows, or null when none is left
     * (then league applies the default, 'site'). Unknown scopes (offline_access, openid, ...) are ignored
     * rather than refused: league would answer invalid_scope for them.
     */
    public static function knownScopes(?string $scope): ?string
    {
        $known = array_values(array_unique(array_filter(
            preg_split('/ +/', trim((string) $scope)) ?: [],
            static fn (string $s): bool => $s === self::SCOPE,
        )));
        return $known === [] ? null : implode(' ', $known);
    }

    #[\Override]
    public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface
    {
        return $identifier === self::SCOPE ? new ScopeEntity(self::SCOPE) : null;
    }

    /** @return list<ScopeEntityInterface> always ['site'], whatever was asked */
    #[\Override]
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
