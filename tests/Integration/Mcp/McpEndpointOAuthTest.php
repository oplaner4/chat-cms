<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\App;
use ChatCms\Auth\Keys;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Config;
use ChatCms\Tests\Support\OAuthHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/** OAuth access tokens from the real authorization flow, used on the real /mcp handle path. */
final class McpEndpointOAuthTest extends TestCase
{
    private const DEV_TOKEN = 'bob-dev-token-0123456789abcdef01234567';
    private const ALICE = ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'];
    private const BOB = ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'];

    private OAuthHarness $h;
    private int $id = 0;

    protected function setUp(): void
    {
        $this->h = OAuthHarness::create();
        $this->writeConfig([self::ALICE, self::BOB]);
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    /** @param list<array<string, mixed>> $users */
    private function writeConfig(array $users, bool $signin = true): void
    {
        $config = [
            'base_url' => OAuthHarness::BASE,
            'users' => $users,
            'dev_tokens' => [self::DEV_TOKEN => ['provider' => 'github', 'id' => 8, 'client' => 'dev']],
        ];
        if ($signin) {
            $config['signin'] = ['provider' => 'github', 'client_id' => 'gh-client', 'client_secret' => 'gh-secret'];
        }
        file_put_contents($this->h->site->paths->app . '/config.php', '<?php return ' . var_export($config, true) . ';');
    }

    /** A fresh App and endpoint from the config on disk, as the next HTTP request would build them. */
    private function call(?string $token, bool $devAuth = false, string $tool = 'describe_site'): ResponseInterface
    {
        $message = ['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => new \stdClass()]];
        $headers = ['Host' => 'localhost:8080', 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $app = App::boot($this->h->site->paths, Config::fromFile($this->h->site->paths->app . '/config.php'), $this->h->clock);
        return $app->mcp($devAuth)->handle(new ServerRequest('POST', OAuthHarness::RESOURCE, $headers, json_encode($message, JSON_THROW_ON_ERROR)));
    }

    /** @return array<string, mixed> the tools/call result */
    private function toolResult(ResponseInterface $r): array
    {
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        return json_decode((string) $r->getBody(), true)['result'];
    }

    public function test_oauth_access_token_calls_tools(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        $res = $this->toolResult($this->call($t['access_token']));
        self::assertFalse($res['isError'] ?? false, json_encode($res));
        self::assertSame('bob', $res['structuredContent']['you']['name']);
        self::assertSame('editor', $res['structuredContent']['you']['role']);
    }

    public function test_revoked_or_removed_user_is_refused_immediately(): void
    {
        // Revoked: the very next call is 401.
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        self::assertFalse($this->toolResult($this->call($t['access_token']))['isError'] ?? false);
        self::assertSame(200, $this->h->request('POST', '/oauth/revoke', ['token' => $t['access_token']])->getStatusCode());
        $r = $this->call($t['access_token']);
        self::assertSame(401, $r->getStatusCode());
        self::assertStringContainsString('error="invalid_token"', $r->getHeaderLine('WWW-Authenticate'));

        // Removed from config.php while the token is still valid: the next call is a NotAllowed tool error.
        $t2 = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        self::assertFalse($this->toolResult($this->call($t2['access_token']))['isError'] ?? false);
        $this->writeConfig([self::ALICE]);
        $res = $this->toolResult($this->call($t2['access_token']));
        self::assertTrue($res['isError']);
        self::assertSame('NotAllowed', $res['structuredContent']['error']);
        // That revoked the token's family: adding bob back does not revive it.
        $this->writeConfig([self::ALICE, self::BOB]);
        self::assertSame(401, $this->call($t2['access_token'])->getStatusCode());
        $refresh = $this->h->request('POST', '/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $t2['client_id'], 'refresh_token' => $t2['refresh_token']]);
        self::assertSame(400, $refresh->getStatusCode());
        self::assertSame('invalid_grant', json_decode((string) $refresh->getBody(), true)['error']);
        // Dev tokens are untouched by this.
        self::assertSame(200, $this->call(self::DEV_TOKEN, devAuth: true)->getStatusCode());
    }

    public function test_expired_tampered_or_foreign_tokens(): void
    {
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'))['access_token'];
        [$h, $p, $s] = explode('.', $t);

        // Flipped signature byte.
        $sig = base64_decode(strtr($s, '-_', '+/'));
        $sig[0] = chr(ord($sig[0]) ^ 0x80);
        self::assertSame(401, $this->call("$h.$p." . rtrim(strtr(base64_encode($sig), '+/', '-_'), '='))->getStatusCode());

        // Same header and payload, signed by another key.
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($other);
        openssl_sign("$h.$p", $foreign, $other, OPENSSL_ALGO_SHA256);
        self::assertSame(401, $this->call("$h.$p." . rtrim(strtr(base64_encode($foreign), '+/', '-_'), '='))->getStatusCode());

        // The genuine token still works, then expires.
        self::assertSame(200, $this->call($t)->getStatusCode());
        $this->h->clock->advance('+61 minutes');
        self::assertSame(401, $this->call($t)->getStatusCode());
    }

    public function test_dev_tokens_still_work_when_enabled(): void
    {
        $on = $this->toolResult($this->call(self::DEV_TOKEN, devAuth: true));
        self::assertSame('bob', $on['structuredContent']['you']['name']);
        self::assertSame(401, $this->call(self::DEV_TOKEN, devAuth: false)->getStatusCode());

        // OAuth tokens work whether dev tokens are on or off.
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        self::assertSame(200, $this->call($t['access_token'], devAuth: true)->getStatusCode());
    }

    public function test_without_signin_only_dev_tokens_count_and_no_keys_are_made(): void
    {
        $keysDir = $this->h->site->paths->data . '/auth/keys';
        $this->writeConfig([self::ALICE, self::BOB], signin: false);
        self::assertDirectoryDoesNotExist($keysDir);
        self::assertSame(401, $this->call('a.b.c')->getStatusCode());
        self::assertDirectoryDoesNotExist($keysDir);
        self::assertSame(200, $this->call(self::DEV_TOKEN, devAuth: true)->getStatusCode());

        // Once sign-in is configured, OAuth tokens count.
        $this->writeConfig([self::ALICE, self::BOB]);
        $t = $this->h->fullLogin(new Identity('github', '8', 'bob'));
        self::assertSame(200, $this->call($t['access_token'])->getStatusCode());
        self::assertFileExists((new Keys($this->h->site->paths))->publicKeyPath());
    }

    public function test_key_failure_does_not_break_dev_tokens(): void
    {
        // data/auth is a file: the key pair cannot be generated.
        $auth = $this->h->site->paths->data . '/auth';
        self::assertDirectoryDoesNotExist($auth);
        file_put_contents($auth, 'not a directory');
        self::assertSame(401, $this->call('a.b.c')->getStatusCode());
        self::assertSame(200, $this->call(self::DEV_TOKEN, devAuth: true)->getStatusCode());
    }

    public function test_missing_token_gets_a_challenge_with_the_site_scope(): void
    {
        $r = $this->call(null);
        self::assertSame(401, $r->getStatusCode());
        self::assertStringContainsString('scope="site"', $r->getHeaderLine('WWW-Authenticate'));
    }
}
