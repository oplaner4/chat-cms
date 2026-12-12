<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Ops;

use ChatCms\Config;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Ops\Health\HttpProbes;
use ChatCms\Render\FixedRoutes;
use ChatCms\Ops\Health\ProbeController;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;

final class HttpProbesTest extends TestCase
{
    private const BASE = 'https://cms.example';
    private const IDS = ['reachable', 'live_page', 'https', 'private_dirs', 'media_folder', 'live_headers', 'authorization_header', 'upstream'];
    private const HEADERS = ['Content-Type' => 'text/html', 'Content-Security-Policy' => "default-src 'self'; script-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'", 'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY', 'Strict-Transport-Security' => 'max-age=1'];

    /** @var list<array{string,string,array<string,string>}> */
    private array $calls = [];

    /** A healthy site; $override maps a path to a replacement response (or an exception to throw). */
    private function http(array $override = []): \Closure
    {
        return function (string $method, string $url, array $headers) use ($override): array {
            $this->calls[] = [$method, $url, $headers];
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (array_key_exists($path, $override)) {
                $r = $override[$path];
                return $r instanceof \Throwable ? throw $r : $r;
            }
            return match (true) {
                $path === '/.well-known/oauth-protected-resource' => $this->r(200, ['Content-Type' => 'application/json'], json_encode(['resource' => self::BASE . '/mcp'])),
                $path === '/' => $this->r(200, self::HEADERS),
                $path === '/_health/auth' => $this->r(200, [], '{"authorization_seen":true}'),
                str_starts_with($path, '/app/') || str_starts_with($path, '/data/') || str_starts_with($path, '/releases/') || str_starts_with($path, '/media/') => $this->r(404),
                default => $this->r(200),
            };
        };
    }

