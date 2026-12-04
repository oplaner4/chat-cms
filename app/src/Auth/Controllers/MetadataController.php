<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Config;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Authorization server metadata (RFC 8414), served at /.well-known/oauth-authorization-server and,
 * with the same body, at /.well-known/openid-configuration for clients that only try that one.
 */
final class MetadataController
{
    public function __construct(private readonly Config $config)
    {
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        $base = $this->config->baseUrl;
        return [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'revocation_endpoint' => $base . '/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['site'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ];
    }

    public function __invoke(ServerRequestInterface $r): ResponseInterface
    {
        $f = new Psr17Factory();
        return $f->createResponse(200)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'public, max-age=3600')
            ->withBody($f->createStream((string) json_encode($this->metadata(), JSON_UNESCAPED_SLASHES)));
    }
}
