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

    public function add(string $method, string $path, callable $handler): void
    {
        $prefix = $path === '/_preview/*';
        $this->routes[] = [
            'method' => strtoupper($method),
            'path' => $prefix ? '/_preview/' : $path,
            'prefix' => $prefix,
            'handler' => $handler,
        ];
    }

    public function dispatch(ServerRequestInterface $r): ResponseInterface
    {
        $path = $r->getUri()->getPath();
        $method = strtoupper($r->getMethod());
        $allowed = [];
        foreach ($this->routes as $route) {
            $hit = $route['prefix'] ? str_starts_with($path, $route['path']) : $path === $route['path'];
            if (!$hit) {
                continue;
            }
            if ($route['method'] === $method) {
                return ($route['handler'])($r);
            }
            $allowed[$route['method']] = true;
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