    private function r(int $status, array $headers = [], string $body = ''): array
    {
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    /** @return array<string,array{status:string,message:string}> by id */
    private function probe(array $override = [], array $config = [], ?string $probeBase = null, ?string $liveId = 'r_0001', ?\Closure $privateFile = null, ?\Closure $publicMedia = null): array
    {
        $c = new Config(...($config + ['baseUrl' => self::BASE, 'allowSetup' => false, 'retention' => 5, 'users' => []]));
        // Always an explicit probe base: the environment's CHATCMS_PROBE_BASE must not leak into a test.
        $out = [];
        foreach ((new HttpProbes($c, $this->http($override), $probeBase ?? $c->baseUrl, static fn (): ?string => $liveId, $privateFile, $publicMedia))->run() as $r) {
            $out[$r->id] = ['status' => $r->status, 'message' => $r->message];
        }
        return $out;
    }

    public function test_probe_results(): void
    {
        $ok = $this->probe();
        self::assertSame(self::IDS, array_keys($ok));
        foreach ($ok as $id => $r) {
            self::assertSame('ok', $r['status'], "$id: {$r['message']}");
        }

        $r = $this->probe(['/app/config.php' => $this->r(200, [], '<?php')]);
        self::assertSame('fail', $r['private_dirs']['status']);
        self::assertSame('fail', $this->probe(['/releases/' => $this->r(200)])['private_dirs']['status']);
        self::assertSame('ok', $this->probe(['/releases/' => $this->r(403)])['private_dirs']['status']);

        self::assertSame('fail', $this->probe(['/media/m_000000000000/probe.txt' => $this->r(500)])['media_folder']['status']);

        $noCsp = $this->probe(['/' => $this->r(200, ['Content-Type' => 'text/html', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Strict-Transport-Security' => 'x'])]);
        self::assertSame('fail', $noCsp['live_page']['status']);
        self::assertStringContainsString('not served from the release', $noCsp['live_page']['message']);
        // live_headers does not grade a page the release did not serve.
        self::assertSame('warn', $noCsp['live_headers']['status']);
        self::assertStringContainsString('not checked', $noCsp['live_headers']['message']);

        // HSTS is expected only where the probe itself went over https.
        $plainProbe = $this->probe(['/.well-known/oauth-protected-resource' => $this->r(200, [], '{"resource":"https://cms.example/mcp"}'), '/' => $this->r(200, array_diff_key(self::HEADERS, ['Strict-Transport-Security' => 1]))], [], 'http://localhost');
        self::assertSame('ok', $plainProbe['live_headers']['status'], $plainProbe['live_headers']['message']);

        $noHsts = $this->probe(['/' => $this->r(200, array_diff_key(self::HEADERS, ['Strict-Transport-Security' => 1]))]);
        self::assertStringContainsString('Strict-Transport-Security', $noHsts['live_headers']['message']);

        // A page PHP answered itself (its own CSP) is not the release.
        $php = $this->probe(['/' => $this->r(200, ['Content-Type' => 'text/html', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'"] + self::HEADERS)]);
        self::assertSame('fail', $php['live_page']['status']);
        // Extra origins from config.php are part of the expected policy.
        $origins = ['/' => $this->r(200, ['Content-Security-Policy' => FixedRoutes::csp(['https://cdn.example'])] + self::HEADERS)];
        self::assertSame('ok', $this->probe($origins, ['cspOrigins' => ['https://cdn.example']])['live_page']['status']);
        self::assertSame('fail', $this->probe($origins)['live_page']['status']);

        $notHtml = $this->probe(['/' => $this->r(200, ['Content-Type' => 'text/plain'] + self::HEADERS)]);
        self::assertSame('fail', $notHtml['live_page']['status']);
        // No live release (decided from the site's state, not from the answer): a warning, not a failure.
        $none = $this->probe(['/' => $this->r(404)], liveId: null);
        self::assertSame('warn', $none['live_page']['status']);
        self::assertSame('warn', $none['live_headers']['status']);
        self::assertSame('fail', $this->probe(['/' => $this->r(503)])['live_page']['status']);

        $stripped = $this->probe(['/_health/auth' => $this->r(200, [], '{"authorization_seen":false}')]);
        self::assertSame('fail', $stripped['authorization_header']['status']);
        self::assertStringContainsString('strips the Authorization header', $stripped['authorization_header']['message']);

        $http = $this->probe(['/.well-known/oauth-protected-resource' => $this->r(200, [], '{"resource":"http://cms.example/mcp"}')], ['baseUrl' => 'http://cms.example']);
        self::assertSame('warn', $http['https']['status']);
        $local = ['/.well-known/oauth-protected-resource' => $this->r(200, [], '{"resource":"http://localhost:8080/mcp"}')];
        self::assertSame('ok', $this->probe($local, ['baseUrl' => 'http://localhost:8080'])['https']['status']);
    }

    public function test_csp_holds_the_media_origin(): void
    {
        $config = ['storage' => new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret', 'https://cdn.example.net/site-a')];
        $based = ['/' => $this->r(200, ['Content-Security-Policy' => FixedRoutes::csp(['https://cdn.example.net'])] + self::HEADERS)];
        $ok = $this->probe($based, $config);
        self::assertSame('ok', $ok['live_page']['status'], $ok['live_page']['message']);
        self::assertSame('ok', $ok['live_headers']['status'], $ok['live_headers']['message']);
        // The policy without the media origin is not the one the release writes.
        $plain = $this->probe([], $config);
        self::assertSame('fail', $plain['live_page']['status']);
        self::assertSame('warn', $plain['live_headers']['status']);
    }

    /** @return array<string,mixed> */
    private static function withDownloads(): array
    {
        return ['media' => [...Config::MEDIA_DEFAULTS, 'download_extensions' => ['ifc']]];
    }

    public function test_files_route_probe(): void
    {
        $route = '/_files/m_000000000000/probe.bin';
        $reached = [$route => $this->r(404, ['X-Chat-Cms-Route' => 'files'])];
        $r = $this->probe($reached, self::withDownloads());
        self::assertSame('ok', $r['files_route']['status'], $r['files_route']['message']);
        self::assertSame(array_slice(self::IDS, 0, 5), array_slice(array_keys($r), 0, 5));

        // The live release's own 404 (no PHP behind the route) carries no route header.
        $r = $this->probe([$route => $this->r(404)], self::withDownloads());
        self::assertSame('fail', $r['files_route']['status']);
        self::assertSame('The /_files/ route does not reach PHP; add the _files rule from the shipped public_html/.htaccess', $r['files_route']['message']);

        self::assertArrayNotHasKey('files_route', $this->probe());

        $down = $this->probe(['/.well-known/oauth-protected-resource' => new \RuntimeException('refused')], self::withDownloads());
        self::assertSame('warn', $down['files_route']['status']);
        self::assertStringContainsString('skipped', $down['files_route']['message']);
    }

    private const string ROUTE = '/media/m_000000000000/probe.txt';
    private const string CDN_FILE = 'https://cdn.example.net/site-a/media/m_aaaaaaaaaaaa/a.jpg';

    /** @return array<string,mixed> the S3 driver, with the CDN base when $based */
    private static function s3(bool $based = false): array
    {
        return ['storage' => new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret', $based ? 'https://cdn.example.net/site-a' : null)];
    }

    /** The home page with the media origin in its policy, and the /media/ route reaching PHP. */
    private function s3Site(array $override = []): array
    {
        return $override + [
            '/' => $this->r(200, ['Content-Security-Policy' => FixedRoutes::csp(['https://cdn.example.net'])] + self::HEADERS),
            self::ROUTE => $this->r(404, ['X-Chat-Cms-Route' => 'media']),
        ];
    }

    private static function newest(): \Closure
    {
        return static fn (): ?array => ['url' => self::CDN_FILE, 'mime' => 'image/jpeg'];
    }

    public function test_media_route_ok(): void
    {
        $r = $this->probe([self::ROUTE => $this->r(404, ['X-Chat-Cms-Route' => 'media'])], self::s3());
        self::assertSame(['reachable', 'live_page', 'https', 'private_dirs', 'media_route', 'live_headers', 'authorization_header', 'upstream'], array_keys($r));
        self::assertSame('ok', $r['media_route']['status'], $r['media_route']['message']);
    }

    public function test_media_route_fail_without_the_header(): void
    {
        $r = $this->probe([self::ROUTE => $this->r(404)], self::s3());
        self::assertSame('fail', $r['media_route']['status']);
        self::assertSame('The /media/ route does not reach PHP; add the media rule from the shipped public_html/.htaccess', $r['media_route']['message']);
        self::assertSame('fail', $this->probe([self::ROUTE => $this->r(200, ['X-Chat-Cms-Route' => 'media'])], self::s3())['media_route']['status']);
        self::assertSame('fail', $this->probe([self::ROUTE => new \RuntimeException('reset')], self::s3())['media_route']['status']);
    }

    public function test_media_folder_still_checked_with_local_storage(): void
    {
        $local = ['storage' => new StorageConfig('local', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret')];
        $r = $this->probe([], $local);
        self::assertSame(self::IDS, array_keys($r));
        self::assertSame('ok', $r['media_folder']['status']);
    }

    public function test_s3_public_ok(): void
    {
        $file = (string) parse_url(self::CDN_FILE, PHP_URL_PATH);
        $r = $this->probe($this->s3Site([$file => $this->r(200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff'])]), self::s3(true), publicMedia: self::newest());
        self::assertSame(['reachable', 'live_page', 'https', 'private_dirs', 'media_route', 's3_public', 'live_headers', 'authorization_header', 'upstream'], array_keys($r));
        foreach ($r as $id => $x) {
            self::assertSame('ok', $x['status'], "$id: {$x['message']}");
        }
        $cdn = array_values(array_filter($this->calls, static fn (array $c): bool => $c[1] === self::CDN_FILE));
        self::assertCount(1, $cdn, 'the file is fetched at its absolute address');
        self::assertArrayNotHasKey('Host', $cdn[0][2]);
        // Without the CDN base there is nothing to check at another address.
        self::assertArrayNotHasKey('s3_public', $this->probe($this->s3Site(), self::s3(), publicMedia: self::newest()));
    }

    public function test_s3_public_fail_wrong_type(): void
    {
        $file = (string) parse_url(self::CDN_FILE, PHP_URL_PATH);
        $r = $this->probe($this->s3Site([$file => $this->r(200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'])]), self::s3(true), publicMedia: self::newest());
        self::assertSame('fail', $r['s3_public']['status']);
        self::assertStringContainsString(self::CDN_FILE, $r['s3_public']['message']);
        self::assertStringContainsString('application/octet-stream', $r['s3_public']['message']);
        self::assertStringContainsString('image/jpeg', $r['s3_public']['message']);
        self::assertStringContainsString('uses this site as its origin', $r['s3_public']['message']);
        self::assertStringNotContainsString('public access', $r['s3_public']['message'], 'the bucket stays private');

        $denied = $this->probe($this->s3Site([$file => $this->r(403, ['Content-Type' => 'application/xml'])]), self::s3(true), publicMedia: self::newest());
        self::assertSame('fail', $denied['s3_public']['status']);
        self::assertStringContainsString('403', $denied['s3_public']['message']);
        $down = $this->probe($this->s3Site([$file => new \RuntimeException('dns')]), self::s3(true), publicMedia: self::newest());
        self::assertSame('fail', $down['s3_public']['status']);
        self::assertStringContainsString(self::CDN_FILE, $down['s3_public']['message']);
    }

    public function test_s3_public_fail_without_nosniff(): void
    {
        $file = (string) parse_url(self::CDN_FILE, PHP_URL_PATH);
        $r = $this->probe($this->s3Site([$file => $this->r(200, ['Content-Type' => 'image/jpeg'])]), self::s3(true), publicMedia: self::newest());
        self::assertSame('fail', $r['s3_public']['status']);
        self::assertStringContainsString(self::CDN_FILE, $r['s3_public']['message']);
        self::assertStringContainsString('X-Content-Type-Options: nosniff', $r['s3_public']['message']);
    }

    public function test_s3_public_ok_when_nothing_is_stored(): void
    {
        $r = $this->probe($this->s3Site(), self::s3(true), publicMedia: static fn (): ?array => null);
        self::assertSame('ok', $r['s3_public']['status']);
        self::assertSame('No public media to check yet', $r['s3_public']['message']);
        // Unreachable: skipped like the rest.
        $down = $this->probe(['/.well-known/oauth-protected-resource' => new \RuntimeException('refused')], self::s3(true), publicMedia: self::newest());
        self::assertSame(['reachable', 'live_page', 'https', 'private_dirs', 'media_route', 's3_public', 'live_headers', 'authorization_header', 'upstream'], array_keys($down));
    }

    public function test_no_storage_checks_without_storage(): void
    {
        self::assertSame(self::IDS, array_keys($this->probe(publicMedia: self::newest())));
        self::assertSame(['reachable', 'live_page', 'https', 'private_dirs', 'media_folder', 'files_route', 'live_headers', 'authorization_header', 'upstream'], array_keys($this->probe([], self::withDownloads())));
    }

    public function test_private_file_probe(): void
    {
        $file = static fn (): ?string => '/data/files/m_000000000001/model.ifc';
        self::assertSame('ok', $this->probe(privateFile: $file)['private_dirs']['status']);

        $open = $this->probe(['/data/files/m_000000000001/model.ifc' => $this->r(200)], privateFile: $file);
        self::assertSame('fail', $open['private_dirs']['status']);
        self::assertStringContainsString('data/', $open['private_dirs']['message']);

        $none = $this->probe(['/data/files/m_000000000001/model.ifc' => $this->r(200)], privateFile: static fn (): ?string => null);
        self::assertSame('ok', $none['private_dirs']['status']);
    }

    public function test_upstream_probe(): void
    {
        $oidc = ['provider' => 'oidc', 'client_id' => 'a', 'client_secret' => 'b', 'discovery_url' => 'https://idp.example/.well-known/openid-configuration'];
        self::assertSame('ok', $this->probe(['/.well-known/openid-configuration' => $this->r(200)], ['signin' => $oidc])['upstream']['status']);
        self::assertSame('warn', $this->probe(['/.well-known/openid-configuration' => $this->r(502)], ['signin' => $oidc])['upstream']['status']);
        self::assertSame('warn', $this->probe(['/login/oauth/authorize' => new \RuntimeException('dns')], ['signin' => ['provider' => 'github', 'client_id' => 'a', 'client_secret' => 'b']])['upstream']['status']);
        self::assertSame('ok', $this->probe(['/login/oauth/authorize' => $this->r(200)], ['signin' => ['provider' => 'github', 'client_id' => 'a', 'client_secret' => 'b']])['upstream']['status']);
    }

    public function test_unreachable_site_skips_the_rest(): void
    {
        $r = $this->probe(['/.well-known/oauth-protected-resource' => new \RuntimeException('refused')]);
        self::assertSame(self::IDS, array_keys($r));
        self::assertSame('fail', $r['reachable']['status']);
        self::assertSame('the site does not answer at base_url', $r['reachable']['message']);
        foreach (array_slice($r, 1) as $id => $x) {
            self::assertSame('warn', $x['status'], $id);
            self::assertStringContainsString('skipped', $x['message'], $id);
        }
        // A wrong resource (another site answers at that address) is not reachable either.
        $wrong = $this->probe(['/.well-known/oauth-protected-resource' => $this->r(200, [], '{"resource":"https://other.example/mcp"}')]);
        self::assertSame('fail', $wrong['reachable']['status']);
    }

    public function test_probe_base_keeps_the_canonical_host(): void
    {
        $this->probe([], [], 'http://localhost');
        self::assertNotSame([], $this->calls);
        foreach ($this->calls as [$m, $url, $headers]) {
            if (str_starts_with($url, 'http://localhost/')) {
                self::assertSame('cms.example', $headers['Host'] ?? null, $url);
            }
        }
        $this->calls = [];
        $this->probe();
        foreach ($this->calls as [, , $headers]) {
            self::assertArrayNotHasKey('Host', $headers);
        }
    }

    public function test_probe_base_keeps_the_canonical_host_with_a_port(): void
    {
        $this->probe(['/.well-known/oauth-protected-resource' => $this->r(200, [], '{"resource":"http://localhost:8080/mcp"}')], ['baseUrl' => 'http://localhost:8080'], 'http://127.0.0.1:9');
        self::assertNotSame([], $this->calls);
        foreach ($this->calls as [, $url, $headers]) {
            self::assertSame('localhost:8080', $headers['Host'] ?? null, $url);
        }
    }

    public function test_no_paths_in_messages(): void
    {
        foreach ($this->probe(['/app/config.php' => $this->r(200)]) as $r) {
            self::assertStringNotContainsString('/home/', $r['message']);
            self::assertStringNotContainsString('config.php', $r['message']);
        }
    }

    public function test_probe_controller(): void
    {
        $c = new ProbeController();
        $with = $c->auth((new ServerRequest('GET', 'http://x/_health/auth'))->withHeader('Authorization', 'Bearer probe'));
        self::assertSame(['authorization_seen' => true], json_decode((string) $with->getBody(), true));
        self::assertSame('no-store', $with->getHeaderLine('Cache-Control'));
        self::assertStringStartsWith('application/json', $with->getHeaderLine('Content-Type'));
        $without = $c->auth(new ServerRequest('GET', 'http://x/_health/auth'));
        self::assertSame(['authorization_seen' => false], json_decode((string) $without->getBody(), true));
    }

    /**
     * The real curl helper on a real server: a HEAD answer carries Content-Length but no body, which curl must not
     * wait for (it would fail with "bytes missing", or stall until the timeout on a keep-alive connection).
     */
    public function test_curl_head_does_not_wait_for_a_body(): void
    {
        $dir = sys_get_temp_dir() . '/chatcms-head-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents("$dir/router.php", "<?php header('Content-Type: application/octet-stream'); header('Content-Length: 1000'); echo str_repeat('x', 1000);");
        $port = 20000 + random_int(0, 20000);
        $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/router.php"], [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $dir);
        self::assertIsResource($proc);
        try {
            $deadline = microtime(true) + 5;
            while (($c = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2)) === false && microtime(true) < $deadline) {
                usleep(50_000);
            }
            self::assertNotFalse($c, 'PHP server did not start');
            fclose($c);

            $curl = new \ReflectionMethod(HttpProbes::class, 'curl');
            $start = microtime(true);
            $r = $curl->invoke(null, 'HEAD', "http://127.0.0.1:$port/data/files/m_000000000001/model.ifc", []);
            self::assertSame(200, $r['status']);
            self::assertSame('', $r['body']);
            self::assertLessThan(3, microtime(true) - $start);

            $get = $curl->invoke(null, 'GET', "http://127.0.0.1:$port/x", []);
            self::assertSame(1000, strlen($get['body']));
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink("$dir/router.php");
            @rmdir($dir);
        }
    }
}
