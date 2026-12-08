<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Entities\UserEntity;
use ChatCms\Auth\FetchResult;
use ChatCms\Auth\Keys;
use ChatCms\Auth\ServerFactory;
use ChatCms\Auth\TokenFamilies;
use ChatCms\Config;
use ChatCms\Store\AuditLog;
use ChatCms\Store\WriteLock;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use ChatCms\Users\UserStore;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;

/** Drives league's AuthorizationServer end to end, one server per "HTTP request" as in production. */
final class ServerFactoryTest extends TestCase
{
    private const REDIRECT = 'https://a.example/cb';
    private const RESOURCE = 'https://cms.example.com/mcp';

    private TempSite $site;
    private FixedClock $clock;
    private AuthStore $store;
    private TokenFamilies $families;
    private ClientRegistry $clients;
    private ServerFactory $factory;
    private Psr17Factory $http;
    private string $clientId;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->store = new AuthStore($this->site->paths, $this->clock);
        $this->families = new TokenFamilies($this->store, $this->clock, new AuditLog($this->site->paths, $this->clock));
        $this->clients = new ClientRegistry($this->store, $this->clock, static function (string $url): FetchResult {
            throw new \LogicException('no fetch expected');
        });
        $this->factory = new ServerFactory(
            $this->site->paths,
            // github:7 is on the allow-list: a refresh re-checks it.
            new Config('https://cms.example.com', false, 20, [['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher']]),
            $this->store,
            $this->families,
            $this->clients,
            $this->clock,
            new UserStore($this->site->paths, new WriteLock($this->site->paths)),
        );
        $this->http = new Psr17Factory();
        $this->clientId = $this->clients->register(['redirect_uris' => [self::REDIRECT], 'client_name' => 'Acme'])->clientId;
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    public function test_code_exchange_starts_family_and_tokens_validate(): void
    {
        $tokens = $this->signIn('github:7');

        self::assertSame('Bearer', $tokens['token_type']);
        self::assertGreaterThan(3500, $tokens['expires_in']);
        self::assertLessThanOrEqual(3600, $tokens['expires_in']);
        $claims = self::claims($tokens['access_token']);
        self::assertSame('github:7', $claims['sub']);
        self::assertSame($this->clientId, is_array($claims['aud']) ? $claims['aud'][0] : $claims['aud']);
        self::assertSame(['site'], $claims['scopes']);
        self::assertTrue($this->families->isAccessTokenActive($claims['jti']));

        $family = $this->families->familyOfAccessToken($claims['jti']);
        self::assertNotNull($family);
        self::assertMatchesRegularExpression('/^f_[0-9a-f]{24}$/D', $family['family_id']);
        self::assertSame('github:7', $family['user_id']);
        self::assertSame($this->clientId, $family['client_id']);
        self::assertSame(self::RESOURCE, $family['resource']);

        // The JWT verifies with the published public key.
        [$h, $p, $s] = explode('.', $tokens['access_token']);
        $sig = base64_decode(strtr($s, '-_', '+/'), true);
        self::assertSame(1, openssl_verify("$h.$p", (string) $sig, (string) file_get_contents($this->factory->publicKeyPath()), OPENSSL_ALGO_SHA256));

        // The private key file keeps the mode CryptKey's permission check expects.
        self::assertSame('600', decoct(fileperms($this->site->paths->data . '/auth/keys/private.pem') & 0777));

        // The registered client is now kept beyond the 24 h given to unused ones.
        $this->clock->advance('+25 hours');
        self::assertNotNull($this->clients->find($this->clientId));
    }

    public function test_code_is_single_use_and_reuse_revokes_its_family(): void
    {
        [$code, $verifier] = $this->authorize('github:7');
        $tokens = $this->exchange($code, $verifier);
        $jti = self::claims($tokens['access_token'])['jti'];

        $e = $this->tokenError(['grant_type' => 'authorization_code', 'client_id' => $this->clientId, 'redirect_uri' => self::REDIRECT, 'code' => $code, 'code_verifier' => $verifier]);
        self::assertSame('invalid_grant', $e->getErrorType());
        self::assertFalse($this->families->isAccessTokenActive($jti));
    }

