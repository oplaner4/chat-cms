<?php

declare(strict_types=1);

namespace ChatCms\Auth\Repositories;

use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Entities\ClientEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

final class ClientRepository implements ClientRepositoryInterface
{
    private const GRANT_TYPES = ['authorization_code', 'refresh_token'];

    public function __construct(private readonly ClientRegistry $registry)
    {
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $record = $this->registry->find($clientIdentifier);
        return $record === null ? null : new ClientEntity($record);
    }

    /** Public clients only: no secret, and only the grants this server issues. */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return $clientSecret === null
            && in_array($grantType, self::GRANT_TYPES, true)
            && $this->registry->find($clientIdentifier) !== null;
    }
}
