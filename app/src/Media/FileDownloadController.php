<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\Http\Router;
use ChatCms\Ids;
use ChatCms\Paths;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /_files/<id>/<name> — a listed download stored in data/files/<id>/<name>. The file is never run or shown:
 * every response carries its own security headers (the web server adds none here). The route does not look at
 * the config: files stay served after their extension is removed from media.download_extensions.
 * Anything but exactly <media id>/<stored name> that is a regular file inside data/files/<id>/ is a 404.
 */
final class FileDownloadController
{
    /** On every response of this controller; the site_health probe tells this route from a web-server answer. */
    public const string ROUTE_HEADER = 'X-Chat-Cms-Route';

    public function __construct(private readonly Paths $p, private readonly Psr17Factory $http)
    {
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
        $file = $this->locate($r->getUri()->getPath());
        if ($file === null) {
            return $this->notFound();
        }
        // The file can be purged between locate() and here: that is a 404, not a warning.
        $size = @filesize($file);
        $mtime = @filemtime($file);
        if ($size === false || $mtime === false) {
            return $this->notFound();
        }
        $etag = '"' . dechex($size) . '-' . dechex($mtime) . '"';
        $modified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

        $response = $this->secured($this->http->createResponse(200))
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . basename($file) . '"')
            ->withHeader('Cache-Control', 'public, max-age=31536000, immutable')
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

    /** The real path of the stored file, or null for anything that is not exactly <id>/<name> inside data/files/. */
    private function locate(string $path): ?string
    {
        // Raw path, never decoded: a % can only fail the name rule, and so can a dot segment.
        $parts = explode('/', $path);
        if (count($parts) !== 4 || $parts[0] !== '' || $parts[1] !== '_files') {
            return null;
        }
        [, , $id, $name] = $parts;
        try {
            Ids::mediaId($id);
        } catch (\Throwable) {
            return null;
        }
        if (!DownloadExtensions::servableName($name)) {
            return null;
        }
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
        $since = $r->getHeaderLine('If-Modified-Since');
        // Only a well-formed HTTP-date counts; anything else ("tomorrow", "now") is ignored.
        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $since, new \DateTimeZone('UTC'));
        // PHP moves a day name that does not match the date to a later day; only an exact round trip is a valid date.
        return $date !== false && \DateTimeImmutable::getLastErrors() === false
            && $date->format('D, d M Y H:i:s \G\M\T') === $since && $mtime <= $date->getTimestamp();
    }

    /**
     * @return array{int,int}|false|null [first, last] of a single satisfiable range; false when it cannot be
     *         satisfied (416); null for the whole file (no, malformed or multiple ranges, or a stale If-Range)
     */
    private function range(ServerRequestInterface $r, string $etag, string $modified, int $size): array|false|null
    {
        $header = $r->getHeaderLine('Range');
        if ($header === '' || preg_match('/^bytes=(\d*)-(\d*)$/D', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        $ifRange = trim($r->getHeaderLine('If-Range'));
        if ($ifRange !== '' && $ifRange !== $etag && $ifRange !== $modified) {
            return null;
        }
        if ($m[1] === '') {
            $n = (int) $m[2];
            return $n === 0 || $size === 0 ? false : [max(0, $size - $n), $size - 1];
        }
        $first = (int) $m[1];
        if ($m[2] !== '' && (int) $m[2] < $first) {
            return null;   // not a valid range: ignored
        }
        if ($first >= $size) {
            return false;
        }
        $last = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        return [$first, $last];
    }
}
