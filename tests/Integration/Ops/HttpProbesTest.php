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
    private function probe(array $override = [], array $config = [], ?string $probeBase = null, ?string $liveId = 'r_0001', ?\Closure $privateFile = null, ?\Closure $publicMedia = null, ?\Closure $incomingProbe = null, ?\Closure $listedDownload = null): array
    {
        $c = new Config(...($config + ['baseUrl' => self::BASE, 'allowSetup' => false, 'retention' => 5, 'users' => []]));
        // Always an explicit probe base: the environment's CHATCMS_PROBE_BASE must not leak into a test.
        $out = [];
        foreach ((new HttpProbes($c, $this->http($override), $probeBase ?? $c->baseUrl, static fn (): ?string => $liveId, $privateFile, $publicMedia, $incomingProbe, $listedDownload))->run() as $r) {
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
    private const string PROBE = 'incoming/.probe-0123456789abcdef';
    private const string CORS = '/site-a/incoming/.cors-probe';
    private const string DOWNLOAD = 'files/m_dddddddddddd/model.ifc';
    private const array DIRECT_IDS = ['reachable', 'live_page', 'https', 'private_dirs', 'media_route', 's3_public', 's3_private', 's3_cors', 'live_headers', 'authorization_header', 'upstream'];

    /** @var list<string> what the incoming probe did: "put", "delete" */
    private array $probeLog = [];

    /** @return array<string,mixed> the S3 driver in direct mode, the bucket public at the CDN address */
    private static function direct(): array
    {
        return ['storage' => new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret', 'https://cdn.example.net/site-a', 'site-a/', access: 'direct')];
    }

    /** A healthy direct site: public media served, incoming/ and files/ not public, CORS allowing PUT from the site. */
    private function directSite(array $override = []): array
    {
        return $this->s3Site($override + [
            (string) parse_url(self::CDN_FILE, PHP_URL_PATH) => $this->r(200, ['Content-Type' => 'image/jpeg']),
            '/site-a/' . self::PROBE => $this->r(403, ['Content-Type' => 'application/xml']),
            '/site-a/' . self::DOWNLOAD => $this->r(403),
            self::CORS => $this->r(200, ['Access-Control-Allow-Origin' => self::BASE, 'Access-Control-Allow-Methods' => 'GET, PUT']),
        ]);
    }

    /** Like App's: writes the probe (or answers the error code), runs the check, deletes the probe in every case. */
    private function incomingProbe(?string $error = null): \Closure
    {
        return function (\Closure $check) use ($error): mixed {
            if ($error !== null) {
                return $error;
            }
            $this->probeLog[] = 'put';
            try {
                return $check(self::PROBE);
            } finally {
                $this->probeLog[] = 'delete';
            }
        };
    }

    /** @return array<string,array{status:string,message:string}> */
    private function directProbe(array $override = [], ?string $error = null, ?string $download = null): array
    {
        return $this->probe($this->directSite($override), self::direct(), publicMedia: self::newest(), incomingProbe: $this->incomingProbe($error), listedDownload: static fn (): ?string => $download);
    }

    public function test_s3_private_ok(): void
    {
        $r = $this->directProbe(download: self::DOWNLOAD);
        self::assertSame(self::DIRECT_IDS, array_keys($r));
        foreach ($r as $id => $x) {
            self::assertSame('ok', $x['status'], "$id: {$x['message']}");
        }
        self::assertSame(['put', 'delete'], $this->probeLog);
        $urls = array_column($this->calls, 1);
        self::assertContains('https://cdn.example.net/site-a/' . self::PROBE, $urls);
        self::assertContains('https://cdn.example.net/site-a/' . self::DOWNLOAD, $urls);
    }

    public function test_s3_private_fails_on_a_public_incoming(): void
    {
        $r = $this->directProbe(['/site-a/' . self::PROBE => $this->r(200, ['Content-Type' => 'text/plain'], 'probe')]);
        self::assertSame('fail', $r['s3_private']['status']);
        self::assertSame('Uploads that are not checked yet are publicly readable; set media.storage.private_bucket or limit the public policy to media/*', $r['s3_private']['message']);
        self::assertSame(['put', 'delete'], $this->probeLog);
    }

    public function test_s3_private_warns_on_a_public_download(): void
    {
        $r = $this->directProbe(['/site-a/' . self::DOWNLOAD => $this->r(200)], download: self::DOWNLOAD);
        self::assertSame('warn', $r['s3_private']['status']);
        self::assertStringStartsWith('Listed downloads are publicly readable in the bucket; ', $r['s3_private']['message']);
        self::assertSame(['put', 'delete'], $this->probeLog);
        // Without a stored download only incoming/ is checked.
        self::assertSame('ok', $this->directProbe(['/site-a/' . self::DOWNLOAD => $this->r(200)])['s3_private']['status']);
    }

    public function test_s3_private_warns_when_the_probe_cannot_be_written(): void
    {
        $r = $this->directProbe(error: 'AccessDenied');
        self::assertSame('warn', $r['s3_private']['status']);
        self::assertSame('Not checked (AccessDenied)', $r['s3_private']['message']);
        self::assertSame([], $this->probeLog);
        // A public address that does not answer proves nothing: not checked, and the probe is still deleted.
        $this->probeLog = [];
        $down = $this->directProbe(['/site-a/' . self::PROBE => new \RuntimeException('dns')], download: self::DOWNLOAD);
        self::assertSame('warn', $down['s3_private']['status']);
        self::assertSame('Not checked (the public address did not answer)', $down['s3_private']['message']);
        self::assertSame(['put', 'delete'], $this->probeLog);
    }

    public function test_s3_private_trusts_a_private_bucket(): void
    {
        $storage = new StorageConfig('s3', 'https://s3.example.com', 'eu-central-1', 'media-bucket', 'AKIAEXAMPLE', 'secret', 'https://cdn.example.net/site-a', 'site-a/', access: 'direct', privateBucket: 'media-private');
        $r = $this->probe($this->directSite(), ['storage' => $storage], publicMedia: self::newest(), incomingProbe: $this->incomingProbe(), listedDownload: static fn (): ?string => self::DOWNLOAD);
        self::assertSame('ok', $r['s3_private']['status']);
        self::assertSame('Uploads not checked yet and listed downloads are kept in the private bucket, not at public_url.', $r['s3_private']['message']);
        self::assertSame([], $this->probeLog, 'no probe object is written');
        $urls = array_column($this->calls, 1);
        self::assertNotContains('https://cdn.example.net/site-a/' . self::PROBE, $urls);
        self::assertNotContains('https://cdn.example.net/site-a/' . self::DOWNLOAD, $urls);
    }

    public function test_s3_cors(): void
    {
        $r = $this->directProbe();
        self::assertSame('ok', $r['s3_cors']['status'], $r['s3_cors']['message']);
        $preflight = array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === 'OPTIONS'));
        self::assertCount(1, $preflight);
        self::assertSame('https://media-bucket.s3.example.com/site-a/incoming/.cors-probe', $preflight[0][1]);
        self::assertSame(['Origin' => self::BASE, 'Access-Control-Request-Method' => 'PUT', 'Access-Control-Request-Headers' => 'content-type'], $preflight[0][2]);

        $any = $this->directProbe([self::CORS => $this->r(204, ['access-control-allow-origin' => '*', 'access-control-allow-methods' => 'PUT'])]);
        self::assertSame('ok', $any['s3_cors']['status']);

        $fail = 'The upload page cannot send files to the bucket: its CORS rules do not allow PUT from https://cms.example; see "CORS" in docs/media.md';
        foreach ([
            'no header' => $this->r(200, ['Access-Control-Allow-Methods' => 'PUT']),
            'other origin' => $this->r(200, ['Access-Control-Allow-Origin' => 'https://other.example', 'Access-Control-Allow-Methods' => 'PUT']),
            'no PUT' => $this->r(200, ['Access-Control-Allow-Origin' => self::BASE, 'Access-Control-Allow-Methods' => 'GET, HEAD']),
            'answered 403' => $this->r(403, ['Content-Type' => 'application/xml']),
            'down' => new \RuntimeException('dns'),
        ] as $case => $answer) {
            $r = $this->directProbe([self::CORS => $answer]);
            self::assertSame('fail', $r['s3_cors']['status'], $case);
            self::assertSame($fail, $r['s3_cors']['message'], $case);
        }
    }

    public function test_s3_public_in_direct_mode(): void
    {
        $r = $this->directProbe();
        self::assertSame('ok', $r['s3_public']['status'], 'no nosniff needed: S3 cannot set it');
        $wrong = $this->directProbe([(string) parse_url(self::CDN_FILE, PHP_URL_PATH) => $this->r(403)]);
        self::assertSame('fail', $wrong['s3_public']['status']);
        self::assertSame('The public media file ' . self::CDN_FILE . " answered 403 instead of 200; check that media.storage.public_url is the bucket's public address, including the prefix, and that media/* is publicly readable", $wrong['s3_public']['message']);
    }

    public function test_no_direct_checks_in_server_mode(): void
    {
        $file = (string) parse_url(self::CDN_FILE, PHP_URL_PATH);
        $r = $this->probe($this->s3Site([$file => $this->r(200, ['Content-Type' => 'image/jpeg', 'X-Content-Type-Options' => 'nosniff'])]), self::s3(true), publicMedia: self::newest(), incomingProbe: $this->incomingProbe(), listedDownload: static fn (): ?string => self::DOWNLOAD);
        self::assertSame(['reachable', 'live_page', 'https', 'private_dirs', 'media_route', 's3_public', 'live_headers', 'authorization_header', 'upstream'], array_keys($r));
        self::assertSame([], $this->probeLog);
        self::assertSame([], array_filter($this->calls, static fn (array $c): bool => $c[0] === 'OPTIONS'));
        // Unreachable: the direct checks are skipped like the rest.
        $down = $this->probe(['/.well-known/oauth-protected-resource' => new \RuntimeException('refused')], self::direct(), incomingProbe: $this->incomingProbe());
        self::assertSame(self::DIRECT_IDS, array_keys($down));
        self::assertSame([], $this->probeLog);
    }
}
