<?php

declare(strict_types=1);

namespace ChatCms\Tests\Support;

use ChatCms\App;
use ChatCms\Auth\AuthApp;
use ChatCms\Auth\Http\Router;
use ChatCms\Auth\Upstream\Identity;
use ChatCms\Config;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

/**
 * An installed TempSite (base http://localhost:8080, so cookies carry no __Host- prefix) with users
 * alice (github 7, publisher) and bob (github 8, editor), the auth routes on a Router and a FakeUpstream.
 * request() sends exactly the cookies given; browse() keeps a cookie jar like a browser.
 */
final class OAuthHarness
{
    public const BASE = 'http://localhost:8080';
    public const RESOURCE = self::BASE . '/mcp';
    public const IP = '203.0.113.5';

    /** @var array<string, string> cookie name => value */
    public array $jar = [];

    public string $ip = self::IP;

    private function __construct(
        public App $app,
        public AuthApp $auth,
        public readonly TempSite $site,
        public readonly FixedClock $clock,
        public readonly FakeUpstream $upstream,
        private Router $router,
        private readonly bool $devAuth,
        private readonly bool $fakeUpstream,
    ) {
    }

    /**
     * @param array<string, mixed> $config       merged over the default config (base_url, users)
     * @param bool                 $fakeUpstream false: the upstream is built from config (e.g. the dev provider)
     */
    public static function create(array $config = [], bool $devAuth = false, bool $fakeUpstream = true): self
    {
        $site = TempSite::createFromShipped();
        // The system pages ship with the code under app/templates-system.
        mkdir($site->paths->app . '/templates-system');
        foreach (glob(dirname(__DIR__, 2) . '/app/templates-system/*.twig') ?: [] as $t) {
            copy($t, $site->paths->app . '/templates-system/' . basename($t));
        }
        $users = [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
            ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'],
        ];
        file_put_contents($site->paths->app . '/config.php', '<?php return ' . var_export(array_merge(['base_url' => self::BASE, 'users' => $users], $config), true) . ';');
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $app = App::boot($site->paths, Config::fromFile($site->paths->app . '/config.php'), $clock);
        $app->installer->install();
        $upstream = new FakeUpstream();
        $auth = AuthApp::boot($app, $devAuth, $fakeUpstream ? $upstream : null);
        $router = new Router();
        $auth->routes($router);
        return new self($app, $auth, $site, $clock, $upstream, $router, $devAuth, $fakeUpstream);
    }

    /**
     * Rewrites app/config.php and boots again, as the next request would; the stored records stay.
     * @param callable(array<string, mixed>): array<string, mixed> $fn
     */
    public function reconfigure(callable $fn): void
    {
        $file = $this->site->paths->app . '/config.php';
        file_put_contents($file, '<?php return ' . var_export($fn(require $file), true) . ';');
        $this->app = App::boot($this->site->paths, Config::fromFile($file), $this->clock);
        $this->auth = AuthApp::boot($this->app, $this->devAuth, $this->fakeUpstream ? $this->upstream : null);
        $this->router = new Router();
        $this->auth->routes($this->router);
    }

    public function destroy(): void
    {
        $this->site->destroy();
    }

