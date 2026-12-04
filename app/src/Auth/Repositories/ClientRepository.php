<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Entities\ClientEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

final class ClientRepository implements ClientRepositoryInterface
{
    private const array GRANT_TYPES = ['authorization_code', 'refresh_token'];

    public function __construct(private readonly ClientRegistry $registry)
    {
    }

    #[\Override]
    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $record = $this->registry->find($clientIdentifier);
        return $record === null ? null : new ClientEntity($record);
    }

    /**
     * Public clients only: no secret (null, or '' as league passes when none was sent), and only the
     * grants this server issues. league 9 calls this for confidential clients only; for ours the grant
     * restriction is enforced by ClientEntity::supportsGrantType.
     */
    #[\Override]
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return ($clientSecret === null || $clientSecret === '')
            && in_array($grantType, self::GRANT_TYPES, true)
            && $this->registry->find($clientIdentifier) !== null;
    }
}
