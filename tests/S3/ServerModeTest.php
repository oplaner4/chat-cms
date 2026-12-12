<?php

declare(strict_types=1);

namespace ChatCms\Tests\S3;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Router;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\FileDownloadController;
use ChatCms\Media\MediaController;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\UploadController;
use ChatCms\Media\UploadTickets;
use ChatCms\Ops\MediaPush;
use ChatCms\Paths;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\FixedClock;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A whole site against a real S3 server (see AsyncAwsBucketTest for the environment): uploads through the upload link,
 * a published page, the media and download routes, site_health, purge and cms media push. Every key goes under a
 * random `t-<hex>/` prefix, removed after each test.
 */
final class ServerModeTest extends TestCase
{
    private const array ALICE = ['provider' => 'github', 'uid' => '7', 'client' => 'test'];
    private const int PDF_BYTES = 30 * 1024 * 1024;

    private string $prefix = '';
    private TempSite $site;
    private Psr17Factory $f;

    protected function setUp(): void
    {
        if ((string) getenv('CHATCMS_S3_ENDPOINT') === '') {
            self::markTestSkipped('CHATCMS_S3_ENDPOINT is not set (run scripts/test-s3)');
        }
        $this->prefix = 't-' . bin2hex(random_bytes(6)) . '/';
        $this->site = TempSite::create();
        $this->f = new Psr17Factory();
    }

    protected function tearDown(): void
    {
        if ($this->prefix === '') {
            return;
        }
        try {
            $bucket = new AsyncAwsBucket(AsyncAwsBucketTest::config());
            $keys = [];
            foreach ($bucket->list($this->prefix) as $info) {
                $keys[] = $info->key;
            }
            $bucket->delete($keys);
        } finally {
            $this->site->destroy();
        }
    }

    private function storage(string $driver, ?string $secret = null): StorageConfig
    {
        $c = AsyncAwsBucketTest::config();
        return new StorageConfig($driver, $c->endpoint, $c->region, $c->bucket, $c->accessKey, $secret ?? $c->secretKey, prefix: $this->prefix, pathStyle: $c->pathStyle);
    }

    /** @param list<string> $downloads */
    private function config(string $driver, array $downloads = [], ?string $secret = null): Config
    {
        return new Config('https://example.com', false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, ['max_bytes' => 50_000_000, 'download_extensions' => $downloads] + Config::MEDIA_DEFAULTS, storage: $this->storage($driver, $secret));
    }

    /** POSTs $body through an upload link (as the upload page's script does) and returns the media id. */
    private function upload(App $app, Config $config, string|StreamInterface $body, string $fileName): string
    {
        $clock = new FixedClock('2026-12-03T10:00:00Z');
        $tickets = new UploadTickets(new AuthStore($this->site->paths, $clock), $clock);
        $limits = new MediaLimits($config, static fn (string $n): string => '-1', static fn (): array => ['webp' => true]);
        $html = new Html(new Paths(dirname(__DIR__, 2) . '/app', '/nonexistent', '/nonexistent'));
        $c = new UploadController($tickets, new ActorResolver($config, $app->users), $app->media, $limits, $html);
        $issued = $tickets->issue(self::ALICE, 'A file', 'test');
        $body = is_string($body) ? $this->f->createStream($body) : $body;
        $req = $this->f->createServerRequest('POST', 'https://example.com/upload?t=' . $issued['url_token'])
            ->withQueryParams(['t' => $issued['url_token']])
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('X-File-Name', rawurlencode($fileName))
            ->withHeader('Content-Length', (string) $body->getSize())
            ->withBody($body);
        $r = $c->receive($req);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        $data = json_decode((string) $r->getBody(), true);
        self::assertIsArray($data);
        self::assertIsString($data['media_id']);
        return $data['media_id'];
    }