    /**
     * @param array<string, string> $body    form fields (POST)
     * @param array<string, string> $cookies cookie name => value, sent as given
     * @param array<string, string> $headers
     */
    public function request(string $method, string $uri, array $body = [], array $cookies = [], array $headers = []): ResponseInterface
    {
        $f = new Psr17Factory();
        $url = str_starts_with($uri, 'http') ? $uri : self::BASE . $uri;
        $req = $f->createServerRequest($method, $url, ['REMOTE_ADDR' => $this->ip]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $req = $req->withQueryParams($query);
        if ($method !== 'GET') {
            $req = $req->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($f->createStream(http_build_query($body)))
                ->withParsedBody($body);
        }
        if ($cookies !== []) {
            $req = $req->withHeader('Cookie', implode('; ', array_map(static fn (string $k, string $v): string => "$k=$v", array_keys($cookies), $cookies)));
        }
        foreach ($headers as $k => $v) {
            $req = $req->withHeader($k, $v);
        }
        return $this->router->dispatch($req);
    }

    /** Like request(), with this harness's cookie jar sent and updated. */
    public function browse(string $method, string $uri, array $body = []): ResponseInterface
    {
        $res = $this->request($method, $uri, $body, $this->jar);
        foreach (self::setCookies($res) as $name => [$value, $maxAge]) {
            if ($maxAge <= 0 || $value === '') {
                unset($this->jar[$name]);
            } else {
                $this->jar[$name] = $value;
            }
        }
        return $res;
    }

    /** @return array<string, array{0:string, 1:int}> name => [value, max-age] */
    public static function setCookies(ResponseInterface $res): array
    {
        $out = [];
        foreach ($res->getHeader('Set-Cookie') as $line) {
            $parts = array_map('trim', explode(';', $line));
            [$name, $value] = explode('=', array_shift($parts), 2);
            $maxAge = PHP_INT_MAX;
            foreach ($parts as $p) {
                if (stripos($p, 'Max-Age=') === 0) {
                    $maxAge = (int) substr($p, 8);
                }
            }
            $out[$name] = [$value, $maxAge];
        }
        return $out;
    }

    public function registerClient(string $redirect = 'http://127.0.0.1:33418/cb', string $name = 'Test Client'): string
    {
        return $this->auth->clients->register(['redirect_uris' => [$redirect], 'client_name' => $name])->clientId;
    }

    /** What the fake upstream returns next; null makes it fail. */
    public function signInAs(?Identity $who): void
    {
        $this->upstream->willReturn($who);
    }

    /** @return array{0:string, 1:string} [verifier, S256 challenge] */
    public static function pkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /** @param array<string, string|null> $overrides null removes a parameter */
    public static function authorizeUri(string $clientId, string $redirect, string $challenge, array $overrides = []): string
    {
        $q = array_merge([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'state' => 'st-123',
            'scope' => 'site',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => self::RESOURCE,
        ], $overrides);
        return '/oauth/authorize?' . http_build_query(array_filter($q, static fn ($v): bool => $v !== null));
    }

    public static function csrf(ResponseInterface $res): string
    {
        Assert::assertSame(1, preg_match('/name="csrf" value="([0-9a-f]+)"/', (string) $res->getBody(), $m), 'no CSRF field on the page');
        return $m[1];
    }

    /** @return array<string, string> */
    public static function query(string $location): array
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        return $q;
    }

    /**
     * Browser part of a login: authorize → (consent) → upstream → callback → continue.
     * @return array{code:string, verifier:string, location:string}
     */
    public function authorizeAndContinue(string $clientId, string $redirect, Identity $who): array
    {
        [$verifier, $challenge] = self::pkce();
        $res = $this->browse('GET', self::authorizeUri($clientId, $redirect, $challenge));
        if ($res->getStatusCode() === 200) {
            $res = $this->browse('POST', '/oauth/consent', ['csrf' => self::csrf($res), 'decision' => 'approve']);
        }
        Assert::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $upstream = $res->getHeaderLine('Location');
        Assert::assertStringStartsWith(FakeUpstream::ORIGIN . '/authorize?', $upstream);
        $state = self::query($upstream)['state'];

        $this->signInAs($who);
        $issued = $this->browse('GET', '/oauth/callback?' . http_build_query(['code' => 'upstream-code', 'state' => $state]));
        Assert::assertSame(200, $issued->getStatusCode(), (string) $issued->getBody());
        $res = $this->browse('POST', '/oauth/continue', ['csrf' => self::csrf($issued)]);
        Assert::assertSame(302, $res->getStatusCode(), (string) $res->getBody());
        $location = $res->getHeaderLine('Location');
        $q = self::query($location);
        Assert::assertArrayHasKey('code', $q);
        return ['code' => $q['code'], 'verifier' => $verifier, 'location' => $location];
    }

    /** @return array<string, mixed> */
    public function exchange(string $clientId, string $redirect, string $code, string $verifier, array $extra = []): array
    {
        $res = $this->request('POST', '/oauth/token', array_merge([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'code' => $code,
            'code_verifier' => $verifier,
        ], $extra));
        return ['status' => $res->getStatusCode(), 'json' => json_decode((string) $res->getBody(), true), 'response' => $res];
    }

    /**
     * Runs register → authorize → consent → upstream → callback → continue → token.
     * @return array{access_token:string, refresh_token:string, client_id:string}
     */
    public function fullLogin(Identity $who): array
    {
        $redirect = 'http://127.0.0.1:33418/cb';
        $clientId = $this->registerClient($redirect);
        $r = $this->authorizeAndContinue($clientId, $redirect, $who);
        $t = $this->exchange($clientId, $redirect, $r['code'], $r['verifier']);
        Assert::assertSame(200, $t['status'], json_encode($t['json']));
        return ['access_token' => $t['json']['access_token'], 'refresh_token' => $t['json']['refresh_token'], 'client_id' => $clientId];
    }
}
