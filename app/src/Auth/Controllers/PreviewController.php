<?php

declare(strict_types=1);

namespace ChatCms\Auth\Controllers;

use ChatCms\Auth\Http\SecurityHeaders;
use ChatCms\Auth\Sessions\BrowserSessions;
use ChatCms\Config;
use ChatCms\Error\NotAllowed;
use ChatCms\Mcp\ActorResolver;
use ChatCms\Paths;
use ChatCms\Users\UserStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /_preview/… — the rendered draft from Paths::preview(), for a signed-in person who is still on the
 * allow-list (checked on every request); anyone else is sent to /signin?return=<path>.
 * The raw request path is validated before it touches the file system (see relativeFile()).
 */
final class PreviewController
{
    public const string PREFIX = '/_preview';
    private const int MAX_PATH = 2000;

    private const array TYPES = [
        'html' => 'text/html; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'pdf' => 'application/pdf',
    ];

    private readonly Psr17Factory $http;
    private readonly ActorResolver $resolver;
    /** The origin of the media base the preview's pages link to, '' without one. */
    private readonly string $mediaOrigin;

    public function __construct(private readonly Paths $paths, Config $config, UserStore $users, private readonly BrowserSessions $sessions)
    {
        $this->http = new Psr17Factory();
        $this->resolver = new ActorResolver($config, $users);
        $this->mediaOrigin = $config->mediaOrigin();
    }

    /**
     * The file a /_preview/… path asks for, relative to the preview folder, or null when the path is not safe:
     * any '%' (no percent-encoding at all), '\', control characters, '//', a '.' or '..' segment or a segment
     * starting with '.', or longer than 2000 bytes. '' and a trailing '/' mean index.html.
     */
    public static function relativeFile(string $path): ?string
    {
        if (!str_starts_with($path, self::PREFIX . '/') || strlen($path) > self::MAX_PATH) {
            return null;
        }
        $rest = substr($path, strlen(self::PREFIX) + 1);
        if (str_contains($rest, '%') || str_contains($rest, '\\') || str_contains($rest, '//')
            || str_starts_with($rest, '/') || preg_match('/[\x00-\x1f\x7f]/', $rest) === 1) {
            return null;
        }
        if ($rest === '' || str_ends_with($rest, '/')) {
            $rest .= 'index.html';
        }
        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment[0] === '.') {
                return null;
            }
        }
        return $rest;
    }

    /** GET /_preview: the folder lives at /_preview/. */
    public function root(ServerRequestInterface $r): ResponseInterface
    {
        return $this->http->createResponse(301)->withHeader('Location', self::PREFIX . '/')->withHeader('Cache-Control', 'no-store');
    }

    public function serve(ServerRequestInterface $r): ResponseInterface
    {
        $path = $r->getUri()->getPath();
        if (!$this->allowed($r)) {
            return $this->http->createResponse(302)
                ->withHeader('Location', '/signin?return=' . rawurlencode($path))
                ->withHeader('Cache-Control', 'no-store');
        }
        $rel = self::relativeFile($path);
        $type = $rel === null ? null : (self::TYPES[strtolower(pathinfo($rel, PATHINFO_EXTENSION))] ?? null);
        $file = $rel === null || $type === null ? null : $this->resolve($rel);
        if ($file === null) {
            return SecurityHeaders::preview($this->http->createResponse(404)
                ->withHeader('Content-Type', 'text/plain; charset=utf-8')
                ->withBody($this->http->createStream('Not found')), $this->mediaOrigin);
        }
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open a preview file');
        }
        return SecurityHeaders::preview($this->http->createResponse(200)
            ->withHeader('Content-Type', $type)
            ->withHeader('Content-Length', (string) filesize($file))
            ->withBody($this->http->createStreamFromResource($handle)), $this->mediaOrigin);
    }

    /** A current session whose identity is on the allow-list right now. */
    private function allowed(ServerRequestInterface $r): bool
    {
        $s = $this->sessions->current($r);
        if ($s === null) {
            return false;
        }
        try {
            $this->resolver->resolve(['provider' => $s['provider'], 'uid' => $s['uid'], 'client' => BrowserSignInController::CLIENT]);
            return true;
        } catch (NotAllowed) {
            return false;
        }
    }

    /** The real path of a regular file inside the preview folder (symlinks resolved), else null. */
    private function resolve(string $rel): ?string
    {
        $root = realpath($this->paths->preview());
        $file = $root === false ? false : realpath($root . '/' . $rel);
        if ($root === false || $file === false || !str_starts_with($file, $root . '/') || !is_file($file)) {
            return null;
        }
        return $file;
    }
}
