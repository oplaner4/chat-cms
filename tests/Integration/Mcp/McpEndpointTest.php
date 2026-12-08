<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Mcp;

use ChatCms\App;
use ChatCms\Config;
use ChatCms\Mcp\Instructions;
use ChatCms\Mcp\McpEndpoint;
use ChatCms\Tests\Support\McpHarness;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/** The /mcp endpoint in-process: one PSR-7 request per handle(), a fresh endpoint each time, as in production. */
final class McpEndpointTest extends TestCase
{
    private const USERS = [
        ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher'],
        ['provider' => 'github', 'id' => 8, 'name' => 'bob', 'role' => 'editor'],
    ];

    private McpHarness $h;
    private string $token = 'alice-dev-token-0123456789abcdef0123';
    /** @var array{status:int, body:mixed} */
    private array $last = ['status' => 0, 'body' => null];
    private int $id = 0;

    protected function setUp(): void
    {
        $this->h = McpHarness::create();
        $this->writeConfig(self::USERS);
    }

    protected function tearDown(): void
    {
        $this->h->destroy();
    }

    /** @param list<array<string,mixed>> $users */
    private function writeConfig(array $users): void
    {
        $config = [
            'base_url' => 'http://localhost:8080',
            'users' => $users,
            'dev_tokens' => [$this->token => ['provider' => 'github', 'id' => 7, 'client' => 'test']],
        ];
        file_put_contents($this->h->site->paths->app . '/config.php', '<?php return ' . var_export($config, true) . ';');
    }

    /** Built per request from the config on disk, as the next HTTP request would. */
    private function endpoint(bool $devAuth = true): McpEndpoint
    {
        return App::boot($this->h->site->paths, Config::fromFile($this->h->site->paths->app . '/config.php'))->mcp($devAuth);
    }

