<?php

declare(strict_types=1);

namespace ChatCms\Auth\Entities;

use ChatCms\Auth\Clients\ClientRecord;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/** Always a public client: no secret, PKCE required. */
final class ClientEntity implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    public function __construct(ClientRecord $record)
    {
        $this->identifier = $record->clientId;
        $this->name = $record->name;
        $this->redirectUri = $record->redirectUris;
        $this->isConfidential = false;
    }

    /** league checks this in every grant (getClientEntityOrFail) and on refresh. */
    public function supportsGrantType(string $grantType): bool
    {
        return $grantType === 'authorization_code' || $grantType === 'refresh_token';
    }
}
