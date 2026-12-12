<?php

declare(strict_types=1);

namespace ChatCms\Tests\S3;

use ChatCms\App;
use ChatCms\Auth\AuthStore;
use ChatCms\Auth\Http\Html;
use ChatCms\Auth\Http\Router;
use ChatCms\Config;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Media\DirectUploadController;
use ChatCms\Media\FileDownloadController;
use ChatCms\Media\MediaController;
use ChatCms\Media\MediaLimits;
use ChatCms\Media\S3\AsyncAwsBucket;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\StorageConfig;
use ChatCms\Media\UploadAnswers;
use ChatCms\Media\UploadTickets;
use ChatCms\Ops\Health\CheckResult;
use ChatCms\Ops\Health\HttpProbes;
use ChatCms\Paths;
use ChatCms\Tests\Support\Actors;
use ChatCms\Tests\Support\ImageFixtures;
use ChatCms\Tests\Support\TempSite;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * A whole site in `direct` mode against a real S3 server (see AsyncAwsBucketTest for the environment): the three steps
 * of an upload (the PUT is real HTTP with PHP's curl), a published page, the media and download redirects, site_health
 * and purge. The public address is the bucket's own (path-style) address plus the test prefix; the listed downloads
 * and `incoming/` are in CHATCMS_S3_PRIVATE_BUCKET when it is set. Tests that need the public-read policy on media/*
 * (CHATCMS_S3_PUBLIC_MEDIA) or the CORS rule for https://site.example (CHATCMS_S3_CORS), which scripts/test-s3 sets
 * when RustFS takes them, skip without them. Every key goes under a random `t-<hex>/` prefix, removed after each test.
 */
final class DirectModeTest extends TestCase
{
    private const array ALICE = ['provider' => 'github', 'uid' => '7', 'client' => 'test'];
    private const int PDF_BYTES = 30 * 1024 * 1024;
    private const string ORIGIN = 'https://site.example';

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
            foreach ([$this->publicBucket(), $this->privateBucket()] as $bucket) {
                $bucket->delete(array_keys($this->listed($bucket, '')));
            }
        } finally {
            $this->site->destroy();
        }
    }

    private static function needs(string $flag, string $what): void
    {
        if (getenv($flag) !== '1') {
            self::markTestSkipped("$flag is not set: the S3 server refused $what (or the suite runs against another service)");
        }
    }

    private function storage(): StorageConfig
    {
        $c = AsyncAwsBucketTest::config();
        $private = (string) getenv('CHATCMS_S3_PRIVATE_BUCKET');
        return new StorageConfig(
            's3', $c->endpoint, $c->region, $c->bucket, $c->accessKey, $c->secretKey,
            publicUrl: $c->objectUrl($c->bucket, rtrim($this->prefix, '/')),
            prefix: $this->prefix,
            pathStyle: $c->pathStyle,
            access: 'direct',
            privateBucket: $private === '' ? null : $private,
        );
    }

    private function config(string $baseUrl = self::ORIGIN): Config
    {
        return new Config($baseUrl, false, 20, [
            ['provider' => 'github', 'id' => 7, 'name' => 'alice', 'role' => 'editor'],
        ], [], null, ['max_bytes' => 50_000_000, 'download_extensions' => ['ifc']] + Config::MEDIA_DEFAULTS, storage: $this->storage());
    }

    private function boot(string $baseUrl = self::ORIGIN): App
    {
        $app = $this->site->boot($this->config($baseUrl), null);
        self::assertNotNull($app->directStore());
        return $app;
    }

    private function publicBucket(): Bucket
    {
        return new AsyncAwsBucket(AsyncAwsBucketTest::config());
    }

    /** The bucket of the listed downloads and of `incoming/`: the private one when there is one. */
    private function privateBucket(): Bucket
    {
        $s = $this->storage();
        return new AsyncAwsBucket(AsyncAwsBucketTest::config(), bucket: $s->incomingBucket());
    }

    /** @return array<string, int> key => size under `<prefix><$under>`, keys with the prefix */
    private function listed(Bucket $bucket, string $under): array
    {
        $out = [];
        foreach ($bucket->list($this->prefix . $under) as $info) {
            $out[$info->key] = $info->size;
        }
        ksort($out);
        return $out;
    }

    private function tickets(App $app): UploadTickets
    {
        return new UploadTickets(new AuthStore($this->site->paths, $app->clock), $app->clock);
    }

    /** The routes public_html/index.php gives a direct-mode site: the two upload steps, media and downloads. */
    private function router(App $app): Router
    {
        $config = $app->config;
        $direct = function () use ($app, $config): DirectUploadController {
            $t = $this->tickets($app);
            $html = new Html(new Paths(dirname(__DIR__, 2) . '/app', '/nonexistent', '/nonexistent'));
            return new DirectUploadController($t, new ActorResolver($config, $app->users), $app->media, new MediaLimits($config),
                $app->directStore(), new UploadAnswers($t, $html), $app->clock);
        };
        $router = new Router();
        $router->add('POST', '/upload/direct', static fn ($r) => $direct()->request($r));
        $router->add('POST', '/upload/complete', static fn ($r) => $direct()->complete($r));
        (new FileDownloadController($app->paths, $this->f, $app->s3, true))->routes($router);
        (new MediaController($app->s3, true, $this->f, $config->mediaBase()))->routes($router);
        return $router;
    }

    /**
     * @param array<string, string> $headers
     * @return array{ResponseInterface, array<string, mixed>} the answer and its JSON body
     */
    private function post(App $app, string $path, string $ticket, array $headers = []): array
    {
        $req = new ServerRequest('POST', self::ORIGIN . "$path?t=$ticket", $headers);
        $r = $this->router($app)->dispatch($req->withQueryParams(['t' => $ticket]));
        $body = json_decode((string) $r->getBody(), true);
        self::assertIsArray($body, (string) $r->getBody());
        return [$r, $body];
    }

    /** Step 1: a new upload link and its signed PUT for `$size` bytes; returns [ticket, put_url]. */
    private function requestPut(App $app, int $size, string $fileName): array
    {
        $ticket = $this->tickets($app)->issue(self::ALICE, 'A file', 'test')['url_token'];
        [$r, $body] = $this->post($app, '/upload/direct', $ticket, ['X-File-Size' => (string) $size, 'X-File-Name' => rawurlencode($fileName)]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getBody());
        self::assertSame(['Content-Type' => 'application/octet-stream'], $body['headers']);
        self::assertIsString($body['put_url']);
        return [$ticket, $body['put_url']];
    }

    /** Step 2: the PUT, as the upload page sends it, streamed from `$path`; returns the status. */
    private static function put(string $url, string $path): int
    {
        $fh = fopen($path, 'rb');
        self::assertIsResource($fh);
        $ch = curl_init($url);
        self::assertNotFalse($ch);
        curl_setopt_array($ch, [
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $fh,
            CURLOPT_INFILESIZE => (int) filesize($path),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Expect:'],
        ]);
        $ok = curl_exec($ch);
        fclose($fh);
        self::assertIsString($ok, curl_error($ch));
        return curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    }

    private function file(string $bytes): string
    {
        $path = $this->site->root() . '/up-' . bin2hex(random_bytes(4));
        file_put_contents($path, $bytes);
        return $path;
    }

    /** The three steps for the file at `$path`; returns the media id. */
    private function upload(App $app, string $path, string $fileName): string
    {
        [$ticket, $url] = $this->requestPut($app, (int) filesize($path), $fileName);
        self::assertSame(200, self::put($url, $path));
        [$r, $body] = $this->post($app, '/upload/complete', $ticket);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        self::assertIsString($body['media_id']);
        return $body['media_id'];
    }

    /**
     * One GET with PHP's curl, no redirects followed.
     *
     * @param list<string> $headers
     * @return array{int, array<string, string>, string} the status, the headers (lower-case names), the body
     */
    private static function fetch(string $url, array $headers = []): array
    {
        $answer = [];
        $ch = curl_init($url);
        self::assertNotFalse($ch);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$answer): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $answer[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        $out = curl_exec($ch);
        self::assertIsString($out, curl_error($ch));
        return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $answer, $out];
    }

    /**
     * The site_health checks of the bucket, from App's closures: the site itself (base_url) is not served here, so
     * only its reachability is answered in-process; every bucket address is fetched with HttpProbes' own curl.
     *
     * @return array<string, CheckResult>
     */
    private function health(App $app): array
    {
        $curl = (new \ReflectionMethod(HttpProbes::class, 'curl'))->getClosure();
        $base = rtrim($app->config->baseUrl, '/');
        $http = static function (string $method, string $url, array $headers) use ($curl, $base): array {
            if ($url === "$base/.well-known/oauth-protected-resource") {
                return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['resource' => "$base/mcp"])];
            }
            if (str_starts_with($url, "$base/")) {
                return ['status' => 404, 'headers' => [], 'body' => ''];
            }
            return $curl($method, $url, $headers);
        };
        $probes = new HttpProbes($app->config, $http, null, null, null, $app->publicMediaProbe(), $app->incomingProbe(), $app->listedDownloadProbe());
        $out = [];
        foreach ($probes->run() as $r) {
            $out[$r->id] = $r;
        }
        return $out;
    }

    public function test_three_steps_for_an_image_a_pdf_and_a_listed_download(): void
    {
        $app = $this->boot();
        $public = $this->publicBucket();

        $image = $this->upload($app, $this->file(ImageFixtures::jpeg(1200, 800)), 'cat.jpg');
        $variants = array_keys($this->listed($public, "media/$image/"));
        self::assertContains($this->prefix . "media/$image/original.jpg", $variants);
        self::assertGreaterThan(1, count($variants), 'the variants too');

        // A 30 MB PDF: a real header, then zeros (sparse on disk); `complete` copies it inside S3, never reads it whole.
        $pdfPath = $this->site->root() . '/big.pdf';
        file_put_contents($pdfPath, ImageFixtures::pdf());
        $fh = fopen($pdfPath, 'r+b');
        self::assertIsResource($fh);
        ftruncate($fh, self::PDF_BYTES);
        fclose($fh);
        [$ticket, $url] = $this->requestPut($app, self::PDF_BYTES, 'report.pdf');
        self::assertSame(200, self::put($url, $pdfPath));
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        [$r, $body] = $this->post($app, '/upload/complete', $ticket);
        $raised = memory_get_peak_usage() - $before;
        self::assertSame(201, $r->getStatusCode(), (string) $r->getBody());
        self::assertLessThan(16 * 1024 * 1024, $raised, "complete raised the peak memory by $raised bytes");
        $pdf = $body['media_id'];
        self::assertIsString($pdf);
        $pdfKey = $this->prefix . "media/$pdf/report.pdf";
        self::assertSame([$pdfKey => self::PDF_BYTES], $this->listed($public, "media/$pdf/"));
        [$status, $headers, $head] = self::fetch($public->signedGet($pdfKey, 300), ['Range: bytes=0-7']);
        self::assertSame([206, 'application/pdf', 'attachment', '%PDF-1.4'], [$status, $headers['content-type'] ?? null, $headers['content-disposition'] ?? null, $head]);

        $ifc = "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n";
        $download = $this->upload($app, $this->file($ifc), 'model.ifc');
        self::assertSame([$this->prefix . "files/$download/model.ifc" => strlen($ifc)], $this->listed($this->privateBucket(), 'files/'));
        self::assertSame([], $this->listed($public, "media/$download/"));

        foreach ([$public, $this->privateBucket()] as $bucket) {
            self::assertSame([], $this->listed($bucket, 'incoming/'), 'incoming/ is empty afterwards');
        }
        self::assertDirectoryDoesNotExist($this->site->paths->media() . "/$image");

        $app->draft->save(Actors::editor(), 'page', 'home', ['slug' => '', 'title' => 'Home', 'description' => 'D', 'blocks' => [['type' => 'hero', 'title' => 'Hi', 'image' => $image]]], null);
        $release = $app->releases->publish(Actors::publisher(), 'one', $app->manifests->draft()->revision);
        $html = (string) file_get_contents($this->site->paths->rendered($release->id) . '/index.html');
        self::assertStringContainsString('src="' . $app->config->mediaBase() . "/media/$image/", $html);
    }

    public function test_a_put_of_another_size_is_refused_by_the_bucket(): void
    {
        $app = $this->boot();
        [$ticket, $url] = $this->requestPut($app, 1000, 'a.pdf');

        self::assertSame(403, self::put($url, $this->file(str_repeat('x', 1001))));

        [$r, $body] = $this->post($app, '/upload/complete', $ticket);
        self::assertSame(422, $r->getStatusCode(), (string) $r->getBody());
        self::assertSame('not_uploaded', $body['reason']);
        self::assertSame([], $this->listed($this->privateBucket(), ''));
    }

    public function test_public_media_are_readable_at_the_public_address(): void
    {
        self::needs('CHATCMS_S3_PUBLIC_MEDIA', 'the bucket policy making media/* publicly readable');
        $app = $this->boot();
        $base = $app->config->mediaBase();
        $image = $this->upload($app, $this->file(ImageFixtures::jpeg(1200, 800)), 'cat.jpg');
        $download = $this->upload($app, $this->file("ISO-10303-21;\nEND-ISO-10303-21;\n"), 'model.ifc');

        [$status, $headers] = self::fetch("$base/media/$image/original.jpg");
        self::assertSame([200, 'image/jpeg'], [$status, $headers['content-type'] ?? null]);

        // An upload not checked yet, both at the public address and at its own (unsigned) address.
        [, $url] = $this->requestPut($app, 4, 'a.pdf');
        self::assertSame(200, self::put($url, $this->file('%PDF')));
        $incoming = (string) strtok($url, '?');
        $path = substr($incoming, (int) strpos($incoming, '/incoming/') + 1);
        foreach (["$base/$path", $incoming, "$base/files/$download/model.ifc", $this->storage()->objectUrl($this->storage()->incomingBucket(), $this->prefix . "files/$download/model.ifc")] as $u) {
            self::assertContains(self::fetch($u)[0], [403, 404], $u);
        }

        $health = $this->health($app);
        self::assertSame(['ok', 'Public media are served from the public media address'], [$health['s3_public']->status, $health['s3_public']->message]);
        // With a private bucket the check trusts it (a probe there, fetched at public_url, would prove nothing).
        $private = $this->storage()->privateBucket === null
            ? 'Uploads not checked yet and listed downloads are not publicly readable'
            : 'Uploads not checked yet and listed downloads are kept in the private bucket, not at public_url.';
        self::assertSame(['ok', $private], [$health['s3_private']->status, $health['s3_private']->message]);
    }

    public function test_a_download_goes_through_a_signed_link(): void
    {
        $app = $this->boot();
        $ifc = "ISO-10303-21;\nHEADER;\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n";
        $id = $this->upload($app, $this->file($ifc), 'model.ifc');

        $r = $this->router($app)->dispatch(new ServerRequest('GET', "/_files/$id/model.ifc"));
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        [$status, $headers, $body] = self::fetch($r->getHeaderLine('Location'));
        self::assertSame(200, $status);
        self::assertTrue($body === $ifc, 'the download differs');
        self::assertSame('attachment; filename="model.ifc"', $headers['content-disposition'] ?? null);
        self::assertSame('application/octet-stream', $headers['content-type'] ?? null);
    }

    public function test_media_route_redirects(): void
    {
        $app = $this->boot();
        $image = $this->upload($app, $this->file(ImageFixtures::png(40, 20)), 'dot.png');
        $router = $this->router($app);

        $r = $router->dispatch(new ServerRequest('GET', "/media/$image/original.png"));
        self::assertSame(302, $r->getStatusCode());
        self::assertSame($app->config->mediaBase() . "/media/$image/original.png", $r->getHeaderLine('Location'));
        self::assertSame('public, max-age=3600', $r->getHeaderLine('Cache-Control'));
        // The redirect points at the stored object.
        self::assertArrayHasKey($this->prefix . "media/$image/original.png", $this->listed($this->publicBucket(), "media/$image/"));
        self::assertSame(404, $router->dispatch(new ServerRequest('GET', "/media/$image/../x"))->getStatusCode());
    }

    public function test_cors_check(): void
    {
        self::needs('CHATCMS_S3_CORS', 'the CORS rule allowing PUT from https://site.example');

        $ok = $this->health($this->boot())['s3_cors'];
        self::assertSame('ok', $ok->status, $ok->message);

        $other = $this->health($this->boot('https://other.example'))['s3_cors'];
        self::assertSame('fail', $other->status, $other->message);
        self::assertStringContainsString('https://other.example', $other->message);
    }

    public function test_purge_removes_the_objects_from_both_buckets(): void
    {
        $app = $this->boot();
        $image = $this->upload($app, $this->file(ImageFixtures::jpeg(1200, 800)), 'cat.jpg');
        $download = $this->upload($app, $this->file("ISO-10303-21;\nEND-ISO-10303-21;\n"), 'model.ifc');
        self::assertNotSame([], $this->listed($this->publicBucket(), "media/$image/"));
        self::assertNotSame([], $this->listed($this->privateBucket(), "files/$download/"));

        self::assertTrue($app->media->purge(Actors::publisher(), $image, true)['purged']);
        self::assertTrue($app->media->purge(Actors::publisher(), $download, true)['purged']);

        self::assertSame([], $this->listed($this->publicBucket(), ''));
        self::assertSame([], $this->listed($this->privateBucket(), ''));
    }

    public function test_a_duplicate_upload_is_answered_with_the_first_id(): void
    {
        $app = $this->boot();
        $png = $this->file(ImageFixtures::png(40, 20));
        $first = $this->upload($app, $png, 'dot.png');

        self::assertSame($first, $this->upload($app, $png, 'again.png'));

        self::assertSame([$first], array_values(array_unique(array_map(
            static fn (string $k): string => explode('/', $k)[2],
            array_keys($this->listed($this->publicBucket(), 'media/')),
        ))));
        self::assertSame([], $this->listed($this->privateBucket(), 'incoming/'));
    }
}