    /** Sessionless handshake era: the SDK serves tools/list and tools/call without a prior initialize. */
    private function raw(string $method, ?string $token, ?array $params = null, string $host = 'localhost:8080', bool $devAuth = true): ResponseInterface
    {
        $message = ['jsonrpc' => '2.0', 'id' => ++$this->id, 'method' => $method];
        if ($params !== null) {
            $message['params'] = $params;
        }
        $headers = ['Host' => $host, 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $request = new ServerRequest('POST', "http://$host/mcp", $headers, json_encode($message, JSON_THROW_ON_ERROR));
        return $this->endpoint($devAuth)->handle($request);
    }

    /** @return array{status:int, body:mixed} */
    private function rpc(string $method, ?array $params = null): array
    {
        $r = $this->raw($method, $this->token, $params);
        return $this->last = ['status' => $r->getStatusCode(), 'body' => json_decode((string) $r->getBody(), true)];
    }

    private function get(string $path): ResponseInterface
    {
        return $this->endpoint()->handle(new ServerRequest('GET', "http://localhost:8080$path", ['Host' => 'localhost:8080']));
    }

    private static function sorted(array $a): array
    {
        ksort($a);
        return $a;
    }

    public function test_initialize_reports_instructions_and_tools_capability(): void
    {
        $r = $this->rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]);
        self::assertSame(200, $r['status']);
        self::assertSame(Instructions::TEXT, $r['body']['result']['instructions']);
        self::assertArrayHasKey('tools', $r['body']['result']['capabilities']);
        self::assertSame('chat-cms', $r['body']['result']['serverInfo']['name']);
    }

    public function test_tools_list_has_every_tool_with_schemas_and_annotations(): void
    {
        $tools = array_column($this->rpc('tools/list')['body']['result']['tools'], null, 'name');
        self::assertSame(['add_user', 'check_upload', 'delete_entry', 'delete_media', 'describe_site', 'diff_releases', 'entry_history', 'export_site', 'get_audit_log', 'get_draft_changes', 'get_entry', 'get_media',
            'import_media_from_url', 'list_entries', 'list_media', 'list_releases', 'list_users', 'patch_entry', 'preview', 'publish', 'purge_media', 'remove_user', 'request_upload', 'rerender', 'restore_entry_version',
            'rollback', 'save_entry', 'set_user_role', 'site_health', 'update_media'], array_keys(self::sorted($tools)));
        self::assertTrue($tools['remove_user']['annotations']['destructiveHint']);
        self::assertTrue($tools['list_users']['annotations']['readOnlyHint']);
        self::assertTrue($tools['purge_media']['annotations']['destructiveHint']);
        self::assertTrue($tools['check_upload']['annotations']['readOnlyHint']);
        self::assertTrue($tools['publish']['annotations']['destructiveHint']);
        self::assertTrue($tools['get_entry']['annotations']['readOnlyHint']);
        self::assertSame('object', $tools['save_entry']['inputSchema']['type']);
    }

    public function test_tool_call_success_and_error_shapes(): void
    {
        $ok = $this->rpc('tools/call', ['name' => 'describe_site', 'arguments' => new \stdClass()])['body']['result'];
        self::assertFalse($ok['isError'] ?? false);
        self::assertSame('alice', $ok['structuredContent']['you']['name']);
        $err = $this->rpc('tools/call', ['name' => 'get_entry', 'arguments' => ['type' => 'page', 'id' => 'nope']])['body']['result'];
        self::assertTrue($err['isError']);
        self::assertSame('NotFound', $err['structuredContent']['error']);
        self::assertStringStartsWith('NotFound: ', $err['content'][0]['text']);
    }

    public function test_wrong_shapes_over_protocol(): void
    {
        // The SDK's input-schema check is passed through, so our ToolArgs answer with a tool error naming the field.
        $result = $this->rpc('tools/call', ['name' => 'get_entry', 'arguments' => ['type' => 'page', 'id' => 'about', 'version' => 'one']])['body']['result'];
        self::assertSame(200, $this->last['status']);
        self::assertTrue($result['isError']);
        self::assertSame('ValidationFailed', $result['structuredContent']['error']);
        self::assertStringContainsString('/version', json_encode($result['structuredContent'], JSON_UNESCAPED_SLASHES));

        $missing = $this->rpc('tools/call', ['name' => 'get_entry', 'arguments' => ['type' => 'page']])['body']['result'];
        self::assertSame('ValidationFailed', $missing['structuredContent']['error']);
        self::assertStringContainsString('/id', json_encode($missing['structuredContent'], JSON_UNESCAPED_SLASHES));
    }

    public function test_unauthenticated_requests_get_401(): void
    {
        foreach ([null, 'wrong-token-wrong-token-wrong-token', 'DISABLED'] as $t) {
            $r = $t === 'DISABLED' ? $this->raw('tools/list', $this->token, devAuth: false) : $this->raw('tools/list', $t);
            self::assertSame(401, $r->getStatusCode(), (string) $t);
            self::assertStringContainsString('resource_metadata="http://localhost:8080/.well-known/oauth-protected-resource', $r->getHeaderLine('WWW-Authenticate'));
        }
    }

    public function test_www_authenticate_is_built_from_base_url_not_host(): void
    {
        $request = new ServerRequest('POST', 'http://localhost:9999/mcp', ['Host' => 'localhost:8080', 'Content-Type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $r = $this->endpoint()->handle($request);
        self::assertSame(401, $r->getStatusCode());
        self::assertStringContainsString('resource_metadata="http://localhost:8080/.well-known/oauth-protected-resource/mcp"', $r->getHeaderLine('WWW-Authenticate'));
    }

    public function test_protected_resource_metadata_is_public(): void
    {
        foreach (['/.well-known/oauth-protected-resource/mcp', '/.well-known/oauth-protected-resource'] as $path) {
            $r = $this->get($path);
            self::assertSame(200, $r->getStatusCode(), $path);
            $m = json_decode((string) $r->getBody(), true);
            self::assertSame('http://localhost:8080/mcp', $m['resource']);
            self::assertSame(['http://localhost:8080'], $m['authorization_servers']);
            self::assertSame(['site'], $m['scopes_supported']);
            self::assertSame('My new site', $m['resource_name']);
        }
    }

    public function test_foreign_host_is_rejected(): void
    {
        foreach (['evil.example', 'evil.example:8080', 'localhost:9999'] as $host) {
            self::assertSame(421, $this->raw('tools/call', $this->token, ['name' => 'describe_site', 'arguments' => new \stdClass()], host: $host)->getStatusCode(), $host);
        }
    }

    public function test_removed_user_refused_over_http(): void
    {
        $before = $this->rpc('tools/call', ['name' => 'describe_site', 'arguments' => new \stdClass()])['body']['result'];
        self::assertFalse($before['isError'] ?? false);

        $this->writeConfig([self::USERS[1]]);   // alice removed; her dev token still maps to github 7
        $after = $this->rpc('tools/call', ['name' => 'describe_site', 'arguments' => new \stdClass()])['body']['result'];
        self::assertTrue($after['isError']);
        self::assertSame('NotAllowed', $after['structuredContent']['error']);
    }
}