    /** The router as public_html/index.php builds it for the media and download routes. */
    private function get(App $app, string $path, array $headers = []): ResponseInterface
    {
        $fromBucket = $app->config->storage?->isS3() ?? false;
        $router = new Router();
        (new FileDownloadController($app->paths, $this->f, $fromBucket ? $app->s3 : null))->routes($router);
        (new MediaController($app->s3, $fromBucket, $this->f))->routes($router);
        return $router->dispatch(new ServerRequest('GET', $path, $headers));
    }

    private function s3Bucket(App $app): string
    {
        $storage = $app->storageChecks();
        self::assertNotNull($storage);
        foreach ($storage->run() as $r) {
            if ($r->id === 's3_bucket') {
                return "$r->status: $r->message";
            }
        }
        self::fail('no s3_bucket check');
    }

    /** @return list<string> the keys under this test's prefix, without it */
    private function keys(App $app): array
    {
        self::assertNotNull($app->s3);
        $keys = array_keys($app->s3->sizes());
        sort($keys);
        return $keys;
    }

    public function test_upload_render_fetch_purge(): void
    {
        $config = $this->config('s3');
        $app = $this->site->boot($config, null);

        $jpeg = ImageFixtures::jpeg(1200, 800);
        $image = $this->upload($app, $config, $jpeg, 'cat.jpg');

        // A 30 MB PDF: a real header, then zeros (sparse on disk), streamed from its file.
        $pdfPath = $this->site->root() . '/big.pdf';
        file_put_contents($pdfPath, ImageFixtures::pdf());
        $fh = fopen($pdfPath, 'r+b');
        self::assertIsResource($fh);
        ftruncate($fh, self::PDF_BYTES);
        fclose($fh);
        $pdf = $this->upload($app, $config, $this->f->createStreamFromFile($pdfPath, 'rb'), 'report.pdf');

        self::assertContains("media/$image/original.jpg", $this->keys($app));
        self::assertSame(self::PDF_BYTES, $app->s3?->sizes()["media/$pdf/report.pdf"] ?? null);
        self::assertDirectoryDoesNotExist($this->site->paths->media() . "/$image");

        $v = $app->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [['type' => 'hero', 'title' => 'Hi', 'image' => $image]]], null);
        $release = $app->releases->publish(Actors::publisher(), 'one', $app->manifests->draft()->revision);
        $html = (string) file_get_contents($this->site->paths->rendered($release->id) . '/index.html');
        $url = "/media/$image/original.jpg";
        self::assertStringContainsString("src=\"$url\"", $html);

        $r = $this->get($app, $url);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('image/jpeg', $r->getHeaderLine('Content-Type'));
        $stored = (string) $r->getBody();
        self::assertSame((string) strlen($stored), $r->getHeaderLine('Content-Length'));
        self::assertSame($app->s3?->sizes()["media/$image/original.jpg"] ?? null, strlen($stored));
        self::assertStringStartsWith("\xFF\xD8", $stored);
        $etag = $r->getHeaderLine('ETag');
        self::assertNotSame('', $etag);

        $r = $this->get($app, $url, ['Range' => 'bytes=10-19']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('bytes 10-19/' . strlen($stored), $r->getHeaderLine('Content-Range'));
        self::assertSame(substr($stored, 10, 10), (string) $r->getBody());

        $r = $this->get($app, $url, ['If-None-Match' => $etag]);
        self::assertSame(304, $r->getStatusCode());
        self::assertSame('', (string) $r->getBody());

        $r = $this->get($app, "/media/$pdf/report.pdf", ['Range' => 'bytes=0-7']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('%PDF-1.4', (string) $r->getBody());
        self::assertSame('bytes 0-7/' . self::PDF_BYTES, $r->getHeaderLine('Content-Range'));
        self::assertSame('attachment', $r->getHeaderLine('Content-Disposition'));

        self::assertSame('ok: The bucket can be written, read and deleted from', $this->s3Bucket($app));

        $app->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [['type' => 'hero', 'title' => 'Hi']]], $v);
        self::assertTrue($app->media->purge(Actors::publisher(), $image, true)['purged']);
        self::assertSame([], array_filter($this->keys($app), static fn (string $k): bool => str_contains($k, $image)));
        self::assertSame(["media/$pdf/report.pdf"], $this->keys($app));
        self::assertSame(404, $this->get($app, $url)->getStatusCode());
    }

    public function test_listed_download(): void
    {
        $config = $this->config('s3', ['ifc']);
        $app = $this->site->boot($config, null);
        $ifc = "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n";
        $id = $this->upload($app, $config, $ifc, 'model.ifc');
        self::assertSame(["files/$id/model.ifc"], $this->keys($app));
        self::assertDirectoryDoesNotExist($this->site->paths->files() . "/$id");

        $r = $this->get($app, "/_files/$id/model.ifc");
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($ifc, (string) $r->getBody());
        self::assertSame('attachment; filename="model.ifc"', $r->getHeaderLine('Content-Disposition'));
        self::assertSame('application/octet-stream', $r->getHeaderLine('Content-Type'));
        // Not a public file: the media route does not serve it.
        self::assertSame(404, $this->get($app, "/media/$id/model.ifc")->getStatusCode());
    }

    public function test_push_then_switch(): void
    {
        $local = $this->config('local', ['ifc']);
        $app = $this->site->boot($local, null);
        $ids = [
            $app->media->add(Actors::editor(), ImageFixtures::jpeg(1200, 800), 'A cat')->id,
            $app->media->add(Actors::editor(), ImageFixtures::png(40, 20), 'A dot')->id,
            $app->media->add(Actors::editor(), ImageFixtures::pdf(), '', fileName: 'report.pdf')->id,
            $app->media->add(Actors::editor(), "ISO-10303-21;\nEND-ISO-10303-21;\n", '', fileName: 'model.ifc')->id,
        ];
        self::assertSame([], $this->keys($app), 'driver local puts nothing into the bucket');
        $files = [];
        foreach (MediaPush::localFiles($this->site->paths) as $key => $path) {
            $files[$key] = (string) file_get_contents($path);
        }
        self::assertGreaterThan(count($ids), count($files), 'the variants too');

        $result = $app->mediaPush()->push();
        self::assertSame(['uploaded' => count($files), 'skipped' => 0, 'failed' => []], $result);
        self::assertSame(['uploaded' => 0, 'skipped' => count($files), 'failed' => []], $app->mediaPush()->push());

        $app = $this->site->boot($this->config('s3', ['ifc']), null);
        self::assertSame(['removed' => count($files), 'kept' => 0, 'folders' => count($ids)], $app->mediaPush()->removeLocal());
        self::assertSame([], iterator_to_array(MediaPush::localFiles($this->site->paths)));

        foreach ($files as $key => $bytes) {
            [$tier, $id, $name] = explode('/', $key);
            $r = $this->get($app, ($tier === 'files' ? '/_files' : '/media') . "/$id/$name");
            self::assertSame(200, $r->getStatusCode(), $key);
            self::assertSame($bytes, (string) $r->getBody(), $key);
        }
    }

    public function test_wrong_secret_is_reported_without_the_secret(): void
    {
        $wrong = bin2hex(random_bytes(20));
        $app = $this->site->boot($this->config('s3', [], $wrong), null);
        $message = $this->s3Bucket($app);
        // Checked first, and as a bare boolean: a failing assertion would print the key it looked for.
        $c = AsyncAwsBucketTest::config();
        foreach (['the wrong secret' => $wrong, 'the secret' => $c->secretKey, 'the access key' => $c->accessKey] as $what => $key) {
            self::assertFalse(str_contains($message, $key), "the message names $what");
        }
        self::assertSame('fail: The bucket cannot be used (SignatureDoesNotMatch): the access key or the secret key is wrong', $message);
    }
}
