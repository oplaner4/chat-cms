<?php

declare(strict_types=1);

namespace ChatCms\Media\S3;

use ChatCms\Media\HttpConditions;
use ChatCms\Media\MediaTier;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Answers a GET or HEAD for one stored object from the bucket, with one `fetch` (two for an If-Range whose entity tag
 * is stale): the client's conditions and range are handed to S3, which decides 200, 206, 304 or 416. The body is
 * streamed from the bucket as it is sent; a HEAD gets the same status and headers with an empty body, and the
 * bucket's body is never read (the unread answer is dropped). A 404 comes back as `$headers` with status 404 and no
 * body, for the route to answer with its own not-found page.
 */
final class BucketResponder
{
    public function __construct(private readonly Psr17Factory $http)
    {
    }

    /** @param ResponseInterface $headers a 200 carrying the route's own headers (type, disposition, cache, security) */
    public function respond(ServerRequestInterface $r, S3Store $s, MediaTier $tier, string $id, string $name, ResponseInterface $headers): ResponseInterface
    {
        [$range, $ifMatch] = self::range($r);
        $ifNoneMatch = $r->getHeaderLine('If-None-Match');
        $ifNoneMatch = $ifNoneMatch === '' ? null : $ifNoneMatch;
        $ifModifiedSince = $ifNoneMatch === null ? HttpConditions::httpDate($r->getHeaderLine('If-Modified-Since')) : null;
        try {
            $fetched = $s->fetch($tier, $id, $name, $range, $ifNoneMatch, $ifModifiedSince, $ifMatch);
            if ($fetched->status === 412 && $ifMatch !== null) {
                // If-Range named another version: the whole current file, under the client's other conditions.
                $fetched = $s->fetch($tier, $id, $name, null, $ifNoneMatch, $ifModifiedSince);
            }
            return match ($fetched->status) {
                200, 206 => $this->body($this->described($headers, $fetched), $fetched, strtoupper($r->getMethod()) === 'HEAD'),
                304 => $this->described($headers, $fetched)->withStatus(304),
                404 => $headers->withStatus(404),
                416 => $this->unsatisfiable($headers, $s->sizeOf($tier, $id, $name)),
                default => throw new StorageError("http_{$fetched->status}"),
            };
        } catch (StorageError $e) {
            error_log('S3: ' . $e->s3Code);
            return $headers->withStatus(502)
                ->withoutHeader('Content-Disposition')
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withHeader('Cache-Control', 'no-store')
                ->withBody($this->http->createStream('The media storage does not answer.'));
        }
    }

    /**
     * The range to ask for and the entity tag it depends on: only a single `bytes=` range is passed on, and with an
     * If-Range only when that is a (strong) entity tag; an If-Range date, or anything else, sends the whole file.
     * @return array{?string, ?string}
     */
    private static function range(ServerRequestInterface $r): array
    {
        $range = HttpConditions::singleRange($r->getHeaderLine('Range'));
        if ($range === null) {
            return [null, null];
        }
        $ifRange = trim($r->getHeaderLine('If-Range'));
        if ($ifRange !== '' && preg_match('/^"[\x21\x23-\x7e\x80-\xff]*"$/D', $ifRange) !== 1) {
            return [null, null];
        }
        return ["bytes=$range[0]-$range[1]", $ifRange === '' ? null : $ifRange];
    }

    private function described(ResponseInterface $headers, Fetched $f): ResponseInterface
    {
        $response = $headers->withHeader('Accept-Ranges', 'bytes');
        if ($f->etag !== null) {
            $response = $response->withHeader('ETag', $f->etag);
        }
        if ($f->modified !== null) {
            $response = $response->withHeader('Last-Modified', gmdate('D, d M Y H:i:s', $f->modified) . ' GMT');
        }
        return $response;
    }

    private function body(ResponseInterface $response, Fetched $f, bool $head): ResponseInterface
    {
        $response = $response->withStatus($f->status);
        if ($f->length !== null) {
            $response = $response->withHeader('Content-Length', (string) $f->length);
        }
        if ($f->status === 206 && $f->contentRange !== null) {
            $response = $response->withHeader('Content-Range', $f->contentRange);
        }
        if ($head) {
            return $response->withBody($this->http->createStream(''));   // Content-Length stays: the GET's length
        }
        return $response->withBody(new ChunkStream(self::logged($f->chunks), $f->length));
    }

    /**
     * The chunks, ending early (logged as "S3: <code>") when the bucket fails mid-body: the status line and the
     * length are out by then, so the client sees a short body rather than an error page.
     * @param iterable<string> $chunks
     * @return \Generator<string>
     */
    private static function logged(iterable $chunks): \Generator
    {
        try {
            yield from $chunks;
        } catch (StorageError $e) {
            error_log('S3: ' . $e->s3Code);
        }
    }

    private function unsatisfiable(ResponseInterface $headers, ?int $size): ResponseInterface
    {
        if ($size === null) {
            return $headers->withStatus(404);   // removed between the two requests
        }
        return $headers->withStatus(416)
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('Content-Range', "bytes */$size")
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Length', '0');
    }
}
