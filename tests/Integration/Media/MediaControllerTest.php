<?php

declare(strict_types=1);

namespace ChatCms\Tests\Integration\Media;

use ChatCms\Auth\Http\Router;
use ChatCms\Media\MediaController;
use ChatCms\Media\MediaTier;
use ChatCms\Media\S3\Bucket;
use ChatCms\Media\S3\BucketResponder;
use ChatCms\Media\S3\Fetched;
use ChatCms\Media\S3\ObjectInfo;
use ChatCms\Media\S3\S3Store;
use ChatCms\Media\S3\StorageError;
use ChatCms\Tests\Support\FakeBucket;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/** /media/<id>/<name> answered from the bucket (S3 storage), against an in-memory bucket. */
final class MediaControllerTest extends TestCase
{
    private const JPG = '/media/m_000000000001/original.jpg';
    private const PDF = '/media/m_000000000001/report.pdf';
    private const CSP = "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox";

    private FakeBucket $bucket;
    private string $jpg;

    protected function setUp(): void
    {
        $this->bucket = new FakeBucket();
        $this->jpg = random_bytes(1000);
        $this->bucket->put('media/m_000000000001/original.jpg', $this->jpg, 'image/jpeg');
        $this->bucket->put('media/m_000000000001/report.pdf', '%PDF-1.4', 'application/pdf', 'attachment');
        $this->bucket->requests = 0;
    }

    private function get(string $path, array $headers = [], string $method = 'GET', bool $fromBucket = true): ResponseInterface
    {
        $router = new Router();
        (new MediaController(new S3Store($this->bucket), $fromBucket, new Psr17Factory()))->routes($router);
        return $router->dispatch(new ServerRequest($method, $path, $headers));
    }

