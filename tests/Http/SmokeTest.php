<?php

declare(strict_types=1);

namespace ChatCms\Tests\Http;

use ChatCms\Tests\Support\TempSite;
use PHPUnit\Framework\TestCase;

/** The real front controller behind PHP's built-in web server, over real HTTP. */
final class SmokeTest extends TestCase
{
    private const TOKEN = 'smoke-dev-token-0123456789abcdef0123';

    private TempSite $site;
    /** @var resource|null */
    private $process = null;
    private int $port = 0;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $root = $this->site->root();
        $repo = dirname(__DIR__, 2);

        // The temp site is laid out like a real one: app/ (with the repo's vendor), data/, public_html/index.php.
        symlink("$repo/app/vendor", "$root/app/vendor");
        copy("$repo/public_html/index.php", "$root/public_html/index.php");

        $this->port = self::freePort();
        $config = [
            // Config only allows http://localhost for plain http, so the client sends Host: localhost:<port>.
            'base_url' => 'http://localhost:' . $this->port,
            'users' => [['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher']],
            'dev_tokens' => [self::TOKEN => ['provider' => 'github', 'id' => 7, 'client' => 'smoke']],
        ];
        file_put_contents("$root/app/config.php", '<?php return ' . var_export($config, true) . ';');

        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->site->destroy();
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($socket, "no free port: $error");
        $port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    private function startServer(): void
    {
        $root = $this->site->root();
        $env = [
            'CHATCMS_DATA' => "$root/data",
            'CHATCMS_PUBLIC' => "$root/public_html",
            'CHATCMS_DEV_AUTH' => '1',
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ];
        $command = [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", '-t', "$root/public_html", "$root/public_html/index.php"];
        $this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, $env);
        self::assertIsResource($this->process);

        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $c = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(50_000);
        }
        self::fail('PHP server did not start within 5 seconds');
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function request(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $headers += ['Host' => 'localhost:' . $this->port];
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);
        $text = @file_get_contents("http://127.0.0.1:{$this->port}$path", false, $context);
        self::assertNotFalse($text, "no response for $method $path");
        $out = ['status' => 0, 'headers' => [], 'body' => $text];
        foreach ($http_response_header as $i => $line) {
            if ($i === 0) {
                $out['status'] = (int) explode(' ', $line)[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out['headers'][strtolower($k)] = trim($v);
            }
        }
        return $out;
    }

    /** @return array{status:int, headers:array<string,string>, body:string} */
    private function mcp(array $message, bool $token = true, array $extra = []): array
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'] + $extra;
        if ($token) {
            $headers['Authorization'] = 'Bearer ' . self::TOKEN;
        }
        return $this->request('POST', '/mcp', json_encode($message, JSON_THROW_ON_ERROR), $headers);
    }

    /** The 2026-07-28 stateless shape: version and client info ride in _meta, routing headers mirror the message. */
    private function modernCall(bool $token): array
    {
        $message = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'describe_site',
                'arguments' => new \stdClass(),
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'smoke', 'version' => '1'],
                    'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
                ],
            ],
        ];
        return $this->mcp($message, $token, [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => 'describe_site',
        ]);
    }

    public function test_smoke_over_real_http(): void
    {
        // Handshake era: initialize.
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'smoke', 'version' => '1'],
        ]]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame('chat-cms', json_decode($r['body'], true)['result']['serverInfo']['name'] ?? null);

        // Handshake era: a tool call with the token.
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'describe_site', 'arguments' => new \stdClass()]]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame('alice', json_decode($r['body'], true)['result']['structuredContent']['you']['name'] ?? null, $r['body']);

        // Modern era with and without the token.
        $r = $this->modernCall(true);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame('alice', json_decode($r['body'], true)['result']['structuredContent']['you']['name'] ?? null, $r['body']);
        self::assertSame(401, $this->modernCall(false)['status']);

        // No token, handshake era: 401 pointing at the metadata.
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], false);
        self::assertSame(401, $r['status']);
        self::assertStringContainsString('resource_metadata="http://localhost:' . $this->port . '/.well-known/oauth-protected-resource/mcp"', $r['headers']['www-authenticate'] ?? '');

        // Metadata is public at both paths.
        foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
            $r = $this->request('GET', $path);
            self::assertSame(200, $r['status'], $path);
            self::assertSame('http://localhost:' . $this->port . '/mcp', json_decode($r['body'], true)['resource'] ?? null);
        }

        // Everything else is not found, with no details.
        $r = $this->request('GET', '/nope');
        self::assertSame(404, $r['status']);
        self::assertSame('Not found', $r['body']);
    }

    public function test_server_error_is_generic_and_logged(): void
    {
        // A broken config makes boot throw: generic 500, details only in the log.
        file_put_contents($this->site->root() . '/app/config.php', '<?php return "nope";');
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertSame(500, $r['status']);
        self::assertSame('Server error', $r['body']);
        $log = file_get_contents($this->site->root() . '/data/logs/php-errors.log');
        $line = json_decode(trim((string) $log), true);
        self::assertIsArray($line);
        self::assertSame(['at', 'class', 'message', 'file', 'line'], array_keys($line));
    }

    public function test_php_warnings_never_reach_the_body(): void
    {
        // A config that emits a warning before failing: display_errors must be off, so the body stays generic.
        file_put_contents($this->site->root() . '/app/config.php', '<?php trigger_error("leaky-warning", E_USER_WARNING); return "nope";');
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertSame(500, $r['status'], $r['body']);
        self::assertSame('Server error', $r['body']);
    }
}
