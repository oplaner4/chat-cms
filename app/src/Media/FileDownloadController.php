<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\Http\Router;
use ChatCms\Ids;
use ChatCms\Media\S3\BucketResponder;
use ChatCms\Media\S3\S3Store;
use ChatCms\Paths;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /_files/<id>/<name> — a listed download stored in data/files/<id>/<name>. The file is never run or shown:
 * every response carries its own security headers (the web server adds none here). The route does not look at
 * the config: files stay served after their extension is removed from media.download_extensions.
 * Anything but exactly <media id>/<stored name> that is a regular file inside data/files/<id>/ is a 404, unless
 * `$s3` is given (S3 storage): then a name the path check accepts that is not on this disk is answered from the
 * bucket's private tier, with the same headers. A local file still wins (a site whose media are being moved).
 */
final class FileDownloadController
{
    /** On every response of this controller; the site_health probe tells this route from a web-server answer. */
    public const string ROUTE_HEADER = 'X-Chat-Cms-Route';

    /** @param bool $signed direct mode: a download not on this disk is redirected to a signed link instead of streamed */
    public function __construct(
        private readonly Paths $p,
        private readonly Psr17Factory $http,
        private readonly ?S3Store $s3 = null,
        private readonly bool $signed = false,
    ) {
    }

    /**
     * Registers /_files/*: GET only; HEAD is answered by the Router's fallback to GET (Content-Length kept, body
     * dropped, so the file is never emitted), every other method (registered or not) is a 405 with Allow: GET, HEAD.
     */
    public function routes(Router $router): void
    {
        $router->add('GET', '/_files/*', $this->serve(...));
        $router->add('*', '/_files/*', fn (): ResponseInterface => $this->secured($this->http->createResponse(405))->withHeader('Allow', 'GET, HEAD'));
    }

    public function serve(ServerRequestInterface $r): ResponseInterface
    {
        $stored = self::storedName($r->getUri()->getPath());
        if ($stored === null) {
            return $this->notFound();
        }
        $file = $this->locate(...$stored);
        if ($file === null) {
            return $this->s3 === null ? $this->notFound() : $this->fromBucket($r, $this->s3, ...$stored);
        }
        // The file can be purged between locate() and here: that is a 404, not a warning.
        $size = @filesize($file);
        $mtime = @filemtime($file);
        if ($size === false || $mtime === false) {
            return $this->notFound();
        }
        $etag = '"' . dechex($size) . '-' . dechex($mtime) . '"';
        $modified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        $response = $this->headersFor(basename($file))
            ->withHeader('ETag', $etag)
            ->withHeader('Last-Modified', $modified)
            ->withHeader('Accept-Ranges', 'bytes');

        if ($this->notModified($r, $etag, $mtime)) {
            return $response->withStatus(304);
        }

        $start = 0;
        $length = $size;
        $range = $this->range($r, $etag, $modified, $size);
        if ($range === false) {
            return $response->withStatus(416)->withHeader('Cache-Control', 'no-store')->withHeader('Content-Range', "bytes */$size")->withHeader('Content-Length', '0');
        }
        if ($range !== null) {
            [$start, $end] = $range;
            $length = $end - $start + 1;
            $response = $response->withStatus(206)->withHeader('Content-Range', "bytes $start-$end/$size");
        }
        $response = $response->withHeader('Content-Length', (string) $length);

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return $this->notFound();   // gone, or unreadable, since locate()
        }
        $body = $range === null ? $this->http->createStreamFromResource($handle) : new RangeStream($handle, $start, $length);
        return $response->withBody($body);
    }

    private function fromBucket(ServerRequestInterface $r, S3Store $s3, string $id, string $name): ResponseInterface
    {
        if ($this->signed) {
            // No HEAD first: a missing object is S3's own 404 at the link.
            return $this->secured($this->http->createResponse(302))
                ->withHeader('Location', $s3->signedGet($id, $name, 300))
                ->withHeader('Cache-Control', 'no-store');
        }
        $response = (new BucketResponder($this->http))->respond($r, $s3, MediaTier::Private, $id, $name, $this->headersFor($name));
        return $response->getStatusCode() === 404 ? $this->notFound() : $response;
    }

    /** The 200 answer's own headers, before the ones of the file (ETag, length, range). */
    private function headersFor(string $name): ResponseInterface
    {
        return $this->secured($this->http->createResponse(200))
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $name . '"')
            ->withHeader('Cache-Control', 'public, max-age=31536000, immutable');
    }

    private function notFound(): ResponseInterface
    {
        return $this->secured($this->http->createResponse(404))
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withBody($this->http->createStream('Not found'));
    }

    private function secured(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->withHeader(self::ROUTE_HEADER, 'files');
    }

    /** @return array{string, string}|null [id, name] when the path is exactly /_files/<media id>/<servable name> */
    private static function storedName(string $path): ?array
    {
        // Raw path, never decoded: a % can only fail the name rule, and so can a dot segment.
        $parts = explode('/', $path);
        if (count($parts) !== 4 || $parts[0] !== '' || $parts[1] !== '_files') {
            return null;
        }
        [, , $id, $name] = $parts;
        return Ids::isMediaId($id) && DownloadExtensions::servableName($name) ? [$id, $name] : null;
    }

    /** The real path of the stored file, or null when <id>/<name> is not a regular file inside data/files/. */
    private function locate(string $id, string $name): ?string
    {
        $root = realpath($this->p->files());
        $file = $this->p->files() . "/$id/$name";
        if ($root === false || is_link($file) || !is_file($file)) {
            return null;
        }
        $real = realpath($file);
        return $real === "$root/$id/$name" ? $real : null;
    }

    private function notModified(ServerRequestInterface $r, string $etag, int $mtime): bool
    {
        $none = $r->getHeaderLine('If-None-Match');
        if ($none !== '') {
            foreach (explode(',', $none) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '*' || (str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate) === $etag) {
                    return true;
                }
            }
            return false;
        }
        // Only a well-formed HTTP-date counts; anything else ("tomorrow", "now") is ignored.
        $since = HttpConditions::httpDate($r->getHeaderLine('If-Modified-Since'));
        return $since !== null && $mtime <= $since;
    }

    /**
     * @return array{int,int}|false|null [first, last] of a single satisfiable range; false when it cannot be
     *         satisfied (416); null for the whole file (no, malformed or multiple ranges, or a stale If-Range)
     */
    private function range(ServerRequestInterface $r, string $etag, string $modified, int $size): array|false|null
    {
        $m = HttpConditions::singleRange($r->getHeaderLine('Range'));
        if ($m === null) {
            return null;
        }
        $ifRange = trim($r->getHeaderLine('If-Range'));
        if ($ifRange !== '' && $ifRange !== $etag && $ifRange !== $modified) {
            return null;
        }
        if ($m[0] === '') {
            $n = (int) $m[1];
            return $n === 0 || $size === 0 ? false : [max(0, $size - $n), $size - 1];
        }
        $first = (int) $m[0];
        if ($first >= $size) {
            return false;
        }
        $last = $m[1] === '' ? $size - 1 : min((int) $m[1], $size - 1);
        return [$first, $last];
    }
}