    public function test_refresh_rotation(): void
    {
        $t1 = $this->signIn('github:7');
        $r1 = $this->refreshId($t1['refresh_token']);
        $family = $this->families->familyOfAccessToken(self::claims($t1['access_token'])['jti']);

        $t2 = $this->refresh($t1['refresh_token']);

        self::assertNotSame($t1['refresh_token'], $t2['refresh_token']);
        $jti2 = self::claims($t2['access_token'])['jti'];
        self::assertTrue($this->families->isAccessTokenActive($jti2));
        self::assertSame($family, $this->families->familyOfAccessToken($jti2));
        // league revokes the access token the old refresh token belonged to
        self::assertFalse($this->families->isAccessTokenActive(self::claims($t1['access_token'])['jti']));

        $old = $this->store->get('oauth_refresh', $r1);
        self::assertNotNull($old, 'rotated refresh token is kept for reuse detection');
        self::assertSame($this->clock->now()->getTimestamp(), $old['rotated_at']);

        // The new one rotates again normally.
        $this->clock->advance('+5 minutes');
        $t3 = $this->refresh($t2['refresh_token']);
        self::assertTrue($this->families->isAccessTokenActive(self::claims($t3['access_token'])['jti']));
    }

    public function test_refresh_retry_within_grace_is_allowed(): void
    {
        $t1 = $this->signIn('github:7');
        $t2 = $this->refresh($t1['refresh_token']);

        $this->clock->advance('+10 seconds');
        $t3 = $this->refresh($t1['refresh_token']);

        $family = $this->families->familyOfAccessToken(self::claims($t2['access_token'])['jti']);
        self::assertSame($family, $this->families->familyOfAccessToken(self::claims($t3['access_token'])['jti']));
        self::assertTrue($this->families->isAccessTokenActive(self::claims($t2['access_token'])['jti']));
        self::assertTrue($this->families->isAccessTokenActive(self::claims($t3['access_token'])['jti']));
        // both children keep working
        $this->refresh($t2['refresh_token']);
        $this->refresh($t3['refresh_token']);
        self::assertSame([], (new AuditLog($this->site->paths, $this->clock))->read(10, null, 'oauth.refresh_reuse'));

        // The grace window counts from the first rotation, not from the last retry.
        $this->clock->advance('+21 seconds');
        self::assertSame('invalid_grant', $this->refreshError($t1['refresh_token'])->getErrorType());
    }

