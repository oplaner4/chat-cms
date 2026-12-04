<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Upstream\Identity;
use ChatCms\Tests\Support\OAuthHarness;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class TokenEndpointTest extends TestCase
{
    private const REDIRECT = 'http://127.0.0.1:33418/cb';

    private OAuthHarness $h;

    protected function setUp(): void
    {
        $this->h = OAuthHarness::create();
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    private static function assertJsonError(ResponseInterface $res, int $status, string $error): void
    {
        self::assertSame($status, $res->getStatusCode(), (string) $res->getBody());
        self::assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $res->getHeaderLine('Pragma'));
        $json = json_decode((string) $res->getBody(), true);
        self::assertSame($error, $json['error'] ?? null, (string) $res->getBody());
    }

    private static function jti(string $jwt): string
    {
        return json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true)['jti'];
    }

    public function test_token_endpoint_resource_and_errors(): void
    {
        $id = $this->h->registerClient();
        $r = $this->h->authorizeAndContinue($id, self::REDIRECT, new Identity('github', '7', 'alice'));

        // wrong verifier
        [$other] = OAuthHarness::pkce();
        $t = $this->h->exchange($id, self::REDIRECT, $r['code'], $other);
        self::assertJsonError($t['response'], 400, 'invalid_grant');

        // resource mismatch: refused before league sees the code
        $r = $this->h->authorizeAndContinue($id, self::REDIRECT, new Identity('github', '7', 'alice'));
        $t = $this->h->exchange($id, self::REDIRECT, $r['code'], $r['verifier'], ['resource' => 'https://other.example/mcp']);
        self::assertJsonError($t['response'], 400, 'invalid_target');

        // the right resource works
        $t = $this->h->exchange($id, self::REDIRECT, $r['code'], $r['verifier'], ['resource' => OAuthHarness::RESOURCE]);
        self::assertSame(200, $t['status'], json_encode($t['json']));
        self::assertSame('no-store', $t['response']->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $t['response']->getHeaderLine('Pragma'));
        self::assertSame('Bearer', $t['json']['token_type']);

        // code reuse
        $again = $this->h->exchange($id, self::REDIRECT, $r['code'], $r['verifier']);
        self::assertJsonError($again['response'], 400, 'invalid_grant');

        // unsupported grant, missing parameters
        self::assertJsonError($this->h->request('POST', '/oauth/token', ['grant_type' => 'password', 'client_id' => $id]), 400, 'unsupported_grant_type');
        self::assertJsonError($this->h->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $id]), 400, 'invalid_request');

        // refresh with resource
        $login = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $res = $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $login['client_id'], 'refresh_token' => $login['refresh_token'], 'resource' => 'https://x/mcp']);
        self::assertJsonError($res, 400, 'invalid_target');
        $res = $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $login['client_id'], 'refresh_token' => $login['refresh_token'], 'resource' => OAuthHarness::RESOURCE]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function test_token_endpoint_reads_a_raw_form_body(): void
    {
        $id = $this->h->registerClient();
        $r = $this->h->authorizeAndContinue($id, self::REDIRECT, new Identity('github', '7', 'alice'));
        $f = new \Nyholm\Psr7\Factory\Psr17Factory();
        $req = $f->createServerRequest('POST', OAuthHarness::BASE . '/oauth/token', ['REMOTE_ADDR' => OAuthHarness::IP])
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8')
            ->withBody($f->createStream(http_build_query(['grant_type' => 'authorization_code', 'client_id' => $id, 'redirect_uri' => self::REDIRECT, 'code' => $r['code'], 'code_verifier' => $r['verifier']])));
        $router = new \ChatCms\Auth\Http\Router();
        $this->h->auth->routes($router);
        $res = $router->dispatch($req);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
    }

    public function test_revoke_endpoint(): void
    {
        $fam = $this->h->auth->families;

        // refresh token
        $t = $this->h->fullLogin(new Identity('github', '7', 'alice'));
        $res = $this->h->request('POST', '/oauth/revoke', ['token' => $t['refresh_token'], 'token_type_hint' => 'refresh_token', 'client_id' => $t['client_id']]);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('', (string) $res->getBody());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $refresh = $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $t['client_id'], 'refresh_token' => $t['refresh_token']]);
        self::assertJsonError($refresh, 400, 'invalid_grant');
        self::assertFalse($fam->isAccessTokenActive(self::jti($t['access_token'])), 'access token of family inactive');

        // access token (wrong hint is only a hint)
        $t2 = $this->h->fullLogin(new Identity('github', '7', 'alice'));
        $res = $this->h->request('POST', '/oauth/revoke', ['token' => $t2['access_token'], 'token_type_hint' => 'refresh_token']);
        self::assertSame(200, $res->getStatusCode());
        self::assertFalse($fam->isAccessTokenActive(self::jti($t2['access_token'])));
        $refresh = $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $t2['client_id'], 'refresh_token' => $t2['refresh_token']]);
        self::assertJsonError($refresh, 400, 'invalid_grant');

        // A forged JWT (signature not ours) with a real jti revokes nothing.
        $t3 = $this->h->fullLogin(new Identity('github', '7', 'alice'));
        [$hdr, $payload] = explode('.', $t3['access_token']);
        $forged = "$hdr.$payload." . rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '=');
        self::assertSame(200, $this->h->request('POST', '/oauth/revoke', ['token' => $forged])->getStatusCode());
        self::assertTrue($fam->isAccessTokenActive(self::jti($t3['access_token'])));

        // unknown tokens: still 200
        foreach (['garbage', 'a.b.c', str_repeat('x', 300)] as $junk) {
            $res = $this->h->request('POST', '/oauth/revoke', ['token' => $junk]);
            self::assertSame(200, $res->getStatusCode());
            self::assertSame('', (string) $res->getBody());
        }
        // missing token parameter
        self::assertJsonError($this->h->request('POST', '/oauth/revoke', []), 400, 'invalid_request');
        self::assertTrue($fam->isAccessTokenActive(self::jti($t3['access_token'])));
    }

    public function test_refresh_rechecks_the_allow_list(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $refresh = fn (): ResponseInterface => $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $t['client_id'], 'refresh_token' => $t['refresh_token']]);
        $users = null;
        $this->h->reconfigure(static function (array $c) use (&$users): array {
            $users = $c['users'];
            $c['users'] = array_values(array_filter($c['users'], static fn (array $u): bool => $u['id'] !== 8));
            return $c;
        });

        self::assertJsonError($refresh(), 400, 'invalid_grant');
        $jti = self::jti($t['access_token']);
        self::assertFalse($this->h->auth->families->isAccessTokenActive($jti), 'family revoked');
        $family = $this->h->auth->store->get('oauth_families', $this->h->auth->families->familyOfAccessToken($jti)['family_id']);
        self::assertSame('user removed', $family['reason']);

        // Adding bob back does not revive the old tokens.
        $this->h->reconfigure(static function (array $c) use ($users): array {
            $c['users'] = $users;
            return $c;
        });
        self::assertJsonError($refresh(), 400, 'invalid_grant');
        self::assertFalse($this->h->auth->families->isAccessTokenActive($jti));
    }

    public function test_token_rate_limit(): void
    {
        for ($i = 0; $i < 120; $i++) {
            self::assertSame(400, $this->h->request('POST', '/oauth/token', ['grant_type' => 'password'])->getStatusCode());
        }
        $res = $this->h->request('POST', '/oauth/token', ['grant_type' => 'password']);
        self::assertSame(429, $res->getStatusCode());
        self::assertSame('slow_down', json_decode((string) $res->getBody(), true)['error']);
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        // revocation shares the bucket
        self::assertSame(429, $this->h->request('POST', '/oauth/revoke', ['token' => 'x'])->getStatusCode());
    }
}
