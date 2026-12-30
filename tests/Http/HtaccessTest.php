<?php

declare(strict_types=1);

namespace ChatCms\Tests\Http;

use PHPUnit\Framework\TestCase;

/**
 * The shipped .htaccess set on a real Apache host (mod_php or PHP-FPM), over raw HTTP. Run by scripts/test-http once per
 * host; skipped unless CHATCMS_HTTP_BASE (http://localhost:<port>, the site's base_url) is set. The media test
 * also needs CHATCMS_HTTP_SITE, the host's web root on a shared volume, to place files there.
 * The site is seeded with `cms init` and one published slug change (/about/ -> /about-us/).
 */
final class HtaccessTest extends TestCase
{
    private const CSP = "default-src 'self'; script-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; "
        . "frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
    private const MEDIA = 'media/m_000000000000';
    private const PHP_PAYLOAD = '<?php echo "R" . "AN";';

    /** Every URL the suite requests: none may ever answer 5xx. */
    private const URLS = [
        '/', '/about-us/', '/about/', '/about', '/missing', '/missing/deeper/', '/sitemap.xml', '/robots.txt', '/404.html',
        '/mcp', '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp', '/_health/auth', '/_tick',
        '/index.php', '/setup', '/upload', '/upload/status?t=x', '/upload/direct?t=x', '/upload/complete?t=x', '/signin', '/export', '/export?t=x', '/_files/m_000000000000/probe.bin', '/_files/x',
        '/' . self::MEDIA . '/probe.txt', '/' . self::MEDIA . '/a/b',
        '/media/', '/' . self::MEDIA . '/', '/media/.staging/', '/media/.staging/a.jpg', '/media/.htaccess',
        '/data/', '/data/installed', '/data/.htaccess', '/app/', '/app/config.php', '/app/.htaccess',
        '/app/vendor/autoload.php', '/app/bin/cms', '/app/schema.php', '/releases/../app/config.php', '/releases/../app',
        '/releases/', '/releases/current/', '/releases/current/.htaccess', '/releases/.live', '/.htaccess', '/.git/config',
        '/releases/current/about-us/', '/releases/r_0001/', '/releases/r_0001/about/', '/%72eleases/r_0001/',
        '//releases/r_0001/', '/releases', '/assets/', '/assets/.htaccess', '/assets/islands-0000000000000000.js',
        '/assets/islands-0000000000000000.css',
    ];

    /** Release folders are never requested directly: an old release would keep unpublished pages reachable. */
    private const RELEASE_URLS = [
        '/releases', '/releases/', '/releases/current/', '/releases/current/about-us/', '/releases/current/404.html',
        '/releases/r_0001/', '/releases/r_0001/about/', '/releases/r_0001/index.html', '/%72eleases/r_0001/',
        '//releases/r_0001/', '/releases/.live',
    ];

    private string $host = '';
    private int $port = 80;
    /** @var list<string> files this test wrote into the site, removed in tearDown */
    private array $written = [];

