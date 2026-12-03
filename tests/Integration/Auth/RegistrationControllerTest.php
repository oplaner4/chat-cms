<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\Controllers\RegistrationController;
use ChatCms\Auth\FetchResult;
use ChatCms\Auth\RateLimiter;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class RegistrationControllerTest extends TestCase
{
    private TempSite $site;
    private FixedClock $clock;
    private AuthStore $store;
    private ClientRegistry $registry;
    private RegistrationController $controller;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->store = new AuthStore($this->site->paths, $this->clock);
        $this->registry = new ClientRegistry($this->store, $this->clock, static fn (string $u): FetchResult => throw new \LogicException('no fetch'));
        $this->controller = new RegistrationController($this->registry, new RateLimiter($this->store, $this->clock));
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function post(string $body, string $contentType = 'application/json', string $ip = '203.0.113.7'): ResponseInterface
    {
        $f = new Psr17Factory();
        $req = $f->createServerRequest('POST', 'https://cms.example.com/oauth/register', ['REMOTE_ADDR' => $ip])
            ->withHeader('X-Forwarded-For', '198.51.100.99')
            ->withBody($f->createStream($body));
        if ($contentType !== '') {
            $req = $req->withHeader('Content-Type', $contentType);
        }
        return ($this->controller)($req);
    }

    /** @return array<mixed> */
    private static function json(ResponseInterface $res): array
    {
        self::assertStringStartsWith('application/json', $res->getHeaderLine('Content-Type'));
        $data = json_decode((string) $res->getBody(), true);
        self::assertIsArray($data);
        return $data;
    }

    private static function valid(array $extra = []): string
    {
        return (string) json_encode(array_merge([
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
            'client_name' => 'Claude',
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ], $extra));
    }

    public function test_registration_validates_and_returns_public_client(): void
    {
        $res = $this->post(self::valid(), 'application/json; charset=utf-8');
        self::assertSame(201, $res->getStatusCode());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $data = self::json($res);
        self::assertMatchesRegularExpression('/^c_[0-9a-f]{24}$/D', $data['client_id']);
        self::assertSame('Claude', $data['client_name']);
        self::assertSame(['https://claude.ai/api/mcp/auth_callback'], $data['redirect_uris']);
        self::assertSame('none', $data['token_endpoint_auth_method']);
        self::assertSame(['authorization_code', 'refresh_token'], $data['grant_types']);
        self::assertSame(['code'], $data['response_types']);
        self::assertSame(strtotime('2026-12-03T10:00:00Z'), $data['client_id_issued_at']);
        self::assertArrayNotHasKey('client_secret', $data);

        $rec = $this->registry->find($data['client_id']);
        self::assertNotNull($rec);
        self::assertSame('Claude', $rec->name);
        self::assertSame(['https://claude.ai/api/mcp/auth_callback'], $rec->redirectUris);

        $minimal = self::json($this->post((string) json_encode(['redirect_uris' => ['http://127.0.0.1:33418/callback']])));
        self::assertSame('Unnamed client', $minimal['client_name']);
        self::assertSame(['authorization_code', 'refresh_token'], $minimal['grant_types']);

        $dupes = self::json($this->post(self::valid(['grant_types' => ['refresh_token', 'authorization_code', 'authorization_code'], 'response_types' => ['code', 'code']])));
        self::assertSame(['authorization_code', 'refresh_token'], $dupes['grant_types']);
        self::assertSame(['code'], $dupes['response_types']);
        self::assertSame('none', $minimal['token_endpoint_auth_method']);
    }

    public function test_confidential_auth_method_is_registered_as_public(): void
    {
        foreach (['client_secret_post', 'client_secret_basic', 'private_key_jwt'] as $method) {
            $res = $this->post(self::valid(['token_endpoint_auth_method' => $method]));
            self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
            $data = self::json($res);
            self::assertSame('none', $data['token_endpoint_auth_method']);
            self::assertArrayNotHasKey('client_secret', $data);
            self::assertArrayNotHasKey('client_secret_expires_at', $data);
        }
        self::assertSame(3, $this->store->count('clients'));
    }

    public function test_registration_errors_use_rfc7591_shapes(): void
    {
        $cases = [
            [self::valid(['redirect_uris' => ['http://evil.example/cb']]), 'application/json', 'invalid_redirect_uri'],
            [self::valid(['redirect_uris' => []]), 'application/json', 'invalid_redirect_uri'],
            [(string) json_encode(['client_name' => 'x']), 'application/json', 'invalid_redirect_uri'],
            [self::valid(['grant_types' => ['implicit']]), 'application/json', 'invalid_client_metadata'],
            [self::valid(['grant_types' => ['refresh_token']]), 'application/json', 'invalid_client_metadata'],
            [self::valid(['client_name' => "Claude\u{202E}"]), 'application/json', 'invalid_client_metadata'],
            [self::valid(['client_name' => str_repeat('n', 101)]), 'application/json', 'invalid_client_metadata'],
            [self::valid(), 'text/plain', 'invalid_client_metadata'],
            [self::valid(), 'application/x-www-form-urlencoded', 'invalid_client_metadata'],
            [self::valid(), '', 'invalid_client_metadata'],
            ['{not json', 'application/json', 'invalid_client_metadata'],
            ['[]', 'application/json', 'invalid_client_metadata'],
            ['"string"', 'application/json', 'invalid_client_metadata'],
            [self::valid(['client_uri' => str_repeat('a', 17000)]), 'application/json', 'invalid_client_metadata'],
        ];
        foreach ($cases as $i => [$body, $ct, $error]) {
            $res = $this->post($body, $ct);
            self::assertSame(400, $res->getStatusCode(), "case $i");
            $data = self::json($res);
            self::assertSame($error, $data['error'], "case $i");
            self::assertIsString($data['error_description']);
            self::assertNotSame('', $data['error_description']);
        }
        self::assertSame(0, $this->store->count('clients'));
    }

    public function test_cap_and_rate_limit(): void
    {
        for ($i = 0; $i < 500; $i++) {
            $this->store->put('clients', sprintf('c_%024x', $i), ['client_id' => sprintf('c_%024x', $i)], 86400);
        }
        $res = $this->post(self::valid(), ip: '198.51.100.1');
        self::assertSame(503, $res->getStatusCode());
        self::assertSame('temporarily_unavailable', self::json($res)['error']);

        // Expired records do not count towards the cap.
        $this->clock->advance('PT86401S');
        self::assertSame(201, $this->post(self::valid(), ip: '198.51.100.1')->getStatusCode());

        for ($i = 0; $i < 20; $i++) {
            self::assertSame(201, $this->post(self::valid())->getStatusCode(), "request $i");
        }
        $res = $this->post(self::valid());
        self::assertSame(429, $res->getStatusCode());
        self::assertSame('slow_down', self::json($res)['error']);
        self::assertSame('600', $res->getHeaderLine('Retry-After'));

        // Another IP is unaffected; X-Forwarded-For is never trusted (it is the same for all requests here).
        self::assertSame(201, $this->post(self::valid(), ip: '198.51.100.2')->getStatusCode());

        $this->clock->advance('PT601S');
        self::assertSame(201, $this->post(self::valid())->getStatusCode());
    }
}
