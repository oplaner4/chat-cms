<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\Keys;
use ChatCms\Auth\OAuthTokenValidator;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Role;
use ChatCms\Tests\Support\OAuthHarness;
use ChatCms\Users\ManagedUser;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder;
use PHPUnit\Framework\TestCase;

final class OAuthTokenValidatorTest extends TestCase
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

    private function validator(): OAuthTokenValidator
    {
        $server = $this->h->auth->server;
        return new OAuthTokenValidator(static fn (): string => $server->publicKeyPath(), $this->h->auth->families, $this->h->app->config, $this->h->app->clock, $this->h->app->users);
    }

    /** @return array<string, mixed> */
    private static function payload(string $jwt): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
    }

    /**
     * A JWT signed with the given private key (ours by default), with a family recorded for its jti.
     *
     * @param array<string, mixed> $claims overrides: jti, sub, aud, scopes, exp (seconds from now)
     * @param array{user_id?:string, client_id?:string, resource?:string} $family
     */
    private function craft(array $claims = [], array $family = [], ?string $privateKeyPem = null): string
    {
        $clientId = $this->h->registerClient();
        $now = $this->h->clock->now();
        $jti = $claims['jti'] ?? bin2hex(random_bytes(20));
        $familyId = $this->h->auth->families->start(
            $family['user_id'] ?? ($claims['sub'] ?? 'github:8'),
            $family['client_id'] ?? ($claims['aud'] ?? $clientId),
            $family['resource'] ?? OAuthHarness::RESOURCE,
        );
        $this->h->auth->families->addAccessToken($familyId, $jti, $now->getTimestamp() + 3600);
        $key = $privateKeyPem !== null
            ? InMemory::plainText($privateKeyPem)
            : InMemory::file((new Keys($this->h->site->paths))->privateKeyPath());
        $b = (new Builder(new JoseEncoder(), ChainedFormatter::default()))
            ->identifiedBy($jti)
            ->permittedFor($claims['aud'] ?? $clientId)
            ->relatedTo($claims['sub'] ?? 'github:8')
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+' . ($claims['exp'] ?? 3600) . ' seconds'))
            ->withClaim('scopes', $claims['scopes'] ?? ['site']);
        return $b->getToken(new Sha256(), $key)->toString();
    }

    public function test_real_token_gives_claims_with_client_name(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        self::assertSame(['provider' => 'github', 'uid' => '8', 'client' => 'Test Client'], $this->validator()->validate($t['access_token']));
    }

    public function test_crafted_token_with_real_key_is_accepted_as_a_control(): void
    {
        self::assertSame('github', $this->validator()->validate($this->craft())['provider'] ?? null);
    }

    public function test_expired_token(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $this->h->clock->advance('+61 minutes');
        self::assertNull($this->validator()->validate($t['access_token']));
    }

    public function test_clock_leeway_is_five_seconds(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $this->h->clock->advance('-3 seconds');
        self::assertNotNull($this->validator()->validate($t['access_token']), 'nbf 3 s ahead');
        $this->h->clock->advance('-7 seconds');
        self::assertNull($this->validator()->validate($t['access_token']), 'nbf 10 s ahead');
    }

    public function test_tampered_signature_and_payload(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'))['access_token'];
        [$h, $p, $s] = explode('.', $t);
        $sig = base64_decode(strtr($s, '-_', '+/'));
        $sig[10] = chr(ord($sig[10]) ^ 0x01);
        self::assertNull($this->validator()->validate("$h.$p." . rtrim(strtr(base64_encode($sig), '+/', '-_'), '=')));

        $claims = self::payload($t);
        $claims['sub'] = 'github:7';
        $p2 = rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');
        self::assertNull($this->validator()->validate("$h.$p2.$s"));
    }

    public function test_token_signed_with_another_key(): void
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($res);
        openssl_pkey_export($res, $pem);
        self::assertNull($this->validator()->validate($this->craft([], [], $pem)));
    }

    public function test_corrupt_users_json_does_not_revoke_token_family(): void
    {
        $users = $this->h->app->users;
        $users->update(static fn (array $before): array => [[new ManagedUser('carol@example.com', Role::Editor, 'Carol', 'github', '42', 'github:7', '2026-12-01T10:00:00Z', '2026-12-02T10:00:00Z')], null]);
        $t = $this->h->fullLogin(new Identity('github', '42', 'Carol'));
        $claims = ['provider' => 'github', 'uid' => '42', 'client' => 'Test Client'];
        self::assertSame($claims, $this->validator()->validate($t['access_token']));

        $good = (string) file_get_contents($users->file());
        file_put_contents($users->file(), '{not json');
        try {
            $this->validator()->validate($t['access_token']);
            self::fail('expected the read failure to surface');
        } catch (\RuntimeException) {
            // the request fails; nothing is revoked
        }

        file_put_contents($users->file(), $good);
        self::assertSame($claims, $this->validator()->validate($t['access_token']));
    }

    public function test_revoked_family(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $jti = self::payload($t['access_token'])['jti'];
        $this->h->auth->families->revokeToken($jti);
        self::assertNull($this->validator()->validate($t['access_token']));
    }

    public function test_unknown_jti(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $this->h->auth->families->forgetAccessToken(self::payload($t['access_token'])['jti']);
        self::assertNull($this->validator()->validate($t['access_token']));
    }

    public function test_family_for_another_resource(): void
    {
        self::assertNull($this->validator()->validate($this->craft([], ['resource' => 'https://other.example/mcp'])));
    }

    public function test_scope_missing(): void
    {
        self::assertNull($this->validator()->validate($this->craft(['scopes' => []])));
        self::assertNull($this->validator()->validate($this->craft(['scopes' => ['other']])));
    }

    public function test_family_user_or_client_mismatch(): void
    {
        self::assertNull($this->validator()->validate($this->craft([], ['user_id' => 'github:7'])));
        self::assertNull($this->validator()->validate($this->craft([], ['client_id' => 'c_' . str_repeat('0', 24)])));
    }

    public function test_bad_subject(): void
    {
        foreach (['github', ':8', 'github:', ''] as $sub) {
            self::assertNull($this->validator()->validate($this->craft(['sub' => $sub])), $sub);
        }
    }

    public function test_client_name_comes_from_the_family_without_fetching(): void
    {
        // A CIMD client: its document is cached at sign-in, then the cache expires.
        $url = 'https://client.example.net/oauth/meta.json';
        $redirect = 'http://127.0.0.1:33418/cb';
        $this->h->auth->store->put('cimd', $url, ['client_id' => $url, 'client_name' => 'Meta Client', 'redirect_uris' => [$redirect]], 3600);
        $r = $this->h->authorizeAndContinue($url, $redirect, new Identity('github', '8', 'bob'));
        $t = $this->h->exchange($url, $redirect, $r['code'], $r['verifier']);
        self::assertSame(200, $t['status'], json_encode($t['json']));
        $this->h->auth->store->delete('cimd', $url);

        // No registry on the validation path: the stored name is used, nothing is fetched (a fetch
        // would cache the document again or, failing, leave the URL as the name).
        self::assertSame(['provider' => 'github', 'uid' => '8', 'client' => 'Meta Client'], $this->validator()->validate($t['json']['access_token']));
        self::assertNull($this->h->auth->store->get('cimd', $url));
    }

    public function test_unknown_client_falls_back_to_client_id_as_name(): void
    {
        $id = 'c_' . str_repeat('a', 24);
        self::assertSame(['provider' => 'github', 'uid' => '8', 'client' => $id], $this->validator()->validate($this->craft(['aud' => $id])));
    }

    public function test_malformed_input(): void
    {
        $v = $this->validator();
        foreach (['', 'garbage', 'a.b', 'a.b.c', 'a.b.c.d', 'a b.c.d', str_repeat('a', 8200) . '.b.c'] as $junk) {
            self::assertNull($v->validate($junk));
        }
    }
}