    protected function setUp(): void
    {
        $base = getenv('CHATCMS_HTTP_BASE');
        if ($base === false || $base === '') {
            self::markTestSkipped('CHATCMS_HTTP_BASE is not set (run scripts/test-http)');
        }
        $parts = parse_url($base);
        $this->host = (string) ($parts['host'] ?? 'localhost');
        $this->port = (int) ($parts['port'] ?? 80);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->written) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
    }

    public function test_live_pages_and_headers(): void
    {
        $home = $this->request('GET', '/');
        self::assertSame(200, $home['status']);
        self::assertStringStartsWith('text/html', $home['headers']['content-type'] ?? '');
        $this->assertLiveHeaders($home, 'GET /');
        // Plain http: the HSTS line in the root .htaccess must be accepted by Apache and stay silent.
        self::assertArrayNotHasKey('strict-transport-security', $home['headers']);

        self::assertSame(200, $this->request('GET', '/about-us/')['status']);
        self::assertSame(200, $this->request('HEAD', '/')['status']);

        $missing = $this->request('GET', '/missing');
        self::assertSame(404, $missing['status']);
        $this->assertLiveHeaders($missing, 'GET /missing');
        $page404 = $this->request('GET', '/404.html');
        self::assertSame(200, $page404['status']);
        self::assertStringContainsString('<html', $page404['body']);
        self::assertSame($page404['body'], $missing['body'], 'the rendered 404 page');

        // The manifest's redirect for the moved page, with and without the trailing slash.
        foreach (['/about/', '/about'] as $old) {
            $r = $this->request('GET', $old);
            self::assertSame(301, $r['status'], $old);
            self::assertMatchesRegularExpression('#^(https?://[^/]+)?/about-us/$#', $r['headers']['location'] ?? '', $old);
        }

        // Static files are public for any Host; only the dynamic routes are tied to the canonical host.
        self::assertSame(200, $this->request('GET', '/', headers: ['Host' => 'other.example'])['status']);
    }

    public function test_dynamic_routes_reach_php(): void
    {
        $mcp = $this->mcpWithoutToken();
        self::assertSame(401, $mcp['status']);
        self::assertStringStartsWith('Bearer', $mcp['headers']['www-authenticate'] ?? '');
        self::assertStringContainsString("resource_metadata=\"{$this->base()}/.well-known/oauth-protected-resource/mcp\"", $mcp['headers']['www-authenticate'] ?? '');
        self::assertSame('nosniff', $mcp['headers']['x-content-type-options'] ?? null);
        self::assertArrayNotHasKey('strict-transport-security', $mcp['headers']);

        foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'] as $path) {
            $meta = $this->request('GET', $path);
            self::assertSame(200, $meta['status'], $path);
            self::assertStringStartsWith('application/json', $meta['headers']['content-type'] ?? '', $path);
            $json = json_decode($meta['body'], true);
            self::assertIsArray($json, $path);
            self::assertSame($this->base() . '/mcp', $json['resource'] ?? null, $path);
        }

        // The canonical-host check runs under the web server too: another Host is 421, not served.
        $other = $this->request('GET', '/.well-known/oauth-protected-resource', headers: ['Host' => 'other.example']);
        self::assertSame(421, $other['status']);
    }

    public function test_authorization_header_reaches_php(): void
    {
        // A bearer token on /mcp is seen and refused as invalid, which only happens when the Authorization
        // header reached PHP (without it the answer is the plain "no token" challenge).
        $withToken = $this->request('POST', '/mcp', $this->mcpBody(), $this->mcpHeaders() + ['Authorization' => 'Bearer x']);
        self::assertSame(401, $withToken['status']);
        self::assertStringContainsString('invalid_token', ($withToken['headers']['www-authenticate'] ?? '') . $withToken['body']);
        self::assertStringNotContainsString('invalid_token', ($this->mcpWithoutToken()['headers']['www-authenticate'] ?? ''));

        $r = $this->request('GET', '/_health/auth', headers: ['Authorization' => 'Bearer x']);
        self::assertSame(200, $r['status']);
        self::assertSame(['authorization_seen' => true], json_decode($r['body'], true));

        // /export reaches the front controller: without a signin section there is no such route, so the Router's
        // plain 404 (not the live site's 404 page).
        $r = $this->request('GET', '/export?t=x');
        self::assertSame(404, $r['status']);
        self::assertSame('Not found', $r['body']);
    }

    public function test_listed_download_is_served_through_php(): void
    {
        $files = $this->siteDir() . '/data/files';
        $dir = "$files/m_00000000d0a1";
        $this->write($files, null);
        $this->write($dir, null);
        $content = "ISO-10303-21;\nHEADER;\nENDSEC;\n";
        $this->write("$dir/model.ifc", $content);
        $url = '/_files/m_00000000d0a1/model.ifc';

        $get = $this->request('GET', $url);
        self::assertSame(200, $get['status']);
        self::assertSame($content, $get['body']);
        self::assertSame('application/octet-stream', $get['headers']['content-type'] ?? '');
        self::assertSame('attachment; filename="model.ifc"', $get['headers']['content-disposition'] ?? '');
        self::assertSame('nosniff', $get['headers']['x-content-type-options'] ?? '');
        self::assertSame("default-src 'none'; sandbox", $get['headers']['content-security-policy'] ?? '');
        self::assertSame('bytes', $get['headers']['accept-ranges'] ?? '');
        self::assertArrayNotHasKey('set-cookie', $get['headers']);

        $head = $this->request('HEAD', $url);
        self::assertSame(200, $head['status']);
        // Apache may drop the length of a HEAD answer (it does on both test hosts), but must never send a wrong one.
        self::assertContains($head['headers']['content-length'] ?? (string) strlen($content), [(string) strlen($content)]);
        self::assertSame('', $head['body']);
        self::assertArrayNotHasKey('set-cookie', $head['headers']);

        $range = $this->request('GET', $url, headers: ['Range' => 'bytes=0-0']);
        self::assertSame(206, $range['status']);
        self::assertSame('I', $range['body']);
        self::assertSame('bytes 0-0/' . strlen($content), $range['headers']['content-range'] ?? '');
        self::assertArrayNotHasKey('set-cookie', $range['headers']);
    }

    public function test_media_never_executes(): void
    {
        $dir = $this->siteDir() . '/' . self::MEDIA;
        $this->write($dir, null);
        foreach (['x.php', 'x.php.jpg', 'x.phtml', 'x.PHP', 'x.php5', 'x.phar', 'x.php.'] as $name) {
            $this->write("$dir/$name", self::PHP_PAYLOAD);
        }
        $this->write("$dir/doc.pdf", "%PDF-1.4\n%%EOF\n");
        $this->write("$dir/doc.docx", "PK\x03\x04 not really a document");
        $this->write("$dir/data.csv", "a,b\n1,2\n");
        $this->write("$dir/clip.mp4", "\0\0\0\x18ftypmp42");
        $this->write("$dir/w800.webp", 'RIFF....WEBPVP8 ');
        $this->write("$dir/pic.jpg", (string) base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q=='));
        $this->write($this->siteDir() . '/media/.staging', null);
        $this->write($this->siteDir() . '/media/.staging/a.jpg', 'staged');

        $php = $this->request('GET', '/' . self::MEDIA . '/x.php');
        self::assertSame(403, $php['status']);
        foreach (['x.php', 'x.php.jpg', 'x.phtml', 'x.PHP', 'x.php5', 'x.phar', 'x.php.'] as $name) {
            $r = $this->request('GET', '/' . self::MEDIA . '/' . $name);
            self::assertStringNotContainsString('RAN', $r['body'], "$name must never run");
            self::assertContains($r['status'], [403, 404, 200], $name);
            if ($r['status'] === 200) {
                // Served at all only as inert bytes (x.php.jpg as an image), never as HTML or PHP output.
                self::assertSame(self::PHP_PAYLOAD, $r['body'], $name);
                self::assertStringNotContainsString('html', $r['headers']['content-type'] ?? '', $name);
                if ($name === 'x.php.jpg') {
                    self::assertSame('image/jpeg', $r['headers']['content-type'] ?? null);
                }
            }
        }

        foreach (['/media/', '/' . self::MEDIA . '/'] as $path) {
            self::assertContains($this->request('GET', $path)['status'], [403, 404], $path);
        }
        foreach (['/media/.staging/', '/media/.staging/a.jpg'] as $path) {
            self::assertSame(404, $this->request('GET', $path)['status'], $path);
        }
        self::assertContains($this->request('GET', '/media/.htaccess')['status'], [403, 404]);

        $pdf = $this->request('GET', '/' . self::MEDIA . '/doc.pdf');
        self::assertSame(200, $pdf['status']);
        self::assertStringStartsWith('attachment', $pdf['headers']['content-disposition'] ?? '');
        self::assertSame('nosniff', $pdf['headers']['x-content-type-options'] ?? null);

        $jpg = $this->request('GET', '/' . self::MEDIA . '/pic.jpg');
        self::assertSame(200, $jpg['status']);
        self::assertSame('image/jpeg', $jpg['headers']['content-type'] ?? null);
        self::assertSame('nosniff', $jpg['headers']['x-content-type-options'] ?? null);
        self::assertArrayNotHasKey('content-disposition', $jpg['headers'], 'images are shown in pages');
        $webp = $this->request('GET', '/' . self::MEDIA . '/w800.webp');
        self::assertSame(200, $webp['status']);
        self::assertArrayNotHasKey('content-disposition', $webp['headers']);

        // Every other file is a download, with its own type whatever the host's mime.types says.
        $downloads = [
            'doc.pdf' => 'application/pdf',
            'doc.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'data.csv' => 'text/csv; charset=utf-8',
            'clip.mp4' => 'video/mp4',
        ];
        foreach ($downloads as $name => $type) {
            $r = $this->request('GET', '/' . self::MEDIA . '/' . $name);
            self::assertSame(200, $r['status'], $name);
            self::assertStringStartsWith('attachment', $r['headers']['content-disposition'] ?? '', $name);
            self::assertSame($type, $r['headers']['content-type'] ?? null, $name);
            self::assertSame('nosniff', $r['headers']['x-content-type-options'] ?? null, $name);
        }
    }

    public function test_private_dirs_denied(): void
    {
        $paths = [
            '/data/', '/data/installed', '/data/.htaccess', '/app/', '/app/config.php', '/app/.htaccess',
            '/app/vendor/autoload.php', '/app/bin/cms', '/app/schema.php', '/releases/../app/config.php',
            '/releases/../app', '/releases/', '/releases/current/.htaccess', '/releases/.live',
            '/.htaccess', '/.git/config',
        ];
        foreach ($paths as $path) {
            $r = $this->request('GET', $path);
            self::assertContains($r['status'], [403, 404], "$path answered {$r['status']}");
            self::assertStringNotContainsString('<?php', $r['body'], $path);
            self::assertStringNotContainsString('base_url', $r['body'], $path);
        }
        // r_0001 is the release `cms init` published; the about page has moved since (it lives at /about-us/).
        foreach (self::RELEASE_URLS as $path) {
            self::assertSame(404, $this->request('GET', $path)['status'], $path);
        }
    }

    public function test_certificate_challenge_files_are_served(): void
    {
        // HTTP-01 (Let's Encrypt) and AutoSSL/DCV checks fetch a file the host drops into the web root; neither the
        // not-installed rule nor the live-release catch-all may take it away.
        $root = $this->siteDir();
        $this->write("$root/.well-known", null);
        foreach (['acme-challenge', 'pki-validation'] as $dir) {
            $this->write("$root/.well-known/$dir", null);
            $this->write("$root/.well-known/$dir/token-123", "challenge $dir");
            $r = $this->request('GET', "/.well-known/$dir/token-123");
            self::assertSame(200, $r['status'], $dir);
            self::assertSame("challenge $dir", $r['body'], $dir);
        }
        // Other dotfiles there stay hidden.
        self::assertSame(404, $this->request('GET', '/.well-known/acme-challenge/.hidden')['status']);
    }

    public function test_islands_bundle_is_served(): void
    {
        $hash = hash_file('sha256', $this->siteDir() . '/app/templates/islands.js');
        self::assertNotFalse($hash);
        $r = $this->request('GET', '/assets/islands-' . substr($hash, 0, 16) . '.js');

        self::assertSame(200, $r['status']);
        self::assertMatchesRegularExpression('#^(text|application)/javascript#', $r['headers']['content-type'] ?? '');
        self::assertSame('public, max-age=31536000, immutable', $r['headers']['cache-control'] ?? '');
        $this->assertLiveHeaders($r, 'GET islands bundle');
    }

    public function test_islands_stylesheet_is_served(): void
    {
        $hash = hash_file('sha256', $this->siteDir() . '/app/templates/islands.css');
        self::assertNotFalse($hash);
        $r = $this->request('GET', '/assets/islands-' . substr($hash, 0, 16) . '.css');

        self::assertSame(200, $r['status']);
        self::assertMatchesRegularExpression('#^text/css#', $r['headers']['content-type'] ?? '');
        self::assertSame('public, max-age=31536000, immutable', $r['headers']['cache-control'] ?? '');
        $this->assertLiveHeaders($r, 'GET islands stylesheet');
    }

    public function test_missing_islands_bundle_is_not_cached_immutable(): void
    {
        $r = $this->request('GET', '/assets/islands-0000000000000000.js');
        self::assertSame(404, $r['status']);
        self::assertStringNotContainsString('immutable', $r['headers']['cache-control'] ?? '');
    }

    public function test_files_route_reaches_php(): void
    {
        $r = $this->request('GET', '/_files/m_000000000000/probe.bin');
        self::assertSame(404, $r['status']);
        self::assertSame('files', $r['headers']['x-chat-cms-route'] ?? '');
        self::assertSame('nosniff', $r['headers']['x-content-type-options'] ?? '');
        // A page slug that merely looks similar still goes to the live release.
        $page = $this->request('GET', '/files/x');
        self::assertArrayNotHasKey('x-chat-cms-route', $page['headers']);
        self::assertSame(404, $page['status']);
    }

    public function test_tick_reaches_php(): void
    {
        // The daily re-render is off on this site: the router's own 404, not the 404 page of the live release.
        $r = $this->request('GET', '/_tick');
        self::assertSame(404, $r['status']);
        self::assertSame('Not found', $r['body']);
    }

    public function test_missing_media_reaches_php(): void
    {
        // Not on this disk: the front controller answers (with local storage, its 404), never the live release.
        $r = $this->request('GET', '/' . self::MEDIA . '/probe.txt');
        self::assertSame(404, $r['status']);
        self::assertSame('media', $r['headers']['x-chat-cms-route'] ?? '');
        self::assertSame('no-store', $r['headers']['cache-control'] ?? '');
        self::assertSame('nosniff', $r['headers']['x-content-type-options'] ?? '');
        self::assertSame('Not found', $r['body']);
    }

    public function test_stored_media_is_still_served_by_the_web_server(): void
    {
        $dir = $this->siteDir() . '/' . self::MEDIA;
        $this->write($dir, null);
        $this->write("$dir/doc.pdf", "%PDF-1.4\n%%EOF\n");
        $this->write("$dir/w800.webp", 'RIFF....WEBPVP8 ');

        $pdf = $this->request('GET', '/' . self::MEDIA . '/doc.pdf');
        self::assertSame(200, $pdf['status']);
        self::assertSame("%PDF-1.4\n%%EOF\n", $pdf['body']);
        self::assertArrayNotHasKey('x-chat-cms-route', $pdf['headers']);
        self::assertSame('application/pdf', $pdf['headers']['content-type'] ?? '');
        self::assertSame('attachment', $pdf['headers']['content-disposition'] ?? '');
        self::assertSame("default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox", $pdf['headers']['content-security-policy'] ?? '');
        self::assertSame('public, max-age=31536000, immutable', $pdf['headers']['cache-control'] ?? '');
        self::assertSame('nosniff', $pdf['headers']['x-content-type-options'] ?? '');
        self::assertNotSame('', $pdf['headers']['etag'] ?? '', 'Apache\'s own ETag');

        $webp = $this->request('GET', '/' . self::MEDIA . '/w800.webp');
        self::assertSame(200, $webp['status']);
        self::assertArrayNotHasKey('x-chat-cms-route', $webp['headers']);
        self::assertArrayNotHasKey('content-disposition', $webp['headers']);

        // Staging stays the web server's 404, never PHP's.
        $this->write($this->siteDir() . '/media/.staging', null);
        $this->write($this->siteDir() . '/media/.staging/x', 'staged');
        foreach (['/media/.staging/x', '/media/.staging/missing'] as $path) {
            $r = $this->request('GET', $path);
            self::assertSame(404, $r['status'], $path);
            self::assertArrayNotHasKey('x-chat-cms-route', $r['headers'], $path);
            self::assertStringNotContainsString('staged', $r['body'], $path);
        }
    }

    public function test_upload_status_reaches_php(): void
    {
        $r = $this->request('GET', '/upload/status?t=' . str_repeat('a', 32));
        self::assertSame(410, $r['status']);
        self::assertStringStartsWith('application/json', $r['headers']['content-type'] ?? '');
        self::assertSame('no-store', $r['headers']['cache-control'] ?? '');
        self::assertSame('expired', json_decode($r['body'], true)['status'] ?? null);
    }

    /** The direct-mode steps reach PHP; the demo site stores media locally, so PHP refuses them as not direct. */
    public function test_direct_upload_routes_reach_php(): void
    {
        foreach (['/upload/direct', '/upload/complete'] as $path) {
            $r = $this->request('POST', $path . '?t=' . str_repeat('a', 32));
            self::assertSame(404, $r['status'], $path);
            self::assertStringStartsWith('application/json', $r['headers']['content-type'] ?? '', $path);
            self::assertSame('not_direct', json_decode($r['body'], true)['reason'] ?? null, $path);
        }
    }

    public function test_page_whose_path_contains_releases_is_served(): void
    {
        // The /releases gate narrows on the raw request line (THE_REQUEST); on Apache REDIRECT_STATUS still decides,
        // so a live page such as /press-releases/ works.
        $releases = glob($this->siteDir() . '/releases/r_*', GLOB_ONLYDIR) ?: [];
        self::assertNotEmpty($releases);
        foreach ($releases as $dir) {
            $this->write("$dir/press-releases", null);
            $this->write("$dir/press-releases/index.html", '<!doctype html><html><body>press</body></html>');
        }
        $r = $this->request('GET', '/press-releases/');
        self::assertSame(200, $r['status']);
        self::assertStringContainsString('press', $r['body']);
        $this->assertLiveHeaders($r, 'GET /press-releases/');
    }

    public function test_no_500_anywhere(): void
    {
        foreach (self::URLS as $path) {
            foreach (['GET', 'HEAD'] as $method) {
                $r = $this->request($method, $path);
                self::assertGreaterThan(0, $r['status'], "$method $path: no status line");
                self::assertLessThan(500, $r['status'], "$method $path answered {$r['status']}");
            }
        }
        self::assertLessThan(500, $this->mcpWithoutToken()['status']);
    }

    /** @param array{status:int, headers:array<string,string>, all:array<string,list<string>>, body:string} $r */
    private function assertLiveHeaders(array $r, string $what): void
    {
        // Exactly once each: a second, different copy (root and release .htaccess both setting one) would be
        // combined or picked arbitrarily by browsers.
        $expected = [
            'content-security-policy' => self::CSP,
            'x-content-type-options' => 'nosniff',
            'referrer-policy' => 'strict-origin-when-cross-origin',
            'x-frame-options' => 'DENY',
        ];
        foreach ($expected as $name => $value) {
            self::assertSame([$value], $r['all'][$name] ?? [], "$what: $name");
        }
    }

    /** @return array{status:int, headers:array<string,string>, all:array<string,list<string>>, body:string} */
    private function mcpWithoutToken(): array
    {
        return $this->request('POST', '/mcp', $this->mcpBody(), $this->mcpHeaders());
    }

    private function mcpBody(): string
    {
        return '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"htaccess-test","version":"1"}}}';
    }

    /** @return array<string,string> */
    private function mcpHeaders(): array
    {
        return ['Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'];
    }

    private function base(): string
    {
        return "http://{$this->host}:{$this->port}";
    }

    private function siteDir(): string
    {
        $site = getenv('CHATCMS_HTTP_SITE');
        if ($site === false || $site === '' || !is_dir($site)) {
            self::markTestSkipped('CHATCMS_HTTP_SITE (the host\'s web root on a shared volume) is not set');
        }
        return rtrim($site, '/');
    }

    /** A file (or, with null, a folder) in the site, removed again in tearDown. */
    private function write(string $path, ?string $content): void
    {
        if ($content === null) {
            if (!is_dir($path)) {
                self::assertTrue(mkdir($path, 0775, true), $path);
                $this->written[] = $path;
            }
            return;
        }
        self::assertNotFalse(file_put_contents($path, $content), $path);
        $this->written[] = $path;
    }

    /**
     * One raw HTTP/1.1 request (Connection: close), path sent exactly as given (no client-side normalisation of
     * ".."). Host defaults to the base URL's host:port. Redirects are not followed; chunked bodies are decoded.
     * 'headers' keeps the last value of each header, 'all' every value in order.
     * (HTTP/1.1 because mod_php answers even an HTTP/1.0 request with a chunked body.)
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,string>, all:array<string,list<string>>, body:string}
     */
    private function request(string $method, string $path, string $body = '', array $headers = []): array
    {
        $headers += ['Host' => "{$this->host}:{$this->port}", 'Connection' => 'close'];
        if ($body !== '') {
            $headers['Content-Length'] = (string) strlen($body);
        }
        $socket = @fsockopen($this->host, $this->port, $errno, $error, 5);
        self::assertNotFalse($socket, "cannot connect to {$this->base()}: $error");
        stream_set_timeout($socket, 10);
        $head = "$method $path HTTP/1.1\r\n";
        foreach ($headers as $k => $v) {
            $head .= "$k: $v\r\n";
        }
        fwrite($socket, "$head\r\n$body");
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        [$top, $content] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $top);
        $out = ['status' => (int) (explode(' ', (string) array_shift($lines))[1] ?? 0), 'headers' => [], 'all' => [], 'body' => $content];
        foreach ($lines as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $out['headers'][strtolower(trim($k))] = trim($v);
                $out['all'][strtolower(trim($k))][] = trim($v);
            }
        }
        if (strcasecmp($out['headers']['transfer-encoding'] ?? '', 'chunked') === 0) {
            $out['body'] = self::dechunk($content);
        }
        return $out;
    }

    private static function dechunk(string $raw): string
    {
        $body = '';
        while (($eol = strpos($raw, "\r\n")) !== false) {
            $size = (int) hexdec(trim(explode(';', substr($raw, 0, $eol), 2)[0]));
            if ($size === 0) {
                break;
            }
            $body .= substr($raw, $eol + 2, $size);
            $raw = (string) substr($raw, $eol + 2 + $size + 2);
        }
        return $body;
    }
}
