<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Auth\Http\Router;
use ChatCms\Config;
use ChatCms\Media\FileDownloadController;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\S3\S3Store;
use ChatCms\Tests\Support\FakeBucket;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class FileDownloadControllerTest extends TestCase
{
    private const URL = '/_files/m_0000000000aa/model.ifc';

    private TempSite $site;
    private string $bytes;
    private string $file;
    private FileDownloadController $c;

    protected function setUp(): void
    {
        $this->site = TempSite::create();
        $p = $this->site->paths;
        $this->bytes = random_bytes(1000);
        mkdir($p->files() . '/m_0000000000aa', 0775, true);
        $this->file = $p->files() . '/m_0000000000aa/model.ifc';
        file_put_contents($this->file, $this->bytes);
        file_put_contents($p->files() . '/m_0000000000aa/x.php', '<?php echo 1;');
        $this->c = new FileDownloadController($p, new Psr17Factory());
    }

    protected function tearDown(): void
    {
        $this->site->destroy();
    }

    private function router(): Router
    {
        $router = new Router();
        $this->c->routes($router);
        return $router;
    }

    private function get(string $path, array $headers = [], string $method = 'GET'): ResponseInterface
    {
        return $this->router()->dispatch(new ServerRequest($method, $path, $headers));
    }

    public function test_serves_with_every_header(): void
    {
        $r = $this->get(self::URL);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->bytes, (string) $r->getBody());
        self::assertSame('application/octet-stream', $r->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="model.ifc"', $r->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('public, max-age=31536000, immutable', $r->getHeaderLine('Cache-Control'));
        self::assertMatchesRegularExpression('/^"[0-9a-f]+-[0-9a-f]+"$/D', $r->getHeaderLine('ETag'));
        self::assertSame(gmdate('D, d M Y H:i:s', filemtime($this->file)) . ' GMT', $r->getHeaderLine('Last-Modified'));
        self::assertSame('1000', $r->getHeaderLine('Content-Length'));
        self::assertSame('bytes', $r->getHeaderLine('Accept-Ranges'));
        self::assertFalse($r->hasHeader('Set-Cookie'));
        self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));
    }

    public function test_head_has_no_body(): void
    {
        $r = $this->get(self::URL, [], 'HEAD');
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('1000', $r->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $r->getBody());
    }

    public function test_conditional_requests(): void
    {
        $first = $this->get(self::URL);
        $etag = $first->getHeaderLine('ETag');
        $r = $this->get(self::URL, ['If-None-Match' => $etag]);
        self::assertSame(304, $r->getStatusCode());
        self::assertSame('', (string) $r->getBody());
        self::assertSame($etag, $r->getHeaderLine('ETag'));
        self::assertSame(304, $this->get(self::URL, ['If-None-Match' => 'W/' . $etag . ', "other"'])->getStatusCode());
        self::assertSame(200, $this->get(self::URL, ['If-None-Match' => '"other"'])->getStatusCode());
        self::assertSame(304, $this->get(self::URL, ['If-Modified-Since' => $first->getHeaderLine('Last-Modified')])->getStatusCode());
    }

    /** @return array<string, array{string}> */
    public static function notAnHttpDate(): array
    {
        return [
            'tomorrow' => ['tomorrow'],
            'now' => ['now'],
            'iso' => ['2999-01-01T00:00:00Z'],
            'no zone' => ['Mon, 01 Jan 2999 00:00:00'],
            'garbage' => ['not a date'],
            // 1 Jan 2100 is a Friday: PHP would move a wrong day name to the next Monday and still parse it.
            'wrong day name' => ['Mon, 01 Jan 2100 00:00:00 GMT'],
        ];
    }

    #[DataProvider('notAnHttpDate')]
    public function test_if_modified_since_must_be_an_http_date(string $value): void
    {
        self::assertSame(200, $this->get(self::URL, ['If-Modified-Since' => $value])->getStatusCode());
    }

    public function test_if_modified_since_in_the_past_still_serves_a_newer_file(): void
    {
        self::assertSame(200, $this->get(self::URL, ['If-Modified-Since' => 'Mon, 01 Jan 2001 00:00:00 GMT'])->getStatusCode());
        self::assertSame(304, $this->get(self::URL, ['If-Modified-Since' => 'Fri, 01 Jan 2100 00:00:00 GMT'])->getStatusCode());
    }

    public function test_ranges(): void
    {
        $r = $this->get(self::URL, ['Range' => 'bytes=0-0']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('bytes 0-0/1000', $r->getHeaderLine('Content-Range'));
        self::assertSame('1', $r->getHeaderLine('Content-Length'));
        self::assertSame($this->bytes[0], (string) $r->getBody());

        $r = $this->get(self::URL, ['Range' => 'bytes=990-']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('bytes 990-999/1000', $r->getHeaderLine('Content-Range'));
        self::assertSame(substr($this->bytes, 990), (string) $r->getBody());

        $r = $this->get(self::URL, ['Range' => 'bytes=-5']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame(substr($this->bytes, -5), (string) $r->getBody());

        $r = $this->get(self::URL, ['Range' => 'bytes=2000-']);
        self::assertSame(416, $r->getStatusCode());
        self::assertSame('bytes */1000', $r->getHeaderLine('Content-Range'));

        $r = $this->get(self::URL, ['Range' => 'bytes=0-1,5-6']);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->bytes, (string) $r->getBody());
    }

    /** @return array<string, array{string}> */
    public static function notFound(): array
    {
        return [
            'missing file' => ['/_files/m_0000000000aa/missing.ifc'],
            'upper case id' => ['/_files/m_0000000000AA/model.ifc'],
            'bad id' => ['/_files/bad/model.ifc'],
            'dot dot segment' => ['/_files/m_0000000000aa/../model.ifc'],
            'encoded dot dot' => ['/_files/m_0000000000aa/%2e%2e'],
            'extra segment' => ['/_files/m_0000000000aa/model.ifc/extra'],
            'blocked extension on disk' => ['/_files/m_0000000000aa/x.php'],
            'no name' => ['/_files/m_0000000000aa/'],
            'staging' => ['/_files/.staging/model.ifc'],
        ];
    }

    #[DataProvider('notFound')]
    public function test_not_found_cases(string $path): void
    {
        $r = $this->get($path);
        self::assertSame(404, $r->getStatusCode());
        self::assertStringStartsWith('text/plain', $r->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));
    }

    public function test_private_file_with_a_catalogue_extension_is_still_served(): void
    {
        $dir = $this->site->paths->files() . '/m_0000000000bc';
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/a.pdf', '%PDF');
        $r = $this->get('/_files/m_0000000000bc/a.pdf');
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('%PDF', (string) $r->getBody());
    }

    public function test_public_media_is_not_served_here(): void
    {
        $dir = $this->site->paths->media() . '/m_0000000000bb';
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/a.pdf', '%PDF');
        self::assertSame(404, $this->get('/_files/m_0000000000bb/a.pdf')->getStatusCode());
    }

    public function test_symlink_out_of_the_folder_is_not_served(): void
    {
        $secret = $this->site->root() . '/secret.txt';
        file_put_contents($secret, 'secret');
        $dir = $this->site->paths->files() . '/m_0000000000cc';
        mkdir($dir, 0775, true);
        if (!@symlink($secret, $dir . '/link.txt')) {
            self::markTestSkipped('symlinks not available');
        }
        self::assertSame(404, $this->get('/_files/m_0000000000cc/link.txt')->getStatusCode());
    }

    public function test_streams_without_reading_whole_file(): void
    {
        $r = $this->c->serve(new ServerRequest('GET', self::URL));
        self::assertSame(realpath($this->file), $r->getBody()->getMetadata('uri'));
        $r = $this->c->serve(new ServerRequest('GET', self::URL, ['Range' => 'bytes=10-19']));
        self::assertSame(realpath($this->file), $r->getBody()->getMetadata('uri'));
        self::assertSame(substr($this->bytes, 10, 10), (string) $r->getBody());
    }

    public function test_other_methods_405_with_the_security_headers(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'PROPFIND', 'MKCOL'] as $method) {
            $r = $this->get(self::URL, [], $method);
            self::assertSame(405, $r->getStatusCode(), $method);
            self::assertSame('GET, HEAD', $r->getHeaderLine('Allow'), $method);
            self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'), $method);
            self::assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'), $method);
            self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'), $method);
        }
    }

    public function test_file_that_cannot_be_opened_is_the_routes_404(): void
    {
        chmod($this->file, 0000);
        try {
            if (is_readable($this->file)) {
                self::markTestSkipped('permissions are not enforced (running as root)');
            }
            $r = $this->get(self::URL);
            self::assertSame(404, $r->getStatusCode());
            self::assertSame('Not found', (string) $r->getBody());
            self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
            self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));
        } finally {
            chmod($this->file, 0644);
        }
    }

    public function test_served_whatever_the_config_says(): void
    {
        // With an empty media.download_extensions the route is registered the way public_html/index.php does it.
        $config = new Config('https://cms.example.com', false, 20, [], [], null, ['download_extensions' => []] + Config::MEDIA_DEFAULTS);
        self::assertTrue((new MediaLimits($config))->downloads()->isEmpty());

        $router = new Router();
        (new FileDownloadController($this->site->paths, new Psr17Factory()))->routes($router);
        $r = $router->dispatch(new ServerRequest('GET', self::URL));

        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->bytes, (string) $r->getBody());
    }

    private function withBucket(FakeBucket $bucket): Router
    {
        $router = new Router();
        (new FileDownloadController($this->site->paths, new Psr17Factory(), new S3Store($bucket)))->routes($router);
        return $router;
    }

    public function test_bucket_serves_a_download_missing_on_disk(): void
    {
        $bucket = new FakeBucket();
        $bucket->put('files/m_0000000000ab/model.ifc', 'ISO-10303-21;', 'application/octet-stream', 'attachment; filename="model.ifc"');
        $r = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', '/_files/m_0000000000ab/model.ifc'));

        self::assertSame(200, $r->getStatusCode());
        self::assertSame('ISO-10303-21;', (string) $r->getBody());
        self::assertSame('application/octet-stream', $r->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="model.ifc"', $r->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('public, max-age=31536000, immutable', $r->getHeaderLine('Cache-Control'));
        self::assertSame('"' . md5('ISO-10303-21;') . '"', $r->getHeaderLine('ETag'));
        self::assertNotSame('', $r->getHeaderLine('Last-Modified'));
        self::assertSame('13', $r->getHeaderLine('Content-Length'));
        self::assertSame('bytes', $r->getHeaderLine('Accept-Ranges'));
        self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));

        // The public tier is never served here, and a missing object is the route's own 404.
        $bucket->put('media/m_0000000000ab/a.pdf', '%PDF', 'application/pdf', 'attachment');
        $missing = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', '/_files/m_0000000000ab/a.pdf'));
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('Not found', (string) $missing->getBody());
        self::assertSame('no-store', $missing->getHeaderLine('Cache-Control'));
        self::assertSame('files', $missing->getHeaderLine('X-Chat-Cms-Route'));
    }

    private function signedRouter(FakeBucket $public, FakeBucket $private): Router
    {
        $router = new Router();
        (new FileDownloadController($this->site->paths, new Psr17Factory(), new S3Store($public, '', $private), true))->routes($router);
        return $router;
    }

    public function test_a_listed_download_redirects_to_a_signed_link(): void
    {
        $public = new FakeBucket('pub');
        $private = new FakeBucket('priv');
        $r = $this->signedRouter($public, $private)->dispatch(new ServerRequest('GET', '/_files/m_0000000000ab/model.ifc'));

        self::assertSame(302, $r->getStatusCode());
        self::assertSame('https://fake.invalid/priv/files/m_0000000000ab/model.ifc?method=GET&size=0&ttl=300', $r->getHeaderLine('Location'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertSame([['method' => 'GET', 'key' => 'files/m_0000000000ab/model.ifc', 'size' => 0, 'ttl' => 300]], $private->signed);
        self::assertSame([], $public->signed);
        self::assertSame(0, $public->requests + $private->requests);
    }

    public function test_head_is_redirected_too(): void
    {
        $private = new FakeBucket('priv');
        $r = $this->signedRouter(new FakeBucket('pub'), $private)->dispatch(new ServerRequest('HEAD', '/_files/m_0000000000ab/model.ifc'));
        self::assertSame(302, $r->getStatusCode());
        self::assertNotSame('', $r->getHeaderLine('Location'));
        self::assertSame(0, $private->requests);
    }

    public function test_a_local_file_still_wins_in_direct_mode(): void
    {
        $private = new FakeBucket('priv');
        $r = $this->signedRouter(new FakeBucket('pub'), $private)->dispatch(new ServerRequest('GET', self::URL));
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->bytes, (string) $r->getBody());
        self::assertSame([], $private->signed);
    }

    public function test_a_bad_name_is_404_in_direct_mode(): void
    {
        $private = new FakeBucket('priv');
        $r = $this->signedRouter(new FakeBucket('pub'), $private)->dispatch(new ServerRequest('GET', '/_files/m_0000000000ab/x.php'));
        self::assertSame(404, $r->getStatusCode());
        self::assertSame([], $private->signed);
    }

    public function test_server_mode_still_streams(): void
    {
        $bucket = new FakeBucket();
        $bucket->put('files/m_0000000000ab/model.ifc', 'ISO-10303-21;', 'application/octet-stream', 'attachment; filename="model.ifc"');
        $r = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', '/_files/m_0000000000ab/model.ifc'));
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('ISO-10303-21;', (string) $r->getBody());
        self::assertSame([], $bucket->signed);
    }

    public function test_local_file_wins_over_the_bucket(): void
    {
        $bucket = new FakeBucket();
        $r = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', self::URL));
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->bytes, (string) $r->getBody());
        self::assertSame(0, $bucket->requests);

        // A path that fails the name rule never reaches the bucket either.
        self::assertSame(404, $this->withBucket($bucket)->dispatch(new ServerRequest('GET', '/_files/m_0000000000ab/x.php'))->getStatusCode());
        self::assertSame(0, $bucket->requests);
    }

    public function test_range_and_304_from_the_bucket(): void
    {
        $bucket = new FakeBucket();
        $bucket->put('files/m_0000000000ab/model.ifc', 'ISO-10303-21;', 'application/octet-stream', 'attachment; filename="model.ifc"');
        $url = '/_files/m_0000000000ab/model.ifc';

        $r = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', $url, ['Range' => 'bytes=0-2']));
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('ISO', (string) $r->getBody());
        self::assertSame('bytes 0-2/13', $r->getHeaderLine('Content-Range'));
        self::assertSame('3', $r->getHeaderLine('Content-Length'));

        $r = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', $url, ['Range' => 'bytes=100-']));
        self::assertSame(416, $r->getStatusCode());
        self::assertSame('bytes */13', $r->getHeaderLine('Content-Range'));
        self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));

        $bucket->requests = 0;
        $r = $this->withBucket($bucket)->dispatch(new ServerRequest('GET', $url, ['If-None-Match' => '"' . md5('ISO-10303-21;') . '"']));
        self::assertSame(304, $r->getStatusCode());
        self::assertSame('', (string) $r->getBody());
        self::assertSame(1, $bucket->requests);
    }

    public function test_without_a_bucket_missing_is_404(): void
    {
        $r = $this->get('/_files/m_0000000000ab/model.ifc');
        self::assertSame(404, $r->getStatusCode());
        self::assertSame('Not found', (string) $r->getBody());
        self::assertSame('files', $r->getHeaderLine('X-Chat-Cms-Route'));
    }
}
