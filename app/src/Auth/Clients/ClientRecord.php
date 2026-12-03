<?php

declare(strict_types=1);

namespace ChatCms\Auth\Clients;

/** An OAuth client: dynamically registered ('registered') or described by a Client ID Metadata Document ('cimd'). */
final readonly class ClientRecord
{
    /** @param list<string> $redirectUris */
    public function __construct(
        public string $clientId,
        public string $name,
        public array $redirectUris,
        public string $kind,
        public ?string $logoUri = null,
    ) {
    }
}