    public function test_image_with_every_header(): void
    {
        $r = $this->get(self::JPG);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->jpg, (string) $r->getBody());
        self::assertSame('image/jpeg', $r->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame(self::CSP, $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame('public, max-age=31536000, immutable', $r->getHeaderLine('Cache-Control'));
        self::assertFalse($r->hasHeader('Content-Disposition'));
        self::assertSame('"' . md5($this->jpg) . '"', $r->getHeaderLine('ETag'));
        $modified = $this->bucket->objects['media/m_000000000001/original.jpg']['modified'];
        self::assertSame(gmdate('D, d M Y H:i:s', $modified) . ' GMT', $r->getHeaderLine('Last-Modified'));
        self::assertSame('bytes', $r->getHeaderLine('Accept-Ranges'));
        self::assertSame('1000', $r->getHeaderLine('Content-Length'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertSame(1, $this->bucket->requests);
    }

    public function test_pdf_is_an_attachment(): void
    {
        $r = $this->get(self::PDF);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('%PDF-1.4', (string) $r->getBody());
        self::assertSame('application/pdf', $r->getHeaderLine('Content-Type'));
        self::assertSame('attachment', $r->getHeaderLine('Content-Disposition'));
    }

    public function test_head_has_length_and_no_body(): void
    {
        $r = $this->get(self::JPG, [], 'HEAD');
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('1000', $r->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $r->getBody());
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
    }

    public function test_not_modified_costs_one_request_and_no_body(): void
    {
        $first = $this->get(self::JPG);
        $this->bucket->requests = 0;

        $r = $this->get(self::JPG, ['If-None-Match' => $first->getHeaderLine('ETag')]);
        self::assertSame(304, $r->getStatusCode());
        self::assertSame('', (string) $r->getBody());
        self::assertFalse($r->hasHeader('Content-Length'));
        self::assertSame($first->getHeaderLine('ETag'), $r->getHeaderLine('ETag'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertSame(1, $this->bucket->requests);

        $this->bucket->requests = 0;
        $r = $this->get(self::JPG, ['If-Modified-Since' => $first->getHeaderLine('Last-Modified')]);
        self::assertSame(304, $r->getStatusCode());
        self::assertSame('', (string) $r->getBody());
        self::assertSame(1, $this->bucket->requests);

        // A date that is not a strict HTTP-date is ignored, and so is If-Modified-Since next to If-None-Match.
        self::assertSame(200, $this->get(self::JPG, ['If-Modified-Since' => 'tomorrow'])->getStatusCode());
        self::assertSame(200, $this->get(self::JPG, ['If-None-Match' => '"other"', 'If-Modified-Since' => 'Fri, 01 Jan 2100 00:00:00 GMT'])->getStatusCode());
    }

    public function test_range(): void
    {
        $r = $this->get(self::JPG, ['Range' => 'bytes=10-19']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('bytes 10-19/1000', $r->getHeaderLine('Content-Range'));
        self::assertSame('10', $r->getHeaderLine('Content-Length'));
        self::assertSame(substr($this->jpg, 10, 10), (string) $r->getBody());

        $r = $this->get(self::JPG, ['Range' => 'bytes=-5']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame(substr($this->jpg, -5), (string) $r->getBody());

        $r = $this->get(self::JPG, ['Range' => 'bytes=990-']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame('bytes 990-999/1000', $r->getHeaderLine('Content-Range'));
    }

    public function test_unsatisfiable_range(): void
    {
        $r = $this->get(self::JPG, ['Range' => 'bytes=2000-']);
        self::assertSame(416, $r->getStatusCode());
        self::assertSame('bytes */1000', $r->getHeaderLine('Content-Range'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('0', $r->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $r->getBody());
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
    }

    public function test_malformed_and_multi_ranges_are_ignored(): void
    {
        foreach (['bytes=1-2,4-5', 'items=1-2', 'bytes=-', 'bytes=5-2'] as $range) {
            $r = $this->get(self::JPG, ['Range' => $range]);
            self::assertSame(200, $r->getStatusCode(), $range);
            self::assertSame($this->jpg, (string) $r->getBody(), $range);
            self::assertFalse($r->hasHeader('Content-Range'), $range);
        }
    }

    public function test_if_range_with_an_old_etag_sends_the_whole_file(): void
    {
        $r = $this->get(self::JPG, ['Range' => 'bytes=0-3', 'If-Range' => '"0123456789abcdef0123456789abcdef"']);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->jpg, (string) $r->getBody());
        self::assertSame('1000', $r->getHeaderLine('Content-Length'));
        self::assertFalse($r->hasHeader('Content-Range'));
        self::assertSame(2, $this->bucket->requests);
    }

    public function test_if_range_with_the_current_etag_sends_the_slice(): void
    {
        $r = $this->get(self::JPG, ['Range' => 'bytes=0-3', 'If-Range' => '"' . md5($this->jpg) . '"']);
        self::assertSame(206, $r->getStatusCode());
        self::assertSame(substr($this->jpg, 0, 4), (string) $r->getBody());
        self::assertSame(1, $this->bucket->requests);
    }

    public function test_if_range_with_a_date_sends_the_whole_file(): void
    {
        $modified = $this->bucket->objects['media/m_000000000001/original.jpg']['modified'];
        $r = $this->get(self::JPG, ['Range' => 'bytes=0-3', 'If-Range' => gmdate('D, d M Y H:i:s', $modified) . ' GMT']);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame($this->jpg, (string) $r->getBody());
        self::assertSame(1, $this->bucket->requests);
    }

    /** @return array<string, array{string}> */
    public static function badPaths(): array
    {
        return [
            'no id' => ['/media/x'],
            'no name' => ['/media/m_000000000001'],
            'empty name' => ['/media/m_000000000001/'],
            'deeper' => ['/media/m_000000000001/a/b'],
            'dot file' => ['/media/m_000000000001/.htaccess'],
            'encoded dot dot' => ['/media/m_000000000001/..%2f..%2fapp%2fconfig.php'],
            'dot dot' => ['/media/m_000000000001/..'],
            'upper case id' => ['/media/M_000000000001/a.jpg'],
            'encoded slash' => ['/media/m_000000000001/a%2Fb.jpg'],
            'staging' => ['/media/.staging/a.jpg'],
        ];
    }

    #[DataProvider('badPaths')]
    public function test_bad_paths_are_404_without_asking_s3(string $path): void
    {
        $r = $this->get($path);
        self::assertSame(404, $r->getStatusCode());
        self::assertStringStartsWith('text/plain', $r->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertSame(0, $this->bucket->requests);
    }

    public function test_missing_object_is_404(): void
    {
        $r = $this->get('/media/m_000000000001/missing.jpg');
        self::assertSame(404, $r->getStatusCode());
        self::assertSame('Not found', (string) $r->getBody());
        self::assertStringStartsWith('text/plain', $r->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertFalse($r->hasHeader('ETag'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
    }

    public function test_s3_down_is_502(): void
    {
        $this->bucket->failOn = static fn (string $method): ?StorageError => $method === 'get' ? new StorageError('AccessDenied', 'S3: AccessDenied for AKIASECRETKEYID') : null;
        $log = tempnam(sys_get_temp_dir(), 'chatcms-log');
        $before = ini_set('error_log', (string) $log);
        try {
            $r = $this->get(self::JPG);
        } finally {
            ini_set('error_log', $before === false ? '' : $before);
        }
        $logged = (string) file_get_contents((string) $log);
        unlink((string) $log);

        self::assertSame(502, $r->getStatusCode());
        self::assertSame('The media storage does not answer.', (string) $r->getBody());
        self::assertStringStartsWith('text/plain', $r->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertFalse($r->hasHeader('Content-Disposition'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertStringContainsString('S3: AccessDenied', $logged);
        self::assertStringNotContainsString('AKIA', $logged . (string) $r->getBody());
    }

    public function test_local_storage_is_404_with_the_route_header(): void
    {
        $r = $this->get(self::JPG, fromBucket: false);
        self::assertSame(404, $r->getStatusCode());
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertSame(0, $this->bucket->requests);

        $router = new Router();
        (new MediaController(null, true, new Psr17Factory()))->routes($router);
        self::assertSame(404, $router->dispatch(new ServerRequest('GET', self::JPG))->getStatusCode());
    }

    private function direct(string $path, string $method = 'GET'): ResponseInterface
    {
        $router = new Router();
        (new MediaController(new S3Store($this->bucket), true, new Psr17Factory(), 'https://cdn.example.com/site-a'))->routes($router);
        return $router->dispatch(new ServerRequest($method, $path));
    }

    public function test_direct_mode_redirects_to_the_public_address(): void
    {
        $r = $this->direct(self::JPG);
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('https://cdn.example.com/site-a' . self::JPG, $r->getHeaderLine('Location'));
        self::assertSame('public, max-age=3600', $r->getHeaderLine('Cache-Control'));
        self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'));
        self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $r->getHeaderLine('Content-Security-Policy'));
        self::assertSame(0, $this->bucket->requests);
    }

    public function test_head_is_redirected_too(): void
    {
        $r = $this->direct(self::PDF, 'HEAD');
        self::assertSame(302, $r->getStatusCode());
        self::assertSame('https://cdn.example.com/site-a' . self::PDF, $r->getHeaderLine('Location'));
        self::assertSame(0, $this->bucket->requests);
    }

    #[DataProvider('badPaths')]
    public function test_a_bad_path_is_still_a_404_in_direct_mode(string $path): void
    {
        $r = $this->direct($path);
        self::assertSame(404, $r->getStatusCode());
        self::assertFalse($r->hasHeader('Location'));
        self::assertSame('no-store', $r->getHeaderLine('Cache-Control'));
        self::assertSame(0, $this->bucket->requests);
    }

    public function test_server_mode_still_streams(): void
    {
        $r = $this->get(self::JPG);
        self::assertSame(200, $r->getStatusCode());
        self::assertFalse($r->hasHeader('Location'));
        self::assertSame($this->jpg, (string) $r->getBody());
    }

    public function test_post_is_405(): void
    {
        foreach (['POST', 'PUT', 'DELETE', 'OPTIONS'] as $method) {
            $r = $this->get(self::JPG, [], $method);
            self::assertSame(405, $r->getStatusCode(), $method);
            self::assertSame('GET, HEAD', $r->getHeaderLine('Allow'), $method);
            self::assertSame('media', $r->getHeaderLine('X-Chat-Cms-Route'), $method);
        }
        self::assertSame(0, $this->bucket->requests);
    }

    public function test_bucket_failing_mid_body_ends_the_stream(): void
    {
        // The status line and the length are out once the body streams: the answer is cut short and the code logged.
        $bucket = new class implements Bucket {
            public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void
            {
            }

            public function head(string $key): ?ObjectInfo
            {
                return null;
            }

            public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
            {
                $chunks = (static function (): \Generator {
                    yield 'first';
                    throw new StorageError('network');
                })();
                return new Fetched(200, 100, null, '"e"', 0, $chunks);
            }

            public function list(string $prefix): iterable
            {
                return [];
            }

            public function delete(array $keys): void
            {
            }

            public function name(): string
            {
                return 'stub';
            }

            public function copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string $disposition = null, ?string $ifMatch = null): void
            {
            }

            public function signedGet(string $key, int $ttl): string
            {
                return '';
            }

            public function signedPut(string $key, int $size, int $ttl): string
            {
                return '';
            }
        };
        $router = new Router();
        (new MediaController(new S3Store($bucket), true, new Psr17Factory()))->routes($router);
        $log = tempnam(sys_get_temp_dir(), 'chatcms-log');
        $before = ini_set('error_log', (string) $log);
        try {
            $r = $router->dispatch(new ServerRequest('GET', self::JPG));
            self::assertSame(200, $r->getStatusCode());
            self::assertSame('100', $r->getHeaderLine('Content-Length'));
            self::assertSame('first', (string) $r->getBody());
        } finally {
            ini_set('error_log', $before === false ? '' : $before);
        }
        $logged = (string) file_get_contents((string) $log);
        unlink((string) $log);
        self::assertStringContainsString('S3: network', $logged);
    }
    /** A bucket whose one object counts how often its body is read. */
    private static function countingBucket(int &$reads): Bucket
    {
        return new class ($reads) implements Bucket {
            public function __construct(public int &$reads)
            {
            }

            public function put(string $key, mixed $body, string $contentType, ?string $disposition = null, ?\Closure $onProgress = null): void
            {
            }

            public function head(string $key): ?ObjectInfo
            {
                return null;
            }

            public function get(string $key, ?string $range = null, ?string $ifNoneMatch = null, ?int $ifModifiedSince = null, ?string $ifMatch = null): Fetched
            {
                $chunks = (function (): \Generator {
                    $this->reads++;
                    yield str_repeat('x', 100);
                })();
                return new Fetched(200, 100, null, '"e"', 0, $chunks);
            }

            public function list(string $prefix): iterable
            {
                return [];
            }

            public function delete(array $keys): void
            {
            }

            public function name(): string
            {
                return 'stub';
            }

            public function copy(string $fromBucket, string $fromKey, string $key, int $size, string $contentType, ?string $disposition = null, ?string $ifMatch = null): void
            {
            }

            public function signedGet(string $key, int $ttl): string
            {
                return '';
            }

            public function signedPut(string $key, int $size, int $ttl): string
            {
                return '';
            }
        };
    }

    public function test_head_never_reads_the_body_from_the_bucket(): void
    {
        $reads = 0;
        $s3 = new S3Store(self::countingBucket($reads));
        $headers = (new Psr17Factory())->createResponse(200)->withHeader('Content-Type', 'image/jpeg');
        $r = (new BucketResponder(new Psr17Factory()))->respond(new ServerRequest('HEAD', self::JPG), $s3, MediaTier::Public, 'm_000000000001', 'original.jpg', $headers);
        self::assertSame(200, $r->getStatusCode());
        self::assertSame('100', $r->getHeaderLine('Content-Length'));
        self::assertSame('"e"', $r->getHeaderLine('ETag'));
        self::assertSame('', (string) $r->getBody());
        self::assertSame(0, $reads);

        // Through the route too, and a GET still reads it.
        $router = new Router();
        (new MediaController($s3, true, new Psr17Factory()))->routes($router);
        $head = $router->dispatch(new ServerRequest('HEAD', self::JPG));
        self::assertSame('100', $head->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $head->getBody());
        self::assertSame(0, $reads);
        self::assertSame(str_repeat('x', 100), (string) $router->dispatch(new ServerRequest('GET', self::JPG))->getBody());
        self::assertSame(1, $reads);
    }
}
