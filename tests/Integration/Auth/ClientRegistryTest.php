<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Auth;

use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Clients\ClientRegistry;
use ChatCms\Auth\FetchResult;
use ChatCms\Auth\Repositories\ClientRepository;
use ChatCms\Auth\Repositories\ScopeRepository;
use ChatCms\Auth\SafeFetcher;
use ChatCms\Error\FetchRefused;
use ChatCms\Error\ValidationFailed;
use ChatCms\Schema\FieldError;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientRegistryTest extends TestCase
{
    private const CIMD = 'https://client.example.com/oauth/metadata.json';

    private TempSite $site;
    private FixedClock $clock;
    private AuthStore $store;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $this->clock = new FixedClock('2026-12-03T10:00:00Z');
        $this->store = new AuthStore($this->site->paths, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function registry(?\Closure $fetch = null): ClientRegistry
    {
        return new ClientRegistry($this->store, $this->clock, $fetch ?? static function (string $url): FetchResult {
            throw new \LogicException('no fetch expected');
        });
    }

    #[DataProvider('badRedirects')]
    public function test_redirect_rules(string $uri, bool $ok): void
    {
        self::assertSame($ok, ClientRegistry::isAllowedRedirect($uri));
    }

    public static function badRedirects(): array
    {
        return [
            ['https://claude.ai/api/mcp/auth_callback', true],
            ['http://127.0.0.1:33418/callback', true],
            ['http://localhost/cb', true],
            ['http://localhost:8080/a/b?x=1', true],
            ['http://127.0.0.1/', true],
            ['https://example.com:8443/cb?state=1', true],
            ['http://example.com/cb', false],
            ['https://example.com/cb#frag', false],
            ['https://example.com/cb#', false],
            ['javascript:alert(1)', false],
            ['https://user@example.com/cb', false],
            ['https://user:pw@example.com/cb', false],
            ['http://127.0.0.1.evil.com/cb', false],
            ['http://localhost.evil.com/cb', false],
            ['http://127.0.0.1@evil.com/cb', false],
            ['https://example.com./cb', false],
            ['http://localhost./cb', false],
            ['https:///cb', false],
            ['https:/example.com/cb', false],
            ['https://exa mple.com/cb', false],
            ["https://example.com/cb\n", false],
            ["https://example.com/\x00cb", false],
            ['https://example.com\\@evil.com/cb', false],
            ['ftp://example.com/cb', false],
            ['', false],
            ['https://example.com/' . str_repeat('a', 2000), false],
        ];
    }

    public function test_register_validates_metadata(): void
    {
        $r = $this->registry();
        $rec = $r->register(['redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'], 'logo_uri' => 'https://x.example/logo.png']);
        self::assertSame('Unnamed client', $rec->name);
        self::assertSame('registered', $rec->kind);
        self::assertNull($rec->logoUri);
        self::assertMatchesRegularExpression('/^c_[0-9a-f]{24}$/D', $rec->clientId);

        $cases = [
            '/redirect_uris' => [[], ['redirect_uris' => []], ['redirect_uris' => 'https://a.example/cb'],
                ['redirect_uris' => array_fill(0, 6, 'https://a.example/cb')], ['redirect_uris' => ['http://evil.example/cb']], ['redirect_uris' => [5]]],
            '/client_name' => [['redirect_uris' => ['https://a.example/cb'], 'client_name' => ''],
                ['redirect_uris' => ['https://a.example/cb'], 'client_name' => str_repeat('x', 101)],
                ['redirect_uris' => ['https://a.example/cb'], 'client_name' => 5]],
            '/token_endpoint_auth_method' => [['redirect_uris' => ['https://a.example/cb'], 'token_endpoint_auth_method' => 'client_secret_basic']],
            '/grant_types' => [['redirect_uris' => ['https://a.example/cb'], 'grant_types' => ['client_credentials']]],
            '/response_types' => [['redirect_uris' => ['https://a.example/cb'], 'response_types' => ['token']]],
        ];
        foreach ($cases as $path => $list) {
            foreach ($list as $i => $metadata) {
                try {
                    $r->register($metadata);
                    self::fail("$path #$i accepted");
                } catch (ValidationFailed $e) {
                    self::assertContains($path, array_map(static fn (FieldError $f): string => $f->path, $e->errors), "$path #$i");
                }
            }
        }
        self::assertSame(1, $this->store->count('clients'));
    }

    public function test_unused_registered_client_expires_used_one_stays(): void
    {
        $r = $this->registry();
        $unused = $r->register(['redirect_uris' => ['https://a.example/cb'], 'client_name' => 'Unused']);
        $used = $r->register(['redirect_uris' => ['https://b.example/cb'], 'client_name' => 'Used']);
        $r->markUsed($used->clientId);
        $this->clock->advance('PT25H');
        self::assertNull($r->find($unused->clientId));
        $found = $r->find($used->clientId);
        self::assertNotNull($found);
        self::assertSame('Used', $found->name);
        self::assertSame(['https://b.example/cb'], $found->redirectUris);
        $this->clock->advance('P398D');
        self::assertNotNull($r->find($used->clientId));
        self::assertNull($r->find('c_' . str_repeat('0', 24)));
        self::assertNull($r->find('../../etc/passwd'));
    }

    private static function doc(array $overrides = []): string
    {
        return (string) json_encode(array_merge([
            'client_id' => self::CIMD,
            'client_name' => 'Example Client',
            'redirect_uris' => ['https://client.example.com/cb', 'http://127.0.0.1/cb'],
        ], $overrides));
    }

    public function test_cimd_document_is_validated_and_cached(): void
    {
        $calls = 0;
        $r = $this->registry(function (string $url) use (&$calls): FetchResult {
            $calls++;
            self::assertSame(self::CIMD, $url);
            return new FetchResult(200, ['content-type' => 'application/json; charset=utf-8', 'cache-control' => 'public, max-age=60'], self::doc());
        });
        $rec = $r->find(self::CIMD);
        self::assertNotNull($rec);
        self::assertSame('cimd', $rec->kind);
        self::assertSame(self::CIMD, $rec->clientId);
        self::assertSame('Example Client', $rec->name);
        self::assertSame(['https://client.example.com/cb', 'http://127.0.0.1/cb'], $rec->redirectUris);
        self::assertSame(1, $calls);

        $this->clock->advance('PT59S');
        self::assertNotNull($r->find(self::CIMD));
        self::assertSame(1, $calls);

        $this->clock->advance('PT2S');
        self::assertNotNull($r->find(self::CIMD));
        self::assertSame(2, $calls);
    }

    public function test_cimd_cache_lifetime_defaults_and_bounds(): void
    {
        foreach ([[null, 3600], ['max-age=999999', 86400], ['max-age=5', 60], ['no-cache', 3600]] as [$cc, $ttl]) {
            $calls = 0;
            $headers = ['content-type' => 'application/json'] + ($cc === null ? [] : ['cache-control' => $cc]);
            $url = 'https://client.example.com/' . bin2hex(random_bytes(4));
            $r = $this->registry(function (string $u) use (&$calls, $headers, $url): FetchResult {
                $calls++;
                return new FetchResult(200, $headers, self::doc(['client_id' => $url]));
            });
            self::assertNotNull($r->find($url));
            $this->clock->advance('PT' . ($ttl - 1) . 'S');
            self::assertNotNull($r->find($url));
            self::assertSame(1, $calls, (string) $cc);
            $this->clock->advance('PT2S');
            self::assertNotNull($r->find($url));
            self::assertSame(2, $calls, (string) $cc);
        }
    }

    public function test_cimd_rejects_bad_documents(): void
    {
        $json = ['content-type' => 'application/json'];
        $cases = [
            'client_id mismatch' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['client_id' => 'https://client.example.com/other'])),
            'client_id trailing slash' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['client_id' => self::CIMD . '/'])),
            'missing redirect_uris' => static fn (): FetchResult => new FetchResult(200, $json, (string) json_encode(['client_id' => self::CIMD, 'client_name' => 'X'])),
            'empty redirect_uris' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['redirect_uris' => []])),
            'too many redirect_uris' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['redirect_uris' => array_fill(0, 11, 'https://a.example/cb')])),
            'redirect_uris object' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['redirect_uris' => ['a' => 'https://a.example/cb']])),
            'http redirect' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['redirect_uris' => ['http://client.example.com/cb']])),
            'missing client_name' => static fn (): FetchResult => new FetchResult(200, $json, (string) json_encode(['client_id' => self::CIMD, 'redirect_uris' => ['https://a.example/cb']])),
            'long client_name' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['client_name' => str_repeat('x', 101)])),
            'secret auth method' => static fn (): FetchResult => new FetchResult(200, $json, self::doc(['token_endpoint_auth_method' => 'private_key_jwt'])),
            'not json' => static fn (): FetchResult => new FetchResult(200, $json, '<html>hello</html>'),
            'json array' => static fn (): FetchResult => new FetchResult(200, $json, '[1,2]'),
            'wrong content type' => static fn (): FetchResult => new FetchResult(200, ['content-type' => 'text/html'], self::doc()),
            'json-ish content type' => static fn (): FetchResult => new FetchResult(200, ['content-type' => 'application/jsonx'], self::doc()),
            'missing content type' => static fn (): FetchResult => new FetchResult(200, [], self::doc()),
            'status 404' => static fn (): FetchResult => new FetchResult(404, $json, self::doc()),
            'status 302' => static fn (): FetchResult => new FetchResult(302, $json + ['location' => ''], self::doc()),
            'fetch refused' => static fn (): FetchResult => throw new FetchRefused('timed out'),
            'other exception' => static fn (): FetchResult => throw new \RuntimeException('boom'),
        ];
        foreach ($cases as $case => $fetch) {
            $calls = 0;
            $r = $this->registry(function (string $url) use ($fetch, &$calls): FetchResult {
                $calls++;
                return $fetch();
            });
            self::assertNull($r->find(self::CIMD), $case);
            self::assertNull($r->find(self::CIMD), $case);
            self::assertSame(2, $calls, "$case: failures are not cached");
        }
    }

    public function test_cimd_refuses_private_and_oversized_without_connecting(): void
    {
        // Real SafeFetcher with the registry's limits; the transport records any connection.
        $connected = 0;
        $private = new SafeFetcher(static fn (string $h): array => ['10.0.0.5'], function () use (&$connected): FetchResult {
            $connected++;
            return new FetchResult(200, ['content-type' => 'application/json'], self::doc());
        });
        self::assertNull($this->registry(ClientRegistry::fetchWith($private))->find(self::CIMD));
        self::assertSame(0, $connected, 'fetch refused (private address)');

        $seen = [];
        $huge = new SafeFetcher(static fn (string $h): array => ['93.184.215.14'], function (string $url, string $ip, int $port, array $o) use (&$seen): FetchResult {
            $seen = $o;
            return new FetchResult(200, ['content-type' => 'application/json'], str_repeat(' ', 70000) . self::doc());
        });
        self::assertNull($this->registry(ClientRegistry::fetchWith($huge))->find(self::CIMD));
        self::assertSame(65536, $seen['max_bytes']);
        self::assertLessThanOrEqual(5000, $seen['timeout_ms']);
    }

    public function test_non_cimd_ids_are_not_fetched(): void
    {
        $r = $this->registry();
        foreach (['https://client.example.com', 'https://client.example.com/', 'http://client.example.com/meta',
            'https://user@client.example.com/meta', 'https://client.example.com/meta#x', 'https://client.example.com/a/../meta',
            'client', ''] as $id) {
            self::assertNull($r->find($id), $id);
        }
    }

    public function test_league_repositories(): void
    {
        $registry = $this->registry();
        $rec = $registry->register(['redirect_uris' => ['https://a.example/cb'], 'client_name' => 'Acme']);
        $clients = new ClientRepository($registry);

        $entity = $clients->getClientEntity($rec->clientId);
        self::assertNotNull($entity);
        self::assertSame($rec->clientId, $entity->getIdentifier());
        self::assertSame('Acme', $entity->getName());
        self::assertSame(['https://a.example/cb'], $entity->getRedirectUri());
        self::assertFalse($entity->isConfidential());
        self::assertNull($clients->getClientEntity('c_' . str_repeat('1', 24)));

        self::assertTrue($clients->validateClient($rec->clientId, null, 'authorization_code'));
        self::assertTrue($clients->validateClient($rec->clientId, null, 'refresh_token'));
        self::assertFalse($clients->validateClient($rec->clientId, 'secret', 'authorization_code'));
        self::assertFalse($clients->validateClient($rec->clientId, null, 'client_credentials'));
        self::assertFalse($clients->validateClient($rec->clientId, null, null));
        self::assertFalse($clients->validateClient('c_' . str_repeat('1', 24), null, 'authorization_code'));

        $scopes = new ScopeRepository();
        self::assertSame('site', $scopes->getScopeEntityByIdentifier('site')?->getIdentifier());
        self::assertNull($scopes->getScopeEntityByIdentifier('admin'));
        $final = $scopes->finalizeScopes([], 'authorization_code', $entity, 'u1');
        self::assertCount(1, $final);
        self::assertSame('site', $final[0]->getIdentifier());
        self::assertSame('"site"', json_encode($final[0]));
    }
}
