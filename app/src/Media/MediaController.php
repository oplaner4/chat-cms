<?php

declare(strict_types=1);

namespace ChatCms\Media;

use ChatCms\Auth\Http\Router;
use ChatCms\Ids;
use ChatCms\Media\S3\BucketResponder;
use ChatCms\Media\S3\S3Store;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /media/<id>/<name> for a file that is not on this disk (public_html/.htaccess sends only those here): with S3
 * storage it is answered from the bucket's public tier, with the headers public_html/media/.htaccess gives a local
 * file; with local storage it is a 404. Anything but exactly <media id>/<stored file name> is a 404 that never
 * reaches the bucket. Every answer carries the route header, so the front controller streams it unbuffered.
 */
final class MediaController
{
    public const string ROUTE = 'media';

    /** @param string|null $redirectBase the public_url in direct mode: a valid path is then redirected there, never read */
    public function __construct(
        private readonly ?S3Store $s3,
        private readonly bool $fromBucket,
        private readonly Psr17Factory $http,
        private readonly ?string $redirectBase = null,
    ) {
    }

    /** GET only; HEAD is the Router's fallback to GET, every other method a 405 with Allow: GET, HEAD. */
    public function routes(Router $router): void
    {
        $router->add('GET', '/media/*', $this->serve(...));
        $router->add('*', '/media/*', fn (): ResponseInterface => $this->secured($this->http->createResponse(405))->withHeader('Allow', 'GET, HEAD'));
    }

    public function serve(ServerRequestInterface $r): ResponseInterface
    {
        $stored = self::storedName($r->getUri()->getPath());
        if ($stored === null || !$this->fromBucket || ($this->s3 === null && $this->redirectBase === null)) {
            return $this->notFound();
        }
        [$id, $name] = $stored;
        if ($this->redirectBase !== null) {
            return $this->secured($this->http->createResponse(302))
                ->withHeader('Location', rtrim($this->redirectBase, '/') . "/media/$id/$name")
                ->withHeader('Cache-Control', 'public, max-age=3600');
        }
        $headers = $this->secured($this->http->createResponse(200))
            ->withHeader('Content-Type', MediaTypes::contentTypeOfFile($name))
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('Cache-Control', 'public, max-age=31536000, immutable');
        if (!MediaTypes::isInlineFile($name)) {
            $headers = $headers->withHeader('Content-Disposition', 'attachment');
        }
        \assert($this->s3 !== null);
        $response = (new BucketResponder($this->http))->respond($r, $this->s3, MediaTier::Public, $id, $name, $headers);
        return $response->getStatusCode() === 404 ? $this->notFound() : $response;
    }

    /**
     * @return array{string, string}|null [id, name] when the raw (never decoded) path is exactly /media/<media id>/<name>
     *         with a name the library could have stored: no `%`, no slash, no dot file, no dot segment
     */
    private static function storedName(string $path): ?array
    {
        $parts = explode('/', $path);
        if (count($parts) !== 4 || $parts[0] !== '' || $parts[1] !== 'media') {
            return null;
        }
        [, , $id, $name] = $parts;
        return Ids::isMediaId($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) === 1 ? [$id, $name] : null;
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
            ->withHeader(FileDownloadController::ROUTE_HEADER, self::ROUTE);
    }
}
