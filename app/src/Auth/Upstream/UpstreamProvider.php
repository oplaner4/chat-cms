<?php

declare(strict_types=1);

namespace ChatCms\Auth\Upstream;

use ChatCms\Error\UpstreamFailed;

interface UpstreamProvider
{
    /** 'github' | 'oidc' | 'dev' */
    public function name(): string;

    /** @return array{url:string, verifier:string} PKCE S256 towards the upstream where supported */
    public function authorizationUrl(string $state, string $redirectUri): array;

    /** @throws UpstreamFailed */
    public function identity(string $code, string $verifier, string $redirectUri): Identity;
}
