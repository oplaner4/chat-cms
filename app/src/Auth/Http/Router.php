<?php

declare(strict_types=1);

namespace ChatCms\Auth\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class Router
{
    /** @var list<array{method:string, path:string, prefix:bool, handler:callable}> */
    private array $routes = [];

    /** The method '*' answers every method no other route of the path handles (HEAD still falls back to GET first). */
    public function add(string $method, string $path, callable $handler): void
    {
        $prefix = str_ends_with($path, '/*');
        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $prefix ? substr($path, 0, -1) : $path,
            'prefix' => $prefix,
            'handler' => $handler,
        ];
    }

    public function dispatch(ServerRequestInterface $r): ResponseInterface
    {
        $path = $r->getUri()->getPath();
        $method = strtoupper($r->getMethod());
        $allowed = [];
        // HEAD falls back to the GET handler of the same path; the body is dropped, Content-Length kept.
        $head = false;
        $any = false;
        foreach ($this->routes as $route) {
            $hit = $route['prefix'] ? str_starts_with($path, $route['path']) : $path === $route['path'];
            if (!$hit) {
                continue;
            }
            if ($route['method'] === '*') {
                $any = $any ?: $route['handler'];
                continue;
            }
            if ($route['method'] === $method) {
                return ($route['handler'])($r);
            }
            if ($method === 'HEAD' && $route['method'] === 'GET') {
                $head = $head ?: $route['handler'];
            }
            $allowed[$route['method']] = true;
        }
        if ($head !== false) {
            $response = $head($r);
            $length = $response->getHeaderLine('Content-Length');
            if ($length === '' && $response->getBody()->getSize() !== null) {
                $length = (string) $response->getBody()->getSize();
            }
            $response = $response->withBody((new Psr17Factory())->createStream(''));
            return $length === '' ? $response : $response->withHeader('Content-Length', $length);
        }
        if ($any !== false) {
            return $any($r);
        }
        if ($allowed !== []) {
            $methods = array_keys($allowed);
            sort($methods);
            return $this->text(405, 'Method not allowed')->withHeader('Allow', implode(', ', $methods));
        }
        return $this->text(404, 'Not found');
    }

    private function text(int $status, string $body): ResponseInterface
    {
        $f = new Psr17Factory();
        return $f->createResponse($status)
            ->withHeader('Content-Type', 'text/plain; charset=utf-8')
            ->withBody($f->createStream($body));
    }
}