    public function test_refresh_reuse_revokes_family(): void
    {
        $t1 = $this->signIn('github:7');
        $other = $this->signIn('github:7'); // a second, unrelated family of the same person
        $t2 = $this->refresh($t1['refresh_token']);

        $this->clock->advance('+31 seconds');
        self::assertSame('invalid_grant', $this->refreshError($t1['refresh_token'])->getErrorType());
        self::assertSame('invalid_grant', $this->refreshError($t2['refresh_token'])->getErrorType());

        self::assertFalse($this->families->isAccessTokenActive(self::claims($t1['access_token'])['jti']));
        self::assertFalse($this->families->isAccessTokenActive(self::claims($t2['access_token'])['jti']));
        self::assertTrue($this->families->isAccessTokenActive(self::claims($other['access_token'])['jti']));

        $family = $this->families->familyOfAccessToken(self::claims($t2['access_token'])['jti']);
        $rows = (new AuditLog($this->site->paths, $this->clock))->read(10, null, 'oauth.refresh_reuse');
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['userId']);
        self::assertSame(['family_id' => $family['family_id'], 'client_id' => $this->clientId, 'user_id' => 'github:7'], $rows[0]['details']);
        $rec = $this->store->get('oauth_families', $family['family_id']);
        self::assertSame('refresh token reuse', $rec['reason']);
    }

    public function test_plain_pkce_is_not_issued(): void
    {
        // Our layer refuses `plain` before league (Task 7); league itself must still demand a challenge.
        try {
            $this->factory->authorizationServer(self::RESOURCE)->validateAuthorizationRequest(
                $this->http->createServerRequest('GET', 'https://cms.example.com/oauth/authorize')->withQueryParams([
                    'client_id' => $this->clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'site', 'state' => 'xyz',
                ]),
            );
            self::fail('authorization request without code_challenge accepted');
        } catch (OAuthServerException $e) {
            self::assertSame('invalid_request', $e->getErrorType());
            self::assertStringContainsString('Code challenge must be provided', (string) $e->getHint());
        }
    }

    public function test_code_without_resource_is_refused(): void
    {
        $server = $this->factory->authorizationServer();
        $req = $server->validateAuthorizationRequest($this->authorizeRequest(str_repeat('a', 43)));
        $req->setUser(new UserEntity('github:7'));
        $req->setAuthorizationApproved(true);
        $this->expectException(\LogicException::class);
        $server->completeAuthorizationRequest($req, $this->http->createResponse());
    }

    public function test_revoke_token_by_refresh_token_or_jti(): void
    {
        $a = $this->signIn('github:7');
        $b = $this->signIn('github:7');

        $this->families->revokeToken($this->refreshId($a['refresh_token']));
        $this->families->revokeToken(self::claims($b['access_token'])['jti']);
        $this->families->revokeToken('nonexistent');

        self::assertFalse($this->families->isAccessTokenActive(self::claims($a['access_token'])['jti']));
        self::assertFalse($this->families->isAccessTokenActive(self::claims($b['access_token'])['jti']));
        self::assertSame('invalid_grant', $this->refreshError($a['refresh_token'])->getErrorType());
        self::assertSame('invalid_grant', $this->refreshError($b['refresh_token'])->getErrorType());
    }

    // --- helpers ---------------------------------------------------------------------------------

    /** @return array{token_type:string, expires_in:int, access_token:string, refresh_token:string} */
    private function signIn(string $user): array
    {
        [$code, $verifier] = $this->authorize($user);
        return $this->exchange($code, $verifier);
    }

    /** @return array{0:string, 1:string} code, verifier */
    private function authorize(string $user): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $server = $this->factory->authorizationServer(self::RESOURCE);
        $req = $server->validateAuthorizationRequest($this->authorizeRequest($challenge));
        $req->setUser(new UserEntity($user));
        $req->setAuthorizationApproved(true);
        $res = $server->completeAuthorizationRequest($req, $this->http->createResponse());
        $location = $res->getHeaderLine('Location');
        self::assertStringStartsWith(self::REDIRECT . '?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        self::assertSame('xyz', $q['state']);
        return [(string) $q['code'], $verifier];
    }

    private function authorizeRequest(string $challenge): \Psr\Http\Message\ServerRequestInterface
    {
        return $this->http->createServerRequest('GET', 'https://cms.example.com/oauth/authorize')->withQueryParams([
            'client_id' => $this->clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code', 'scope' => 'site',
            'state' => 'xyz', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
    }

    /** @return array{token_type:string, expires_in:int, access_token:string, refresh_token:string} */
    private function exchange(string $code, string $verifier): array
    {
        return $this->token(['grant_type' => 'authorization_code', 'client_id' => $this->clientId, 'redirect_uri' => self::REDIRECT, 'code' => $code, 'code_verifier' => $verifier]);
    }

    /** @return array{token_type:string, expires_in:int, access_token:string, refresh_token:string} */
    private function refresh(string $refreshToken): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $refreshToken]);
    }

    private function refreshError(string $refreshToken): OAuthServerException
    {
        return $this->tokenError(['grant_type' => 'refresh_token', 'client_id' => $this->clientId, 'refresh_token' => $refreshToken]);
    }

    /** @param array<string,string> $body */
    private function token(array $body): array
    {
        $res = $this->factory->authorizationServer()->respondToAccessTokenRequest(
            $this->http->createServerRequest('POST', 'https://cms.example.com/oauth/token')->withParsedBody($body),
            $this->http->createResponse(),
        );
        self::assertSame(200, $res->getStatusCode());
        return json_decode((string) $res->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string,string> $body */
    private function tokenError(array $body): OAuthServerException
    {
        try {
            $this->token($body);
        } catch (OAuthServerException $e) {
            return $e;
        }
        self::fail('token request accepted');
    }

    /** @return array<string,mixed> */
    private static function claims(string $jwt): array
    {
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);
        return json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), true), true, 512, JSON_THROW_ON_ERROR);
    }

    /** The refresh token's identifier, from its encrypted payload (as league reads it). */
    private function refreshId(string $refreshToken): string
    {
        $key = (new Keys($this->site->paths))->encryptionKey();
        $payload = json_decode(\Defuse\Crypto\Crypto::decrypt($refreshToken, $key), true, 512, JSON_THROW_ON_ERROR);
        return $payload['refresh_token_id'];
    }
}
