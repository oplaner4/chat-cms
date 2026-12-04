<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;

final class MetadataTest extends TestCase
{
    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = OAuthHarness::create();
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    public function test_metadata(): void
    {
        $expected = [
            'issuer' => 'http://localhost:8080',
            'authorization_endpoint' => 'http://localhost:8080/oauth/authorize',
            'token_endpoint' => 'http://localhost:8080/oauth/token',
            'registration_endpoint' => 'http://localhost:8080/oauth/register',
            'revocation_endpoint' => 'http://localhost:8080/oauth/revoke',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['site'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ];
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/openid-configuration'] as $path) {
            $res = $this->h->request('GET', $path);
            self::assertSame(200, $res->getStatusCode(), $path);
            self::assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
            self::assertSame('public, max-age=3600', $res->getHeaderLine('Cache-Control'));
            $json = json_decode((string) $res->getBody(), true);
            ksort($expected);
            ksort($json);
            self::assertSame($expected, $json, $path);
        }
        self::assertSame(405, $this->h->request('POST', '/.well-known/oauth-authorization-server')->getStatusCode());
    }
}
