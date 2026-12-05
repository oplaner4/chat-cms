<?php

declare(strict_types=1);

namespace ChatCms\Tests\Http;

use ChatCms\Render\FixedRoutes;
use ChatCms\Tests\Support\ImageFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The whole chat flow on a real host, over HTTP only, as a client like claude.ai would drive it: dynamic client
 * registration, OAuth with PKCE through consent and the dev provider's sign-in, MCP with the issued token, an image
 * upload through the one-time link, a page edit, preview, publish, the live page, refresh-token rotation and
 * revocation. Run by scripts/test-http once per host, after HtaccessTest, against its seeded disposable site with
 * 'signin' => ['provider' => 'dev'] and CHATCMS_DEV_AUTH=1 (never anywhere else). Skipped unless CHATCMS_HTTP_BASE
 * (http://localhost:<port>, the site's base_url) is set. Every run works from the site's current state, so the
 * second host may run on a site the first has already changed.
 */
final class EndToEndTest extends TestCase
{
    private const REDIRECT = 'http://127.0.0.1:33418/cb';
    private const USER = 'github:1';

    private string $base = '';
    /** @var array<string, string> the browser's cookies */
    private array $jar = [];
    private int $rpcId = 0;

    protected function setUp(): void
    {
        $base = getenv('CHATCMS_HTTP_BASE');
        if ($base === false || $base === '') {
            self::markTestSkipped('CHATCMS_HTTP_BASE is not set (run scripts/test-http)');
        }
        $this->base = rtrim($base, '/');
    }

    public function test_chat_flow_from_registration_to_revocation(): void
    {
        // 1. Discovery and dynamic client registration.
        $meta = $this->json($this->request('GET', '/.well-known/oauth-protected-resource/mcp'), 200);
        self::assertSame($this->base . '/mcp', $meta['resource'] ?? null);
        $as = $this->json($this->request('GET', '/.well-known/oauth-authorization-server'), 200);
        self::assertSame($this->base, $as['issuer'] ?? null);

        $reg = $this->json($this->request('POST', '/oauth/register', json_encode([
            'redirect_uris' => [self::REDIRECT],
            'client_name' => 'End-to-end test',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ], JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']), 201);
        $clientId = (string) ($reg['client_id'] ?? '');
        self::assertNotSame('', $clientId);

        // 2. The browser: authorize (PKCE S256, resource) -> consent -> dev sign-in -> callback -> continue.
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $r = $this->browse('GET', '/oauth/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'state' => 'e2e-state',
            'scope' => 'site',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'resource' => $this->base . '/mcp',
        ]));
        self::assertSame(200, $r['status'], $r['body']);
        self::assertStringContainsString('End-to-end test', $r['body'], 'the consent page names the client');
        $r = $this->browse('POST', '/oauth/consent', ['csrf' => self::csrf($r['body']), 'decision' => 'approve']);
        self::assertSame(302, $r['status'], $r['body']);
        $devPage = $r['headers']['location'] ?? '';
        self::assertStringStartsWith($this->base . '/signin/dev?state=', $devPage);
        $state = self::query($devPage)['state'] ?? '';

        $r = $this->browse('GET', $devPage);
        self::assertSame(200, $r['status'], $r['body']);
        $r = $this->browse('POST', '/signin/dev', ['state' => $state, 'csrf' => self::csrf($r['body']), 'user' => self::USER]);
        self::assertSame(302, $r['status'], $r['body']);
        $callback = $r['headers']['location'] ?? '';
        self::assertStringStartsWith($this->base . '/oauth/callback?', $callback);

        $r = $this->browse('GET', $callback);
        self::assertSame(200, $r['status'], $r['body']);
        $r = $this->browse('POST', '/oauth/continue', ['csrf' => self::csrf($r['body'])]);
        self::assertSame(302, $r['status'], $r['body']);
        $back = $r['headers']['location'] ?? '';
        self::assertStringStartsWith(self::REDIRECT . '?', $back);
        $q = self::query($back);
        self::assertSame('e2e-state', $q['state'] ?? null);
        self::assertSame($this->base, $q['iss'] ?? null);

        // 3. Code -> tokens.
        $tokens = $this->token([
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code' => (string) ($q['code'] ?? ''),
            'code_verifier' => $verifier,
            'resource' => $this->base . '/mcp',
        ]);
        $access = $tokens['access_token'];

        // 4. MCP with the token.
        $init = $this->rpc($access, 'initialize', [
            'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'e2e', 'version' => '1'],
        ]);
        self::assertSame('chat-cms', $init['serverInfo']['name'] ?? null);
        $names = array_column($this->rpc($access, 'tools/list')['tools'] ?? [], 'name');
        foreach (['describe_site', 'request_upload', 'check_upload', 'save_entry', 'preview', 'publish'] as $tool) {
            self::assertContains($tool, $names);
        }
        $site = $this->tool($access, 'describe_site');
        self::assertSame(['id' => self::USER, 'name' => 'tester', 'role' => 'publisher'], $site['you'] ?? null);

        // 5. An image through the one-time upload link, posted the way the upload page's form does.
        $upload = $this->tool($access, 'request_upload', ['alt' => 'A red and blue test square', 'purpose' => 'hero image of the home page']);
        self::assertStringStartsWith($this->base . '/upload?t=', $upload['url'] ?? '');
        $path = substr($upload['url'], strlen($this->base));
        self::assertSame(200, $this->request('GET', $path)['status']);
        $boundary = 'e2e' . bin2hex(random_bytes(8));
        $png = ImageFixtures::png(96, 48);
        $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"hero.png\"\r\nContent-Type: image/png\r\n\r\n$png\r\n--$boundary--\r\n";
        $r = $this->request('POST', $path, $body, ['Content-Type' => "multipart/form-data; boundary=$boundary"]);
        self::assertSame(201, $r['status'], $r['body']);

        $check = $this->tool($access, 'check_upload', ['upload_id' => $upload['upload_id']]);
        self::assertSame('done', $check['status'] ?? null, json_encode($check));
        $mediaId = (string) $check['media_id'];
        $mediaPath = (string) parse_url((string) $check['media']['url'], PHP_URL_PATH);
        self::assertStringStartsWith("/media/$mediaId/", $mediaPath);
        $file = $this->request('GET', $mediaPath);
        self::assertSame(200, $file['status']);
        self::assertSame([96, 48], array_slice((array) getimagesizefromstring($file['body']), 0, 2));

        // 6. The home page's hero gets the image; preview; publish that draft revision.
        $home = $this->tool($access, 'get_entry', ['type' => 'page', 'id' => 'home']);
        $data = $home['data'];
        $hero = ['type' => 'hero', 'title' => 'Hello from the end-to-end test', 'image' => $mediaId];
        $data['blocks'] = [$hero, ...array_values(array_filter($data['blocks'], static fn (array $b): bool => $b['type'] !== 'hero'))];
        $saved = $this->tool($access, 'save_entry', ['type' => 'page', 'id' => 'home', 'data' => $data, 'base_version' => $home['draft_version'], 'note' => 'e2e hero']);
        self::assertSame('page/home', $saved['key'] ?? null);

        $preview = $this->tool($access, 'preview');
        self::assertSame($this->base . '/_preview/', $preview['url'] ?? null);
        $published = $this->tool($access, 'publish', ['note' => 'e2e publish', 'draft_revision' => $preview['draft_revision']]);
        self::assertTrue($published['live'] ?? false, json_encode($published));

        // 7. The live page shows the image (a static file served by the web server, not PHP).
        $live = $this->request('GET', '/');
        self::assertSame(200, $live['status']);
        self::assertStringContainsString('Hello from the end-to-end test', $live['body']);
        self::assertStringContainsString($mediaPath, $live['body']);
        // The release's own .htaccess sets the CSP: a / answered by PHP (or by a wrong rewrite) would lack it.
        self::assertSame(FixedRoutes::csp([]), $live['headers']['content-security-policy'] ?? null);

        // 8. Refresh-token rotation: a new pair works. (The old refresh token stays usable as a client retry for
        // TokenFamilies::GRACE seconds and revokes the family when replayed later; ServerFactoryTest covers both.)
        $rotated = $this->token(['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $tokens['refresh_token']]);
        self::assertNotSame($tokens['refresh_token'], $rotated['refresh_token']);
        $this->tool($rotated['access_token'], 'describe_site');

        // 9. Revocation: after /oauth/revoke the next MCP call is refused.
        $r = $this->request('POST', '/oauth/revoke', http_build_query(['token' => $rotated['refresh_token'], 'token_type_hint' => 'refresh_token', 'client_id' => $clientId]), ['Content-Type' => 'application/x-www-form-urlencoded']);
        self::assertSame(200, $r['status'], $r['body']);
        $r = $this->mcp($rotated['access_token'], 'tools/call', ['name' => 'describe_site', 'arguments' => new \stdClass()]);
        self::assertSame(401, $r['status'], $r['body']);
        self::assertStringContainsString('invalid_token', ($r['headers']['www-authenticate'] ?? '') . $r['body']);
        // Revoking the rotated token ends the whole family: neither refresh token, the original included (which the
        // grace window would otherwise still accept as a retry), gets a new access token.
        foreach (['original' => $tokens['refresh_token'], 'rotated' => $rotated['refresh_token']] as $which => $refresh) {
            $r = $this->request('POST', '/oauth/token', http_build_query(['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => $refresh]), ['Content-Type' => 'application/x-www-form-urlencoded']);
            self::assertSame('invalid_grant', $this->json($r, 400)['error'] ?? null, $which);
        }
    }

    /**
     * @param array<string, string> $form
     * @return array{access_token:string, refresh_token:string}
     */
    private function token(array $form): array
    {
        $r = $this->request('POST', '/oauth/token', http_build_query($form), ['Content-Type' => 'application/x-www-form-urlencoded']);
        $json = $this->json($r, 200);
        self::assertSame('Bearer', $json['token_type'] ?? null);
        self::assertIsString($json['access_token'] ?? null);
        self::assertIsString($json['refresh_token'] ?? null);
        return ['access_token' => $json['access_token'], 'refresh_token' => $json['refresh_token']];
    }

    /**
     * One tool call; fails unless it succeeded. @param array<string, mixed> $arguments
     * @return array<string, mixed> the structured result
     */
    private function tool(string $token, string $name, array $arguments = []): array
    {
        $result = $this->rpc($token, 'tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]);
        self::assertFalse($result['isError'] ?? false, "$name: " . json_encode($result));
        self::assertIsArray($result['structuredContent'] ?? null, "$name: " . json_encode($result));
        return $result['structuredContent'];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed> the JSON-RPC result
     */
    private function rpc(string $token, string $method, array $params = []): array
    {
        $r = $this->mcp($token, $method, $params);
        $json = $this->json($r, 200);
        self::assertArrayHasKey('result', $json, $r['body']);
        return $json['result'];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function mcp(string $token, string $method, array $params): array
    {
        $message = ['jsonrpc' => '2.0', 'id' => ++$this->rpcId, 'method' => $method] + ($params === [] ? [] : ['params' => $params]);
        return $this->request('POST', '/mcp', json_encode($message, JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer $token",
        ]);
    }

    /**
     * @param array{status:int, headers:array<string,string>, body:string} $r
     * @return array<string, mixed>
     */
    private function json(array $r, int $status): array
    {
        self::assertSame($status, $r['status'], $r['body']);
        $json = json_decode($r['body'], true);
        self::assertIsArray($json, $r['body']);
        return $json;
    }

    /**
     * A browser request: the cookie jar is sent and updated. $uri is a path or an absolute URL on this site.
     * @param array<string, string> $form
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    private function browse(string $method, string $uri, array $form = []): array
    {
        $path = str_starts_with($uri, $this->base) ? substr($uri, strlen($this->base)) : $uri;
        $headers = $this->jar === [] ? [] : ['Cookie' => implode('; ', array_map(static fn (string $k, string $v): string => "$k=$v", array_keys($this->jar), $this->jar))];
        $body = null;
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $body = http_build_query($form);
        }
        $r = $this->request($method, $path, $body, $headers);
        foreach ($r['cookies'] as $name => [$value, $expired]) {
            if ($expired || $value === '') {
                unset($this->jar[$name]);
            } else {
                $this->jar[$name] = $value;
            }
        }
        return $r;
    }

    /**
     * Redirects are not followed. 'headers' keeps the last value of each header; Set-Cookie lines go to 'cookies'
     * (name => [value, expired]).
     * @param array<string, string> $headers
     * @return array{status:int, headers:array<string,string>, cookies:array<string,array{0:string,1:bool}>, body:string}
     */
    private function request(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 20,
        ]]);
        $stream = @fopen($this->base . $path, 'r', false, $context);
        self::assertNotFalse($stream, "no response for $method $path");
        $responseHeaders = stream_get_meta_data($stream)['wrapper_data'];
        $text = stream_get_contents($stream);
        fclose($stream);
        self::assertNotFalse($text, "no response for $method $path");
        $out = ['status' => 0, 'headers' => [], 'cookies' => [], 'body' => $text];
        foreach ($responseHeaders as $i => $line) {
            if ($i === 0) {
                $out['status'] = (int) explode(' ', $line)[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out['headers'][strtolower($k)] = trim($v);
                if (strtolower($k) === 'set-cookie') {
                    $parts = array_map('trim', explode(';', trim($v)));
                    [$name, $value] = explode('=', (string) array_shift($parts), 2);
                    $expired = false;
                    foreach ($parts as $p) {
                        if (stripos($p, 'Max-Age=') === 0 && (int) substr($p, 8) <= 0) {
                            $expired = true;
                        }
                    }
                    $out['cookies'][$name] = [$value, $expired];
                }
            }
        }
        return $out;
    }

    private static function csrf(string $html): string
    {
        self::assertSame(1, preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m), 'no CSRF field on the page');
        return $m[1];
    }

    /** @return array<string, string> */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        return $q;
    }
}
