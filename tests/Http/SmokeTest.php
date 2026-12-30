<?php

declare(strict_types=1);

namespace ChatCms\Tests\Http;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Config;
use ChatCms\Media\UploadTickets;
use ChatCms\SystemClock;
use ChatCms\Tests\Support\HttpClient;
use ChatCms\Tests\Support\ImageFixtures;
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
        // The demo schema and theme, so the site can be installed and previewed.
        $this->site = TempSite::createDemo();
        $root = $this->site->root();
        $repo = dirname(__DIR__, 2);

        // The temp site is laid out like a real one: app/ (with the repo's vendor), data/, public_html/index.php.
        symlink("$repo/app/vendor", "$root/app/vendor");
        symlink("$repo/app/src", "$root/app/src"); // index.php recognises a chat-cms app/ by vendor/ and src/
        copy("$repo/public_html/index.php", "$root/public_html/index.php");
        symlink("$repo/app/templates-system", "$root/app/templates-system");
        // php -S has no .htaccess: like Apache, it serves uploaded media files itself and sends the rest to index.php.
        file_put_contents("$root/router.php", <<<'PHP'
            <?php
            $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
            if (preg_match('#^/media/m_[0-9a-f]{12}/[a-z0-9]+\.(jpg|png|webp|gif|pdf)$#D', $path) === 1) {
                return false;
            }
            require __DIR__ . '/public_html/index.php';
            PHP);

        $this->port = self::freePort();
        $config = [
            // Config only allows http://localhost for plain http, so the client sends Host: localhost:<port>.
            'base_url' => 'http://localhost:' . $this->port,
            'users' => [['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'publisher']],
            'dev_tokens' => [self::TOKEN => ['provider' => 'github', 'id' => 7, 'client' => 'smoke']],
            // The dev provider (CHATCMS_DEV_AUTH=1 below): browser sign-in without an upstream.
            'signin' => ['provider' => 'dev'],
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

    /** @param list<string> $phpArgs extra php CLI options for the server process (e.g. -d settings) */
    private function startServer(array $phpArgs = []): void
    {
        $root = $this->site->root();
        $env = [
            'CHATCMS_DATA' => "$root/data",
            'CHATCMS_PUBLIC' => "$root/public_html",
            'CHATCMS_DEV_AUTH' => '1',
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
        ];
        $command = [PHP_BINARY, ...$phpArgs, '-S', "127.0.0.1:{$this->port}", '-t', "$root/public_html", "$root/router.php"];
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
     * HttpClient::request() on PHP's built-in server, $path under its base URL.
     *
     * @param array<string, string> $headers
     * @return array{status:int, headers:array<string,string>, cookies:array<string,array{0:string,1:bool}>, body:string}
     */
    private function request(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        return HttpClient::request("http://127.0.0.1:{$this->port}$path", $method, $body, $headers + ['Host' => 'localhost:' . $this->port], 10);
    }

    /** @param array<string,string> $cookies */
    private static function cookieHeader(array $cookies): string
    {
        return implode('; ', array_map(static fn (string $k, string $v): string => "$k=$v", array_keys($cookies), $cookies));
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

    /** Installs the site as `cms init` would (dynamic routes answer 503 until then). */
    private function install(): void
    {
        App::boot($this->site->paths, Config::fromFile($this->site->root() . '/app/config.php'))->installer->install();
    }

    public function test_smoke_over_real_http(): void
    {
        $this->install();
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

    public function test_browser_signin_and_preview_over_real_http(): void
    {
        $base = 'http://localhost:' . $this->port;
        $this->install();

        $r = $this->request('GET', '/.well-known/oauth-authorization-server');
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame($base, json_decode($r['body'], true)['issuer'] ?? null);

        // No session: to the sign-in, with the way back.
        $r = $this->request('GET', '/_preview/');
        self::assertSame(302, $r['status'], $r['body']);
        self::assertSame('/signin?return=%2F_preview%2F', $r['headers']['location'] ?? null);

        // Render the draft preview through MCP.
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'preview', 'arguments' => new \stdClass()]]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame($base . '/_preview/', json_decode($r['body'], true)['result']['structuredContent']['url'] ?? null, $r['body']);

        // Browser sign-in with the dev provider: /signin → /signin/dev → /oauth/callback → /_preview/.
        $jar = $this->signInDev('/_preview/');

        $r = $this->request('GET', '/_preview/', null, ['Cookie' => self::cookieHeader($jar)]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertStringStartsWith('text/html', $r['headers']['content-type'] ?? '');
        self::assertSame('noindex', $r['headers']['x-robots-tag'] ?? null);
        self::assertStringContainsString('<html', $r['body']);
        self::assertSame(404, $this->request('GET', '/_preview/../app/config.php', null, ['Cookie' => self::cookieHeader($jar)])['status']);
    }

    /**
     * Browser sign-in as github:7 with the dev provider: /signin → /signin/dev → /oauth/callback → $return.
     * @return array{chatcms_session:string} the cookie jar
     */
    private function signInDev(string $return): array
    {
        $base = 'http://localhost:' . $this->port;
        $r = $this->request('GET', '/signin?return=' . rawurlencode($return));
        self::assertSame(302, $r['status'], $r['body']);
        $jar = ['chatcms_flow' => $r['cookies']['chatcms_flow'][0] ?? ''];
        $location = $r['headers']['location'] ?? '';
        self::assertStringStartsWith($base . '/signin/dev?state=', $location);
        $state = substr($location, strlen($base . '/signin/dev?state='));

        $r = $this->request('GET', '/signin/dev?state=' . $state, null, ['Cookie' => self::cookieHeader($jar)]);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame(1, preg_match('/name="csrf" value="([0-9a-f]+)"/', $r['body'], $m), $r['body']);
        $form = http_build_query(['state' => $state, 'csrf' => $m[1], 'user' => 'github:7']);
        $r = $this->request('POST', '/signin/dev', $form, ['Cookie' => self::cookieHeader($jar), 'Content-Type' => 'application/x-www-form-urlencoded']);
        self::assertSame(302, $r['status'], $r['body']);
        $callback = $r['headers']['location'] ?? '';
        self::assertStringStartsWith($base . '/oauth/callback?', $callback);

        $r = $this->request('GET', substr($callback, strlen($base)), null, ['Cookie' => self::cookieHeader($jar)]);
        self::assertSame(302, $r['status'], $r['body']);
        self::assertSame($return, $r['headers']['location'] ?? null);
        self::assertNotEmpty($r['cookies']['chatcms_session'][0] ?? '');
        return ['chatcms_session' => $r['cookies']['chatcms_session'][0]];
    }

    public function test_export_download_over_real_http(): void
    {
        $base = 'http://localhost:' . $this->port;
        $this->install();
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'export_site', 'arguments' => new \stdClass()]]);
        self::assertSame(200, $r['status'], $r['body']);
        $url = json_decode($r['body'], true)['result']['structuredContent']['url'] ?? '';
        self::assertStringStartsWith($base . '/export?t=', $url, $r['body']);
        $path = substr($url, strlen($base));

        // No session: to the sign-in, with the way back (the token included).
        $r = $this->request('GET', $path);
        self::assertSame(302, $r['status'], $r['body']);
        self::assertSame('/signin?return=' . rawurlencode($path), $r['headers']['location'] ?? null);

        $cookie = ['Cookie' => self::cookieHeader($this->signInDev($path))];
        // HEAD does not use the link up.
        self::assertSame(200, $this->request('HEAD', $path, null, $cookie)['status']);
        $r = $this->request('GET', $path, null, $cookie);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertSame('application/zip', $r['headers']['content-type'] ?? null);
        self::assertStringStartsWith('attachment; filename="export-', $r['headers']['content-disposition'] ?? '');
        self::assertSame('no-store', $r['headers']['cache-control'] ?? null);
        self::assertStringStartsWith("PK\x03\x04", $r['body']);
        self::assertSame(410, $this->request('GET', $path, null, $cookie)['status']);
    }

    public function test_export_larger_than_the_memory_limit_downloads_intact(): void
    {
        // The server gets a 32M memory_limit; the backup is 40 MB, so it must be streamed, not read into memory.
        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
        $this->startServer(['-d', 'memory_limit=32M']);

        $base = 'http://localhost:' . $this->port;
        $this->install();
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'export_site', 'arguments' => new \stdClass()]]);
        self::assertSame(200, $r['status'], $r['body']);
        $url = json_decode($r['body'], true)['result']['structuredContent']['url'] ?? '';
        self::assertStringStartsWith($base . '/export?t=', $url, $r['body']);
        $path = substr($url, strlen($base));

        // Swap the small zip for a 40 MB one under the same name (incompressible bytes, so any copy shows).
        $zips = glob($this->site->root() . '/data/exports/*.zip') ?: [];
        self::assertCount(1, $zips);
        $out = fopen($zips[0], 'wb');
        self::assertIsResource($out);
        for ($i = 0; $i < 40; $i++) {
            fwrite($out, random_bytes(1024 * 1024));
        }
        fclose($out);
        $expected = hash_file('sha256', $zips[0]);

        // Read and hash in chunks: the test process must not hold the 40 MB either.
        $cookie = self::cookieHeader($this->signInDev($path));
        $context = stream_context_create(['http' => [
            'header' => "Host: localhost:{$this->port}\r\nCookie: $cookie",
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ]]);
        $in = @fopen("http://127.0.0.1:{$this->port}$path", 'rb', false, $context);
        self::assertIsResource($in);
        $meta = stream_get_meta_data($in)['wrapper_data'] ?? [];
        self::assertStringContainsString(' 200 ', (string) ($meta[0] ?? ''));
        self::assertContains('Content-Length: ' . (40 * 1024 * 1024), $meta);
        $hash = hash_init('sha256');
        $bytes = 0;
        while (!feof($in)) {
            $chunk = (string) fread($in, 1 << 16);
            $bytes += strlen($chunk);
            hash_update($hash, $chunk);
        }
        fclose($in);
        self::assertSame(40 * 1024 * 1024, $bytes);
        self::assertSame($expected, hash_final($hash));
    }

    public function test_without_signin_config_only_mcp_and_its_metadata_exist(): void
    {
        $file = $this->site->root() . '/app/config.php';
        $config = require $file;
        unset($config['signin']);
        file_put_contents($file, '<?php return ' . var_export($config, true) . ';');
        $this->install();

        foreach (['/signin', '/signin/dev?state=x', '/_preview/', '/export?t=x', '/oauth/authorize', '/.well-known/oauth-authorization-server', '/.well-known/openid-configuration'] as $path) {
            $r = $this->request('GET', $path);
            self::assertSame(404, $r['status'], $path);
            self::assertSame('Not found', $r['body'], $path);
        }
        self::assertSame(404, $this->request('POST', '/oauth/token', 'grant_type=x', ['Content-Type' => 'application/x-www-form-urlencoded'])['status']);
        self::assertSame(200, $this->request('GET', '/.well-known/oauth-protected-resource/mcp')['status']);
        // Upload links need no sign-in: the route exists (an unknown ticket is 410, not 404).
        self::assertSame(410, $this->request('GET', '/upload?t=' . str_repeat('a', 32))['status']);
        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'describe_site', 'arguments' => new \stdClass()]]);
        self::assertSame(200, $r['status'], $r['body']);
        // No OAuth key was ever needed.
        self::assertDirectoryDoesNotExist($this->site->root() . '/data/auth/keys');
    }

    public function test_upload_endpoint_end_to_end(): void
    {
        $this->install();
        $tickets = new UploadTickets(new AuthStore($this->site->paths, new SystemClock()), new SystemClock());
        $issued = $tickets->issue(['provider' => 'github', 'uid' => '7', 'client' => 'smoke'], 'A red and blue square', 'smoke test');
        $path = '/upload?t=' . $issued['url_token'];

        $r = $this->request('GET', $path);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertStringContainsString('enctype="multipart/form-data"', $r['body']);
        self::assertSame('no-store', $r['headers']['cache-control'] ?? null);

        // Without direct mode the direct upload routes do not exist (and use no attempt).
        foreach (['/upload/direct', '/upload/complete'] as $route) {
            $r = $this->request('POST', $route . '?t=' . $issued['url_token'], '', ['X-File-Size' => '100']);
            self::assertSame(404, $r['status'], $route);
            self::assertSame(['status' => 'refused', 'reason' => 'not_direct'], json_decode($r['body'], true), $route);
        }

        $r = $this->request('POST', $path, ImageFixtures::png(64, 32), ['Content-Type' => 'image/png']);
        self::assertSame(201, $r['status'], $r['body']);
        $id = json_decode($r['body'], true)['media_id'] ?? '';
        self::assertMatchesRegularExpression('/^m_[0-9a-f]{12}$/D', $id);
        self::assertSame(['status' => 'done', 'media_id' => $id, 'warnings' => []], $tickets->status($issued['upload_id']));

        $r = $this->request('GET', "/media/$id/original.png");
        self::assertSame(200, $r['status']);
        self::assertStringStartsWith('image/png', $r['headers']['content-type'] ?? '');
        self::assertSame([64, 32], array_slice((array) getimagesizefromstring($r['body']), 0, 2));

        // used up
        self::assertSame(410, $this->request('POST', $path, ImageFixtures::png(8, 8), ['Content-Type' => 'image/png'])['status']);
        self::assertSame(410, $this->request('GET', $path)['status']);
    }

    public function test_not_installed_is_503(): void
    {
        // Empty data/ and allow_setup off (the default): every dynamic route says "not installed", without a setup link.
        foreach ([['POST', '/mcp'], ['GET', '/oauth/authorize'], ['GET', '/upload'], ['GET', '/signin']] as [$method, $path]) {
            $r = $this->request($method, $path);
            self::assertSame(503, $r['status'], "$method $path");
            self::assertSame('3600', $r['headers']['retry-after'] ?? null, $path);
            self::assertStringStartsWith('text/html', $r['headers']['content-type'] ?? '');
            self::assertStringContainsString('This site is not installed yet.', $r['body']);
            self::assertStringNotContainsString('/setup', $r['body']);
        }
        self::assertSame(404, $this->request('GET', '/setup')['status']);
        // No clean-up and no install on an empty site.
        self::assertFileDoesNotExist($this->site->root() . '/data/cleanup-last');
        self::assertFileDoesNotExist($this->site->root() . '/data/installed');
    }

    public function test_foreign_host_is_421_on_every_dynamic_route(): void
    {
        // Before the install (setup pages included) and after it, whatever the route or method.
        for ($round = 0; $round < 2; $round++) {
            foreach ([
                ['POST', '/mcp'], ['GET', '/.well-known/oauth-authorization-server'], ['GET', '/oauth/authorize'], ['GET', '/signin'],
                ['GET', '/signout'], ['GET', '/_preview/'], ['GET', '/upload?t=x'], ['POST', '/upload?t=x'], ['GET', '/setup'],
                ['POST', '/setup'], ['GET', '/export?t=x'], ['GET', '/_health/auth'], ['GET', '/anything'],
            ] as [$method, $path]) {
                $r = $this->request($method, $path, $method === 'POST' ? '' : null, ['Host' => 'evil.example']);
                self::assertSame(421, $r['status'], "$method $path round $round");
                self::assertSame('Misdirected request', $r['body'], $path);
            }
            // The right host is not refused with a 421.
            self::assertNotSame(421, $this->request('GET', '/signin')['status']);
            if ($round === 0) {
                $this->install();
            }
        }
        // The port counts too.
        self::assertSame(421, $this->request('GET', '/signin', null, ['Host' => 'localhost'])['status']);
    }

    public function test_mcp_cors_preflight(): void
    {
        $this->install();
        $r = $this->request('OPTIONS', '/mcp', null, ['Origin' => 'https://app.example', 'Access-Control-Request-Method' => 'POST']);
        self::assertSame(204, $r['status']);
        self::assertSame('*', $r['headers']['access-control-allow-origin'] ?? null);
        self::assertSame('Authorization, Content-Type, Mcp-Session-Id, Mcp-Protocol-Version', $r['headers']['access-control-allow-headers'] ?? null);
        self::assertStringContainsString('POST', $r['headers']['access-control-allow-methods'] ?? '');
        self::assertSame('WWW-Authenticate, Mcp-Session-Id', $r['headers']['access-control-expose-headers'] ?? null);
        self::assertArrayNotHasKey('access-control-allow-credentials', $r['headers']);

        $r = $this->mcp(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], false, ['Origin' => 'https://app.example']);
        self::assertSame(401, $r['status']);
        self::assertStringContainsString('WWW-Authenticate', $r['headers']['access-control-expose-headers'] ?? '');
        self::assertSame('*', $r['headers']['access-control-allow-origin'] ?? null);

        $r = $this->request('OPTIONS', '/.well-known/oauth-protected-resource/mcp', null, ['Origin' => 'https://app.example', 'Access-Control-Request-Method' => 'GET']);
        self::assertSame(204, $r['status']);
        self::assertSame('*', $r['headers']['access-control-allow-origin'] ?? null);
        $r = $this->request('GET', '/.well-known/oauth-protected-resource/mcp', null, ['Origin' => 'https://app.example']);
        self::assertSame(200, $r['status']);
        self::assertSame('*', $r['headers']['access-control-allow-origin'] ?? null);
    }

    public function test_setup_over_real_http(): void
    {
        $file = $this->site->root() . '/app/config.php';
        file_put_contents($file, '<?php return ' . var_export(['allow_setup' => true] + require $file, true) . ';');

        $r = $this->request('GET', '/mcp');
        self::assertSame(503, $r['status']);
        self::assertStringContainsString('<a href="/setup">', $r['body']);

        $r = $this->request('GET', '/setup');
        self::assertSame(200, $r['status'], $r['body']);
        self::assertStringContainsString('action="/setup"', $r['body']);

        $r = $this->request('POST', '/setup', '', ['Content-Type' => 'application/x-www-form-urlencoded']);
        self::assertSame(200, $r['status'], $r['body']);
        self::assertStringContainsString('Installed', $r['body']);
        self::assertFileExists($this->site->root() . '/public_html/releases/.live');

        // Installed: /setup is gone and the dynamic routes answer again.
        self::assertSame(404, $this->request('GET', '/setup')['status']);
        self::assertSame(200, $this->request('GET', '/.well-known/oauth-protected-resource/mcp')['status']);
    }

    public function test_front_controller_finds_only_a_chat_cms_app(): void
    {
        $repo = dirname(__DIR__, 2);
        $www = $this->site->root() . '/lonely/www';
        mkdir($www, 0777, true);
        mkdir($this->site->root() . '/lonely/app'); // an unrelated app/ next to the web root
        copy($this->site->root() . '/public_html/index.php', "$www/index.php");
        $run = static function () use ($www): string {
            $env = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];
            // The command line has no Host header: give the request the configured one.
            file_put_contents("$www/host.php", "<?php \$_SERVER['HTTP_HOST'] = 'localhost:8080';");
            $proc = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$www/host.php", "$www/index.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $www, $env);
            $out = (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($proc);
            return $out;
        };

        // No chat-cms app/ anywhere: a plain 500.
        self::assertSame('Server error', $run());

        // A chat-cms app/ inside the web root wins over the unrelated one next to it (and data/ goes inside too).
        mkdir("$www/app");
        foreach (['vendor', 'src', 'templates-system', 'templates', 'schema.php'] as $name) {
            symlink("$repo/app/$name", "$www/app/$name");
        }
        file_put_contents("$www/app/config.php", "<?php return ['base_url' => 'http://localhost:8080'];\n");
        self::assertStringContainsString('This site is not installed yet.', $run());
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

    public function test_tick_rerenders_after_the_answer(): void
    {
        $file = $this->site->root() . '/app/config.php';
        $config = (static fn (): array => require $file)();
        file_put_contents($file, '<?php return ' . var_export($config + ['daily_rerender' => true, 'timezone' => 'UTC'], true) . ';');
        $this->install();
        // As if published two days ago with other output.
        $data = $this->site->paths->releases();
        $record = json_decode((string) file_get_contents("$data/r_0001.json"), true);
        $record['at'] = gmdate('Y-m-d\TH:i:s\Z', time() - 2 * 86400);
        file_put_contents("$data/r_0001.json", json_encode($record));
        file_put_contents($this->site->paths->rendered('r_0001') . '/index.html', 'old', FILE_APPEND);

        $r = $this->request('GET', '/_tick');
        self::assertSame(204, $r['status']);
        self::assertSame('no-store', $r['headers']['cache-control'] ?? '');
        self::assertSame('', $r['body']);
        $live = static fn (): string => json_decode((string) file_get_contents("$data/current.json"), true)['id'];
        for ($i = 0; $i < 100 && $live() === 'r_0001'; $i++) {
            usleep(100_000);
        }
        self::assertSame('r_0002', $live());
        self::assertSame(204, $this->request('GET', '/_tick')['status']);
        self::assertSame(404, $this->request('GET', '/nope')['status']);   // answered once the second run would be over
        self::assertSame('r_0002', $live());
    }

    public function test_tick_is_404_when_off(): void
    {
        $this->install();
        self::assertSame(404, $this->request('GET', '/_tick')['status']);
    }
}
